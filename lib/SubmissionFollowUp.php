<?php
/** Short-lived form state for native submission and its separate follow-up confirmation. */
include_once(LEGACY_ROOT . '/lib/Tasks.php');

class SubmissionFollowUp
{
    private const KEY = 'submissionFollowUpForms';
    private const LIFETIME = 1800;

    private static function session()
    {
        $session = $_SESSION['CATS'] ?? null;
        if (session_status() !== PHP_SESSION_ACTIVE || !$session || !$session->isLoggedIn() || $session->getUserID() <= 0)
            throw new RuntimeException('Your session has changed. Review the record before continuing.');
        return $session;
    }

    private static function entries()
    {
        $session = self::session();
        $entries = $session->retrieveValueByName(self::KEY) ?? array();
        return array_filter($entries, fn($entry) => $entry['expires'] > time() && $entry['user'] === $session->getUserID());
    }

    private static function issue($entry)
    {
        $entries = self::entries();
        $reference = bin2hex(random_bytes(32));
        $entries[$reference] = $entry + array('state' => 'ready', 'expires' => time() + self::LIFETIME,
            'user' => self::session()->getUserID());
        self::session()->storeValueByName(self::KEY, array_slice($entries, -40, null, true));
        return $reference;
    }

    public static function get($reference, $kind)
    {
        if (!is_string($reference) || !preg_match('/^[a-f0-9]{64}$/D', $reference))
            throw new RuntimeException('This follow-up has expired. Review the Tasks on this record.');
        $entry = self::entries()[$reference] ?? null;
        if (!$entry || $entry['kind'] !== $kind)
            throw new RuntimeException('This action has expired. Review the record before continuing.');
        return $entry;
    }

    private static function store($reference, $entry)
    {
        $entries = self::entries();
        if (!isset($entries[$reference])) throw new RuntimeException('This action has expired.');
        $entries[$reference] = $entry;
        self::session()->storeValueByName(self::KEY, $entries);
    }

    /** The claim survives a process loss before recording the result. Reacquire the live session. */
    public static function claim($reference, $kind, $binding = array())
    {
        $entry = self::get($reference, $kind);
        if ($entry['state'] !== 'ready') return $entry;
        $entry['state'] = 'claimed';
        if ($binding) $entry['binding'] = $binding;
        self::store($reference, $entry);
        $sessionID = session_id();
        if (!session_write_close() || !session_start() || session_id() !== $sessionID)
            throw new RuntimeException('We could not confirm this action. Review the record before continuing.');
        $persisted = self::get($reference, $kind);
        if ($persisted !== $entry)
            throw new RuntimeException('We could not confirm this action. Review the record before continuing.');
        return $entry + array('newClaim' => true);
    }

    public static function finish($reference, $kind, $result)
    {
        $entry = self::get($reference, $kind);
        $entry['state'] = 'consumed';
        $entry['result'] = $result;
        self::store($reference, $entry);
    }

    /** Requirement offers share the bounded confirmation store and persisted claim. */
    public static function requirementOffer($event)
    {
        return self::issue(array('kind' => 'requirement', 'event' => $event));
    }

    public static function presentRequirement($reference)
    {
        $entry = self::get($reference, 'requirement');
        if ($entry['state'] !== 'ready') return $entry;
        if (!empty($entry['presented'])) return null;
        $entry['presented'] = true;
        self::store($reference, $entry);
        return $entry;
    }

    public static function reviewRequirementChoices($reference, $matches)
    {
        $entry = self::get($reference, 'requirement');
        if ($entry['state'] !== 'ready') return '';
        $rendering = bin2hex(random_bytes(16));
        $entry['renderings'][$rendering] = array_map('intval', array_column($matches, 'taskID'));
        $entry['renderings'] = array_slice($entry['renderings'], -12, null, true);
        self::store($reference, $entry);
        return $rendering;
    }

    /** A newer rendering must never change the choices seen in an older tab. */
    public static function reviewedRequirementChoices($entry, $rendering)
    {
        if (!is_string($rendering) || !isset($entry['renderings'][$rendering]))
            throw new InvalidArgumentException('Review the current follow-ups before confirming.');
        return $entry['renderings'][$rendering];
    }

    public static function retryRequirement($reference, $entry)
    {
        self::finish($reference, 'requirement', array());
        return self::requirementOffer($entry['event']);
    }

