<?php
include_once(LEGACY_ROOT . '/lib/History.php');
include_once(LEGACY_ROOT . '/lib/ActivityEntries.php');
include_once(LEGACY_ROOT . '/lib/Tasks.php');

class RecruitmentRequirements
{
    private $db;
    private $session;

    public function __construct()
    {
        $this->db = DatabaseConnection::getInstance();
        $this->session = $_SESSION['CATS'];
    }

    public static function id($value)
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)
            || $value > 2147483647) throw new InvalidArgumentException('Invalid record selection.');
        return (int) $value;
    }

    public function can($action, $level = ACCESS_LEVEL_READ)
    {
        return $this->session->isLoggedIn() && $this->session->getUserID() > 0
            && $this->session->getAccessLevel($action) >= $level;
    }

    private function denied()
    {
        throw new RuntimeException('Requirement or association unavailable.');
    }

    private function sourceJoins($includeCredit = false)
    {
        $creditJoins = $includeCredit ? ' LEFT JOIN user originator ON originator.user_id=r.originator
            LEFT JOIN user acquirer ON acquirer.user_id=r.acquirer' : '';
        return " FROM recruitment_requirement r JOIN company co ON co.company_id=r.company_id
            LEFT JOIN contact ct ON ct.contact_id=r.contact_id
            LEFT JOIN joborder j ON j.joborder_id=r.joborder_id $creditJoins";
    }

    private function sourceVisibility()
    {
        $contact = $this->can('contacts.show') ? 'ct.contact_id IS NOT NULL' : '0';
        $hidden = $this->can('joborders.hidden', ACCESS_LEVEL_SA) ? '' : ' AND COALESCE(j.is_admin_hidden,0)=0';
        return "(r.contact_id IS NULL OR $contact) AND (r.joborder_id IS NULL OR
            (j.joborder_id IS NOT NULL AND j.company_id=r.company_id $hidden))";
    }

    private function visibility($includeCredit = false)
    {
        return $this->sourceJoins($includeCredit) . ' WHERE ' . $this->sourceVisibility();
    }

    public static function isEffectiveInstruction($row)
    {
        $date = $row['instruction_date'];
        return $row['disposition'] === 'instructed' && $row['joborder_id'] &&
            DateUtility::isValidDatabaseDateTime($date . ' 00:00:00') && $date > '1000-01-01';
    }

    /** Return readable instruction facts and only a coverage marker for restricted evidence. */
    public function getStageTargetRows($start, $end, JobOrders $reportJobs, array $actors)
    {
        if (!$this->can('reports.show') || !$this->can('companies.show') || !$this->can('joborders.show')) return;
        if (!$this->can('reports.show', ACCESS_LEVEL_SA))
            $actors = array_intersect($actors, array((int) $this->session->getUserID()));
        if (!$actors) return;
        $rows = $this->db->getAllAssoc('SELECT r.requirement_id, r.company_id, r.brief, r.acquirer,
            r.disposition, r.joborder_id, r.instruction_date, j.title AS jobTitle, (' . $this->sourceVisibility() .
            ') AS readable' . $this->sourceJoins() . " WHERE r.disposition = 'instructed'
            AND j.company_id=r.company_id AND (r.contact_id IS NULL OR ct.contact_id IS NOT NULL)
            AND r.acquirer IN (" . implode(',', array_map('intval', $actors)) . ')
            AND r.instruction_date BETWEEN ' . $this->sqlValue($start) . ' AND ' . $this->sqlValue($end) .
            ' ORDER BY r.requirement_id');
        $restricted = array();
        foreach ($rows as $row)
        {
            if (!self::isEffectiveInstruction($row)) continue;
            if ($row['readable'] && $reportJobs->passesReportShowHook($row['joborder_id']))
                yield $row;
            elseif (!isset($restricted[$row['acquirer']]))
            {
                $restricted[$row['acquirer']] = true;
                yield array('acquirer'=>$row['acquirer'], 'restricted'=>true);
            }
        }
    }

    /** Period facts plus effective links for the identified cohort, even after period end. */
    public function getOperationsRows($from, $until, $start, $end, JobOrders $reportJobs)
    {
        if (!$this->can('reports.show') || !$this->can('companies.show') || !$this->can('joborders.show')) return array();
        $from = $this->sqlValue($from);
        $until = $this->sqlValue($until);
        $start = $this->sqlValue($start);
        $end = $this->sqlValue($end);
        $rows = $this->db->getAllAssoc('SELECT r.requirement_id, r.company_id, r.brief, r.identified_at,
            r.qualified_at, r.originator, r.acquirer, r.disposition, r.joborder_id, r.instruction_date,
            r.instruction_request, j.owner AS jobOwner, j.recruiter AS jobRecruiter, j.desk_id AS jobDesk,
            j.title AS jobTitle' . $this->visibility() . " AND r.disposition <> 'void'
            AND ((r.identified_at >= $from AND r.identified_at < $until)
                OR (r.qualified_at >= $from AND r.qualified_at < $until)
                OR r.instruction_date BETWEEN $start AND $end) ORDER BY r.requirement_id");
        $readable = array();
        foreach ($rows as $row)
            if (!$row['joborder_id'] || $reportJobs->passesReportShowHook($row['joborder_id']))
                $readable[(int) $row['requirement_id']] = $row;
        if (!$readable) return array();

        // Only attribution from the audit is projected. Historical links and snapshots stay in History.
        $events = $this->db->getAllAssoc('SELECT data_item_id, the_field, entered_by, new_value
            FROM history WHERE data_item_type=' . DATA_ITEM_REQUIREMENT . '
            AND data_item_id IN (' . implode(',', array_keys($readable)) . ")
            AND the_field IN ('identify','qualify','direct','instruct','correct') ORDER BY history_id");
        foreach ($events as $event)
        {
            $row = &$readable[$event['data_item_id']];
            $after = json_decode($event['new_value'] ?? '', true);
            switch ($event['the_field'])
            {
                case 'identify':
                    if ($row['identified_at'] === ($after['identified_at'] ?? null))
                        $row['identificationOperator'] = $event['entered_by'];
                    break;
                case 'qualify':
                    if ($row['qualified_at'] === ($after['qualified_at'] ?? null))
                        $row['qualificationOperator'] = $event['entered_by'];
                    break;
                default:
                    if (($after['disposition'] ?? null) !== 'instructed') break;
                    $row['everInstructed'] = true;
                    if ($row['joborder_id'] && $row['joborder_id'] == ($after['joborder_id'] ?? null) &&
                        $row['instruction_date'] === ($after['instruction_date'] ?? null) &&
                        (int) $row['acquirer'] === (int) ($after['acquirer'] ?? 0))
                        $row['instructionOperator'] = $event['entered_by'];
                    break;
            }
            unset($row);
        }
        return $readable;
    }

    public function forCompany($company, $contact = null, $job = null, $after = 0, $exact = null)
    {
        if (!$this->can('companies.show') || !$this->can('joborders.show')) return array();
        $where = ' AND r.company_id=' . self::id($company);
        if ($contact) $where .= ' AND r.contact_id=' . self::id($contact);
        if ($job) $where .= ' AND r.joborder_id=' . self::id($job);
        if ($exact) $where .= ' AND r.requirement_id=' . self::id($exact);
        $sql = "SELECT r.*, j.title AS job_title,
            CONCAT_WS(' ',originator.first_name,originator.last_name) AS originator_name,
            CONCAT_WS(' ',acquirer.first_name,acquirer.last_name) AS acquirer_name" . $this->visibility(true) . $where;
        if ($after) $after = self::id($after);
        $rows = array();
        $hooked = !empty($_SESSION['hooks']['JO_GET_1_SQL']);
        do
        {
            $batch = $this->db->getAllAssoc($sql . ($after ? ' AND r.requirement_id<' . $after : '') .
                ' ORDER BY r.requirement_id DESC LIMIT 26');
            foreach ($batch as $row)
            {
                $after = (int)$row['requirement_id'];
                if ($hooked && $row['joborder_id'])
                {
                    $job = $this->readableJob($row['joborder_id'], $row['company_id']);
                    if (!$job) continue;
                    $row['job_title'] = $job['title'];
                }
                $rows[] = $row;
                if (count($rows) === 26) return $rows;
            }
        }
        while (count($batch) === 26);
        return $rows;
    }

    public function get($id, $lock = false)
    {
        if (!$this->can('companies.show') || !$this->can('joborders.show')) $this->denied();
        $row = $this->db->getAssoc('SELECT r.*' . $this->visibility() . ' AND r.requirement_id=' .
            self::id($id) . ($lock ? ' FOR UPDATE' : ''));
        if (!$row || ($row['joborder_id'] && !$this->readableJob($row['joborder_id'], $row['company_id'], $lock))) $this->denied();
        return $row;
    }

    private function readableJob($id, $company, $lock = false)
    {
        if (!$this->can('joborders.show')) return array();
        $job = (new JobOrders())->get(self::id($id), $lock);
        return $job && $job['companyID'] == $company &&
            (!$job['isAdminHidden'] || $this->can('joborders.hidden', ACCESS_LEVEL_SA)) ? $job : array();
    }

    private function currentContact($id, $company)
    {
        if ($id < 1 || !$this->can('contacts.show')) return null;
        $row = $this->db->getAssoc('SELECT company_id,left_company FROM contact WHERE contact_id=' . self::id($id) . ' FOR UPDATE');
        return $row && $row['company_id'] == $company && !$row['left_company'] ? (int)$id : null;
    }

    public function canEdit($row)
    {
        if ($row['identified_at'] === null) return $this->can('joborders.edit', ACCESS_LEVEL_EDIT);
        if ($this->can('companies.edit', ACCESS_LEVEL_EDIT)) return true;
        if (!$row['contact_id'] || !$this->can('contacts.edit', ACCESS_LEVEL_EDIT)) return false;
        $contact = (new Contacts())->get($row['contact_id']);
        return $contact && $contact['companyID'] == $row['company_id'] && !$contact['leftCompany'];
    }

    public function canCorrect($row)
    {
        return $this->session->getRealAccessLevel() >= ACCESS_LEVEL_SA && $this->canEdit($row) &&
            (!$row['joborder_id'] || $this->can('joborders.edit', ACCESS_LEVEL_EDIT));
    }

    private function writeAllowed($company, $contact, $checkMembership, $direct = false)
    {
        if (!$this->can('companies.show') || !$this->can('joborders.show') ||
            !$this->db->getAssoc('SELECT company_id FROM company WHERE company_id=' . self::id($company) . ' FOR UPDATE'))
            $this->denied();
        $contactEdit = false;
        if ($contact !== null)
        {
            $row = $this->db->getAssoc('SELECT company_id,left_company FROM contact WHERE contact_id=' . self::id($contact) . ' FOR UPDATE');
            if (!$this->can('contacts.show') || !$row) $this->denied();
            $member = $row['company_id'] == $company && !$row['left_company'];
            if ($checkMembership && !$member) $this->denied();
            $contactEdit = $member && $this->can('contacts.edit', ACCESS_LEVEL_EDIT);
        }
        if (!$direct && !$contactEdit && !$this->can('companies.edit', ACCESS_LEVEL_EDIT)) $this->denied();
    }

    public function jobChoices($company)
    {
        if (!$this->can('companies.show') || !$this->can('joborders.show') || !$this->can('joborders.edit', ACCESS_LEVEL_EDIT)) return array();
        $company = self::id($company);
        $rows = $this->db->getAllAssoc('SELECT j.joborder_id,j.title FROM joborder j
            LEFT JOIN recruitment_requirement r ON r.joborder_id=j.joborder_id
            WHERE j.company_id=' . $company . ' AND j.is_speculative=0 AND r.requirement_id IS NULL' .
            ($this->can('joborders.hidden', ACCESS_LEVEL_SA) ? '' : ' AND COALESCE(j.is_admin_hidden,0)=0') .
            ' ORDER BY j.title,j.joborder_id');
        if (!empty($_SESSION['hooks']['JO_GET_1_SQL']))
        {
            $readable = array();
            foreach ($rows as $row)
            {
                $job = $this->readableJob($row['joborder_id'], $company);
                if ($job && !$job['isSpeculative']) $readable[] = array('joborder_id'=>$row['joborder_id'], 'title'=>$job['title']);
            }
            return $readable;
        }
        return $rows;
    }

    private function checkJob($id, $company, $historical = false)
    {
        if (!$this->can('joborders.edit', ACCESS_LEVEL_EDIT)) $this->denied();
        $row = $this->readableJob($id, $company, true);
        if (!$row || (!$historical && $row['isSpeculative'])) $this->denied();
        return $row;
    }

    private function contributor($value, $retained = array())
    {
        if ($value === 'unknown') return null;
        $id = self::id($value);
        if (!in_array($id, $retained, true) &&
            !in_array($id, array_column((new Users())->getSelectList() ?? array(), 'userID'))) $this->denied();
        return $id;
    }

    private function auditRows($id)
    {
        return (new History())->getAll(DATA_ITEM_REQUIREMENT, $id);
    }

    /** Retain the effective attribution from the latest acquisition for the reserved Job. */
    private function historicalInstruction($row)
    {
        $prior = null;
        foreach ($this->auditRows($row['requirement_id']) as $event)
        {
            $before = json_decode($event['previousValue'] ?? '[]', true);
            $after = json_decode($event['newValue'] ?? '[]', true);
            if (($after['disposition'] ?? null) !== 'instructed') continue;
            if ($prior === null)
            {
                if (($after['joborder_id'] ?? null) != $row['joborder_id']) continue;
                $prior = $after;
            }
            if (in_array($before['disposition'] ?? null, array('open', 'closed'), true))
                return $prior + array('previous_disposition' => $before['disposition']);
            if (($before['disposition'] ?? null) !== 'instructed') break;
        }
        return $prior ?? array();
    }

    public function retainedCredit($row)
    {
        $id = $row['acquirer'] ?: ($this->historicalInstruction($row)['acquirer'] ?? null);
        if (!$id) return null;
        $user = (new Users())->get($id);
        return array('userID' => $id, 'label' => $user ?
            trim($user['firstName'] . ' ' . $user['lastName']) : 'User #' . (int)$id);
    }

    public function getHistory($id)
    {
        $row = $this->get($id);
        $history = $this->auditRows($row['requirement_id']);
        foreach ($history as $event)
        {
            foreach (array('previousValue','newValue') as $field)
            {
                $snapshot = json_decode($event[$field] ?? '[]', true);
                if (!is_array($snapshot)) return array();
                if (!empty($snapshot['joborder_id']) && !$this->readableJob($snapshot['joborder_id'], $row['company_id'])) return array();
                if (!empty($snapshot['contact_id']) && (!$this->can('contacts.show') ||
                    !(new Contacts())->get($snapshot['contact_id']))) return array();
                if (!empty($snapshot['task_id']) && !$this->linkedTask($snapshot)) return array();
                if (!empty($snapshot['activity_id']) && !$this->linkedActivity($snapshot)) return array();
            }
        }
        return $history;
    }

    private function brief($value)
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 255)
            throw new InvalidArgumentException('Enter a requirement of 1 to 255 characters.');
        return trim($value);
    }

    private function date($value)
    {
        if (!is_string($value) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $value, $m)
            || !checkdate($m[2], $m[3], $m[1]) || $value > DateUtility::getAdjustedDate('Y-m-d'))
            throw new InvalidArgumentException('Choose a valid instruction date on or before today.');
        return $value;
    }

    public function linkedTask($row, $tasks = null)
    {
        if (!$row['task_id']) return array();
        $task = $tasks === null ? (new Tasks())->get($row['task_id']) : ($tasks[$row['task_id']] ?? array());
        return $this->matchesParent($task, $row['company_id'], $row['contact_id']) ? $task : array();
    }

    public function linkedTasks($rows)
    {
        $ids = array_values(array_unique(array_filter(array_column($rows,'task_id'))));
        $tasks = new Tasks();
        return array_column($tasks->getByIDs($ids), null, 'taskID');
    }

    public function taskAssignees($tasks)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_column($tasks,'assignedTo')))));
        if (!$ids) return array();
        return array_column($this->db->getAllAssoc("SELECT user_id, CONCAT_WS(' ',first_name,last_name) AS name
            FROM user WHERE user_id IN (" . implode(',', $ids) . ')'), 'name', 'user_id');
    }

    public function linkedActivity($row)
    {
        if (empty($row['activity_id']) || !$this->can('activity.listByViewDataGrid')) return array();
        $activity = (new ActivityEntries())->get($row['activity_id']);
        if (!$this->matchesParent($activity,$row['company_id'],$row['contact_id'])) return array();
        if ($activity['jobOrderID'] > 0 && !$this->readableJob($activity['jobOrderID'], $row['company_id'])) return array();
        return $activity;
    }

    public function originatingActivities($company, $contact)
    {
        $type = $contact ? DATA_ITEM_CONTACT : DATA_ITEM_COMPANY;
        $parent = $contact ?: $company;
        return (new ActivityEntries())->getRecentForSource($type, $parent, 10, $company) ?? array();
    }

    private function matchesParent($row, $company, $contact)
    {
        return $row && (($row['dataItemType'] == DATA_ITEM_COMPANY && $row['dataItemID'] == $company) ||
            ($contact && $row['dataItemType'] == DATA_ITEM_CONTACT && $row['dataItemID'] == $contact));
    }

    private function reference($type, $id, $company, $contact)
    {
        if ($id === '' || $id === null) return null;
        $id = self::id($id);
        $row = $type === 'task' ? (new Tasks())->get($id) : $this->linkedActivity(array(
            'activity_id'=>$id, 'company_id'=>$company, 'contact_id'=>$contact));
        if (!$this->matchesParent($row, $company, $contact)) $this->denied();
        return $id;
    }

    private function sqlValue($value)
    {
        return $value === null ? 'NULL' : $this->db->makeQueryString((string) $value);
    }

    private function audit($id, $action, $before, $after, $reason)
    {
        if (!(new History())->storeHistoryData(DATA_ITEM_REQUIREMENT, $id, $action,
            json_encode($before, JSON_THROW_ON_ERROR), json_encode($after, JSON_THROW_ON_ERROR), $reason))
            throw new RuntimeException('Unable to record requirement history.');
    }

    /** Current qualified source and its eligible Task choices, checked against the committed event. */
    public function followUpContext($event, $lock = false)
    {
        $row = $this->get($event['requirementID']);
        if ($lock)
        {
            $this->writeAllowed($row['company_id'], $row['contact_id'], true);
            $row = $this->get($event['requirementID'], true);
        }
        if (!$this->canEdit($row) || !$row['identified_at'] || !$row['qualified_at'] ||
            $row['disposition'] !== 'open' || $row['joborder_id'] ||
            $row['revision'] != $event['revision'] || $row['qualified_at'] !== $event['qualifiedAt'] ||
            $row['company_id'] != $event['companyID'] || $row['contact_id'] != $event['contactID'])
            $this->denied();
        if ($row['contact_id'])
        {
            $contact = (new Contacts())->get($row['contact_id']);
            if (!$contact || $contact['companyID'] != $row['company_id'] || $contact['leftCompany']) $this->denied();
        }
        $tasks = new Tasks();
        $choices = $tasks->requirementFollowUps($row, $lock);
        $type = $row['contact_id'] ? DATA_ITEM_CONTACT : DATA_ITEM_COMPANY;
        $id = $row['contact_id'] ?: $row['company_id'];
        $parent = $tasks->getParentContext($type, $id);
        try { $tasks->getParentContext($type, $id, true); $canCreate = true; }
        catch (RuntimeException $error) { $canCreate = false; }
        return $choices + array('row' => $row, 'parent' => $parent, 'canCreate' => $canCreate);
    }

    /** Create and link, or explicitly link existing work, using one checked transaction. */
    public function confirmFollowUp($event, $values, $selected = null, $reviewedTasks = array())
    {
        if (!$this->db->beginTransaction()) throw new RuntimeException('Unable to save follow-up.');
        $committing = false;
        $retry = false;
        try
        {
            $context = $this->followUpContext($event, true);
            if ($context['linked'])
            {
                $result = array('saved' => false, 'taskIDs' => array_column($context['matches'], 'taskID'));
            }
            else
            {
                $before = $context['row'];
                $id = (int) $before['requirement_id'];
                if ($selected !== null)
                {
                    $taskID = self::id($selected);
                    if (!in_array($taskID, array_map('intval', array_column($context['matches'], 'taskID')), true))
                        $this->denied();
                }
                else
                {
                    if (!$context['canCreate']) $this->denied();
                    $retry = true;
                    if (array_diff(array_map('intval', array_column($context['matches'], 'taskID')), $reviewedTasks))
                        throw new InvalidArgumentException('Review the existing follow-ups before saving a new Task.');
                    $taskID = (new Tasks())->insertRequirementFollowUp($before, $values);
                }
                $retry = true;
                if (!$this->db->query('UPDATE recruitment_requirement SET task_id=' . (int) $taskID .
                    ', revision=revision+1 WHERE requirement_id=' . $id, true))
                    throw new RuntimeException('Unable to link follow-up.');
                $after = $this->get($id, true);
                unset($before['create_key'], $before['original_request'], $before['instruction_request'],
                    $after['create_key'], $after['original_request'], $after['instruction_request']);
                $this->audit($id, 'edit', $before, $after, '');
                $result = array('saved' => $selected === null, 'linked' => $selected !== null, 'taskIDs' => array($taskID));
            }
            $committing = true;
            if (!$this->db->commitTransaction()) throw new RuntimeException('Unable to confirm follow-up.');
            return $result;
        }
        catch (Throwable $error)
        {
            if ($this->db->rollbackTransaction() && !$committing)
                return $retry ? array('retry' => true, 'message' => $error instanceof InvalidArgumentException ?
                    $error->getMessage() : 'Follow-up Task could not be saved.') : array('review' => true);
            throw $error;
        }
    }

    public function canCreateJob()
    {
        return $this->can('joborders.add', ACCESS_LEVEL_EDIT) && $this->can('joborders.edit', ACCESS_LEVEL_EDIT)
            && empty($_SESSION['hooks']['JO_ON_ADD']);
    }

    /** The callback persists the native Job and its custom fields in this transaction. */
    public function save($input, $createJob = null)
    {
        if (!$this->can('companies.show') || !$this->can('joborders.show') ||
            !is_string($input['csrfToken'] ?? null) || !$this->session->isCSRFTokenValid($input['csrfToken'])) $this->denied();
        $action = $input['operation'] ?? null;
        if (!is_string($action) || !in_array($action, array('identify','direct','edit','qualify','close','reopen',
            'instruct','correct','void','unqualify'), true)) $this->denied();
        $new = in_array($action, array('identify','direct'), true);
        $fingerprint = null;
        if ($action === 'instruct' || $new)
        {
            $request = array_diff_key($input, array('csrfToken' => true, 'returnJobID' => true));
            ksort($request);
            $fingerprint = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
        }
        // Observe the parent identity before starting the transaction. After obtaining the
        // Company lock, use current reads for all mutable associations and permissions.
        $observedJob = $action === 'direct' ? $this->db->getAssoc('SELECT company_id FROM joborder WHERE joborder_id=' .
            self::id($input['jobOrderID'] ?? null)) : null;
        if ($action === 'direct' && !$observedJob) $this->denied();
        $observedRequirement = $new ? null : $this->get($input['requirementID'] ?? null);
        if (!$this->db->beginTransaction()) throw new RuntimeException('Unable to start requirement change.');
        try
        {
            $now = $this->db->getAssoc('SELECT NOW() AS stamp')['stamp'];
            $reason = '';
            $changes = array();
            $before = array();
            $createdJob = false;
            if ($new)
            {
                if ($action === 'direct')
                {
                    $company = self::id($observedJob['company_id']);
                    $this->writeAllowed($company, null, false, true);
                    $job = $this->checkJob($input['jobOrderID'], $company);
                    $contact = $this->currentContact($job['contactID'], $company);
                }
                else
                {
                    $company = self::id($input['companyID'] ?? null);
                    $selectedContact = $input['contactID'] ?? null;
                    $contact = $selectedContact === null || $selectedContact === '' ? null : self::id($selectedContact);
                    $this->writeAllowed($company, $contact, true);
                }
                $key = $input['createKey'] ?? null;
                if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) $this->denied();
                $key = hash('sha256', $this->session->getUserID() . '/' . $company . '/' . $action . '/' . $key);
                $existing = $this->db->getAssoc('SELECT requirement_id FROM recruitment_requirement WHERE create_key=' . $this->sqlValue($key));
                if ($existing)
                {
                    $result = $this->get($existing['requirement_id']);
                    if (!hash_equals($result['original_request'], $fingerprint))
                        throw new RuntimeException('This form was already submitted. Open the record to make changes.');
                    $this->db->rollbackTransaction();
                    return $result + array('created_job' => false);
                }
                $changes = array('company_id'=>$company,'contact_id'=>$contact,'create_key'=>$key,
                    'original_request'=>$fingerprint,'disposition'=>'open');
                if ($action === 'identify')
                {
                    $changes['brief'] = $this->brief($input['brief'] ?? null);
                    $changes['identified_at'] = $now;
                    $changes['originator'] = $this->contributor($input['originator'] ?? null);
                    $changes['activity_id'] = $this->reference('activity', $input['activityID'] ?? null, $company, $contact);
                    $changes['task_id'] = $this->reference('task', $input['taskID'] ?? null, $company, $contact);
                }
            }
            else
            {
                $id = self::id($input['requirementID'] ?? null);
                $visible = $observedRequirement;
                $company = (int) $visible['company_id'];
                $contact = $visible['contact_id'];
                // Use the same lock order for existing and newly identified requirements.
                $this->writeAllowed($company, $contact, false, $visible['identified_at'] === null);
                $before = $this->get($id, true);
                if ($before['company_id'] != $company || $before['contact_id'] != $contact) $this->denied();
                $revision = self::id($input['revision'] ?? null);
                if ($revision != $before['revision'])
                {
                    $sameJob = $createJob || ($action === 'instruct' && self::id($input['jobOrderID'] ?? null) == $before['joborder_id']);
                    if ($action !== 'instruct' || $before['disposition'] !== 'instructed' ||
                        $revision + 1 != $before['revision'] || !$sameJob ||
                        !hash_equals((string)$before['instruction_request'], $fingerprint))
                        throw new RuntimeException('This requirement changed. Reload its current details.');
                    $this->checkJob($before['joborder_id'], $company, true);
                    $this->db->rollbackTransaction();
                    return $before + array('created_job' => false);
                }
                if (in_array($action, array('correct','void','unqualify'), true))
                {
                    if ($this->session->getRealAccessLevel() < ACCESS_LEVEL_SA ||
                        ($before['joborder_id'] && !$this->can('joborders.edit', ACCESS_LEVEL_EDIT))) $this->denied();
                    $reason = $this->brief($input['reason'] ?? null);
                    if (mb_strlen($reason) > 192) throw new InvalidArgumentException('Use a correction reason of at most 192 characters.');
                }
                $state = $before['disposition'];
                switch ($action)
                {
                    case 'edit':
                        if ($state !== 'open') $this->denied();
                        $changes['brief'] = $this->brief($input['brief'] ?? null);
                        if (isset($input['taskID']) && $input['taskID'] !== 'keep') $changes['task_id'] = $this->reference('task',$input['taskID'],$company,$contact);
                        break;
                    case 'qualify':
                        if ($state !== 'open' || $before['qualified_at']) $this->denied();
                        $changes['qualified_at'] = $now;
                        break;
                    case 'unqualify':
                        if (!$before['qualified_at']) $this->denied();
                        $changes['qualified_at'] = null;
                        break;
                    case 'close':
                    case 'reopen':
                        if ($state !== ($action === 'close' ? 'open' : 'closed')) $this->denied();
                        $changes['disposition'] = $action === 'close' ? 'closed' : 'open';
                        break;
                    case 'instruct':
                        if (!in_array($state, array('open','closed'), true) || $before['joborder_id']) $this->denied();
                        break;
                    case 'correct':
                        if (!$before['joborder_id'] || !$this->can('joborders.edit', ACCESS_LEVEL_EDIT)) $this->denied();
                        break;
                    case 'void':
                        if ($state === 'void') $this->denied();
                        $changes['disposition'] = 'void';
                        if ($state === 'instructed' && $before['identified_at'])
                        {
                            $prior = $this->historicalInstruction($before);
                            if (empty($prior['previous_disposition'])) $this->denied();
                            $changes['disposition'] = $prior['previous_disposition'];
                        }
                        $changes['instruction_date'] = $changes['acquirer'] = null;
                        break;
                }
            }
            if (in_array($action, array('direct','instruct','correct'), true))
            {
                $changes['instruction_date'] = $this->date($input['instructionDate'] ?? null);
                if ($createJob && (!$this->canCreateJob() || $action !== 'instruct' || !empty($before['joborder_id']) ||
                    self::id($input['companyID'] ?? null) !== $company)) $this->denied();
                if ($createJob && ($input['contactID'] ?? '-1') != '-1' &&
                    !$this->currentContact(self::id($input['contactID']), $company)) $this->denied();
                $createdJob = $createJob !== null;
                $jobID = (int)($createdJob ? self::id($createJob()) : self::id($input['jobOrderID'] ?? null));
                $historical = $action === 'correct' && $jobID == $before['joborder_id']
                    ? $this->historicalInstruction($before) : array();
                $retained = array_filter(array_map('intval', array($before['acquirer'] ?? 0, $historical['acquirer'] ?? 0)));
                $changes['acquirer'] = $this->contributor($input['acquirer'] ?? null, $retained);
                $job = $this->checkJob($jobID, $company, !empty($historical['instruction_date']));
                if ($action !== 'correct' && !empty($before['joborder_id']) && $before['joborder_id'] != $jobID) $this->denied();
                $changes['joborder_id'] = $jobID;
                $changes['instruction_request'] = $action === 'instruct' ? $fingerprint : null;
                $changes['disposition'] = 'instructed';
                if ($action === 'direct' || ($action === 'correct' && $before['identified_at'] === null &&
                    $jobID != $before['joborder_id']))
                {
                    $changes['brief'] = $job['title'];
                    if ($action === 'correct') $changes['contact_id'] = $this->currentContact($job['contactID'], $company);
                }
            }
            $fields = array();
            foreach ($changes as $field=>$value) $fields[] = $field . '=' . $this->sqlValue($value);
            $sql = $new ? 'INSERT INTO recruitment_requirement SET ' . implode(',', $fields) :
                'UPDATE recruitment_requirement SET ' . implode(',', $fields) . ', revision=revision+1 WHERE requirement_id=' . $id;
            if (!$this->db->query($sql,true)) throw new RuntimeException('Unable to save requirement or instruction.');
            if ($new) $id = $this->db->getLastInsertID();
            $after = $this->get($id, true);
            unset($before['create_key'], $before['original_request'], $before['instruction_request']);
            $snapshot = $after;
            unset($snapshot['create_key'], $snapshot['original_request'], $snapshot['instruction_request']);
            $this->audit($id,$action,$before,$snapshot,$reason);
            if (!$this->db->commitTransaction()) throw new RuntimeException('Unable to commit requirement.');
            return $after + array('created_job' => $createdJob);
        }
        catch (Throwable $error)
        {
            $this->db->rollbackTransaction();
            throw $error;
        }
    }
}