    public static function suggestedDueDate($eventDate)
    {
        if (!DateUtility::isValidDatabaseDateTime($eventDate)) throw new InvalidArgumentException('Invalid submission date.');
        $adjusted = DateUtility::getAdjustedDate('Y-m-d H:i:s', strtotime($eventDate));
        return substr(DateUtility::addWorkingDays($adjusted, 1), 0, 10);
    }

    /** Preserve the native Job Order pipeline page and sort, using its existing allowlist. */
    public static function pipelineReturn($input)
    {
        $sorts = array('', 'undefined', 'ratingValue', 'firstName', 'lastName', 'state',
            'dateCreatedInt', 'addedByAbbrName', 'status', 'lastActivity');
        if (!is_string($input['pipelinePage'] ?? null) || !ctype_digit($input['pipelinePage']) ||
            strlen($input['pipelinePage']) > 8 ||
            !is_string($input['pipelineLimit'] ?? null) || !ctype_digit($input['pipelineLimit']) ||
            (int) $input['pipelineLimit'] < 1 || (int) $input['pipelineLimit'] > 99999 ||
            !in_array($input['pipelineSort'] ?? null, $sorts, true) ||
            !in_array($input['pipelineDirection'] ?? null, array('', 'undefined', 'asc', 'desc'), true))
            return array();
        return array('pipelinePage' => $input['pipelinePage'], 'pipelineLimit' => $input['pipelineLimit'],
            'pipelineSort' => $input['pipelineSort'], 'pipelineDirection' => $input['pipelineDirection']);
    }

    public static function sourceForm($candidate, $rows, $jobMode)
    {
        try
        {
            self::session();
            $observations = array();
            $pipelines = new Pipelines();
            foreach ($rows as $row)
            {
                $job = (int) $row['jobOrderID'];
                if (isset($observations[$job])) continue;
                $observation = $pipelines->statusObservation($candidate, $job);
                // A changed row since the form's read requires a fresh form at submission.
                if (!$observation['rows'] || (count($observation['rows']) === 1 &&
                    (int) $observation['rows'][0]['oldStatusID'] !== (int) $row['statusID']))
                    $observation = array();
                $observations[$job] = $observation;
            }
            if (!array_filter($observations)) return '';
            return self::issue(array('kind' => 'source', 'candidateID' => (int) $candidate,
                'jobMode' => (bool) $jobMode, 'observations' => $observations,
                'return' => $jobMode ? self::pipelineReturn($_GET) : array()));
        }
        catch (Throwable $e) { return ''; }
    }

    /** Called before either native POST hook. Old custom forms retain their native path. */
    public static function claimSource($input, $jobMode)
    {
        if (!array_key_exists('submissionForm', $input)) return null;
        $reference = $input['submissionForm'];
        if (!is_string($reference) || $reference === '')
            throw new RuntimeException('We could not prepare this status form. Reopen it before saving.');
        $session = self::session();
        if (!$session->isCSRFTokenValid($input['csrfToken'] ?? null) ||
            $session->getAccessLevel('pipelines.changeStatus') < ACCESS_LEVEL_EDIT)
            throw new RuntimeException('Please reopen the candidate status form.');
        $entry = self::get($reference, 'source');
        foreach (array('candidateID', 'regardingID', 'statusID') as $field)
            if (!is_string($input[$field] ?? null) || !ctype_digit($input[$field]))
                throw new RuntimeException('Please reopen the candidate status form.');
        $candidate = (int) $input['candidateID'];
        $job = (int) $input['regardingID'];
        if ($entry['candidateID'] !== $candidate || $entry['jobMode'] !== $jobMode ||
            empty($entry['observations'][$job]))
            throw new RuntimeException('Please reopen the candidate status form.');
        $binding = array('candidateID' => $candidate, 'jobOrderID' => $job, 'statusID' => (int) $input['statusID']);
        $claim = self::claim($reference, 'source', $binding);
        if (empty($claim['newClaim']))
        {
            $status = self::currentStatus($candidate, $job);
            $result = ($claim['binding'] ?? null) === $binding ? ($claim['result'] ?? array()) : array();
            if (!empty($result['recorded']) && $status !== null)
                $message = $binding['statusID'] === PIPELINE_STATUS_SUBMITTED ? 'Submission already recorded.' : 'This status change was already recorded.';
            elseif (!empty($result['stale']))
                $message = 'Your change wasn’t saved.';
            elseif (array_key_exists('recorded', $result) && !$result['recorded'])
                $message = 'No new status change was recorded.';
            else
                $message = 'We could not confirm whether your change was saved.';
            $message .= self::currentStatusAdvice($status);
            throw new RuntimeException($message);
        }
        if (self::session()->getAccessLevel('pipelines.changeStatus') < ACCESS_LEVEL_EDIT ||
            !self::session()->isCSRFTokenValid($input['csrfToken'] ?? null))
            throw new RuntimeException('Please reopen the candidate status form.');
        return array('reference' => $reference, 'expected' => $entry['observations'][$job], 'return' => $entry['return'] ?? array());
    }

    /** A current status is useful for recovery only on a readable, unambiguous pair. */
    public static function currentStatus($candidate, $job)
    {
        try
        {
            $session = $_SESSION['CATS'] ?? null;
            if (!$session || !$session->isLoggedIn() || $session->getUserID() <= 0 ||
                $session->getAccessLevel('candidates.show') < ACCESS_LEVEL_READ ||
                $session->getAccessLevel('joborders.show') < ACCESS_LEVEL_READ)
                return null;
            $pipelines = new Pipelines();
            $observation = $pipelines->statusObservation($candidate, $job);
            if (count($observation['rows']) !== 1) return null;
            $row = $observation['rows'][0];
            if (!$pipelines->canAccess($row['candidateJobOrderID']) || !CandidateAuthorization::canAccessCandidate($candidate)) return null;
            $jobRecord = (new JobOrders())->get($job);
            if (!$jobRecord || ($jobRecord['isAdminHidden'] && $session->getAccessLevel('joborders.hidden') < ACCESS_LEVEL_SA)) return null;
            $record = $pipelines->get($candidate, $job);
            if (!$record || $record['candidateJobOrderID'] != $row['candidateJobOrderID'] ||
                $record['statusID'] != $row['oldStatusID'] || empty($record['status'])) return null;
            return $record['status'];
        }
        catch (Throwable $error) { return null; }
    }

    public static function currentStatusAdvice($status)
    {
        return $status !== null ? ' The candidate is now at ' . $status . '.' :
            ' Review the current status before continuing.';
    }

    /** Native completion window for uncertain or repeated status requests. */
    public static function showSourceReview($message, $jobMode)
    {
        $template = new Template();
        $template->assign('isFinishedMode', true);
        $template->assign('isJobOrdersMode', $jobMode);
        $template->assign('reviewOnly', true);
        $template->assign('sourceNotice', $message);
        $template->display('./modules/candidates/ChangeStatusModal.tpl');
    }

    public static function offer($event, $jobMode)
    {
        if (!$event) return '';
        $event['parentType'] = $jobMode ? DATA_ITEM_JOBORDER : DATA_ITEM_CANDIDATE;
        try
        {
            $matches = (new Tasks())->submissionMatches($event);
            $reference = self::issue(array('kind' => 'task', 'event' => $event));
            if ($matches)
                self::finish($reference, 'task', array('saved' => false, 'taskIDs' => array_column($matches, 'taskID')));
            return array('reference' => $reference, 'matches' => $matches);
        }
        catch (Throwable $error) { return ''; }
    }

    /** Known rollback permits correction of this form, with a fresh claim. */
    public static function retry($reference, $entry)
    {
        self::finish($reference, 'task', array());
        return self::issue(array('kind' => 'task', 'event' => $entry['event']));
    }

    public static function originURL($event, $reference = null)
    {
        $tasks = new Tasks();
        try
        {
            $type = (int) $event['parentType'];
            $id = $type === DATA_ITEM_JOBORDER ? $event['jobOrderID'] : $event['candidateID'];
            $tasks->getParentContext($type, $id);
            $url = TaskPresentation::parentURL($type, $id);
            if ($reference !== null) $url .= '&submissionResult=' . rawurlencode($reference);
            if ($type === DATA_ITEM_JOBORDER)
            {
                $return = self::pipelineReturn($event['return'] ?? array());
                return $url . ($return ? '&' . http_build_query($return) : '') . ($reference !== null ? '#submission-follow-up-result' : '#ajaxPipelineControl');
            }
            return $url . ($reference !== null ? '#submission-follow-up-result' : '#candidate-pipeline');
        }
        catch (Throwable $e) { return CATSUtility::getIndexName() . '?m=tasks&assignedTo=all'; }
    }
}
