<?php

include_once(LEGACY_ROOT . '/lib/RecruitmentRequirements.php');
include_once(LEGACY_ROOT . '/lib/Desks.php');
include_once(LEGACY_ROOT . '/lib/DateUtility.php');
include_once(LEGACY_ROOT . '/lib/Pager.php');

/** Personal monthly targets, backed by native Settings and History. */
class StageTargets
{
    public const MEASURES = array(
        'conversations' => 'Recorded client conversations',
        'meetings' => 'Recorded client meetings',
        'instructions' => 'Effective instructions acquired'
    );

    private $db;
    private $session;

    public function __construct()
    {
        $this->db = DatabaseConnection::getInstance();
        $this->session = $_SESSION['CATS'];
    }

    public static function month($month)
    {
        if (!is_string($month) || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month))
            throw new InvalidArgumentException('Invalid report month.');
        return $month;
    }

    private function today()
    {
        return date('Y-m-d', time() + (int) ($this->session->getTimeZoneOffset() * 3600));
    }

    private function viewer()
    {
        if (!$this->session->isLoggedIn() || $this->session->getUserID() <= 0)
            throw new RuntimeException('Stage targets unavailable.');
        return (int) $this->session->getUserID();
    }

    public function canMaintain()
    {
        return $this->session->isLoggedIn() && $this->session->getUserID() > 0 &&
            $this->session->getRealAccessLevel() >= ACCESS_LEVEL_SA &&
            $this->session->getAccessLevel('settings.stageTargets') >= ACCESS_LEVEL_SA &&
            ($this->db->getAssoc('SELECT access_level FROM user WHERE user_id = ' . $this->viewer())['access_level'] ??
                ACCESS_LEVEL_DISABLED) > ACCESS_LEVEL_DISABLED;
    }

    private function authorizeSettings()
    {
        if (!$this->canMaintain()) throw new RuntimeException('Administrator access required.');
    }

    private function users($viewer = null)
    {
        return array_column($this->db->getAllAssoc("SELECT user_id, desk_id, access_level,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', first_name, last_name)), ''), user_name) AS name
            FROM user WHERE user_id > 0 AND COALESCE(is_demo,0)=0" .
            ($viewer === null ? '' : ' AND user_id = ' . $viewer) . ' ORDER BY name, user_id'), null, 'user_id');
    }

    private function targetRows($month, $user = null)
    {
        $match = $user === null ? ' LIKE ' . $this->db->makeQueryString($month . '.%') :
            ' = ' . $this->db->makeQueryString($month . '.' . $user);
        $rows = $this->db->getAllAssoc('SELECT settings_id, setting, value FROM settings WHERE settings_type = ' .
            SETTINGS_STAGE_TARGETS . ' AND setting' . $match . ' ORDER BY settings_id');
        $targets = array();
        foreach ($rows as $row)
        {
            $id = (int) substr($row['setting'], 8);
            $targets[$id] = array('version'=>(int) $row['settings_id'], 'values'=>json_decode($row['value'], true, 512, JSON_THROW_ON_ERROR));
        }
        return $targets;
    }

    public function settings($month, $user)
    {
        $this->authorizeSettings();
        $month = self::month($month ?? substr($this->today(), 0, 7));
        $targets = $this->targetRows($month);
        $users = array_filter($this->users(), fn($row) =>
            $row['access_level'] > ACCESS_LEVEL_DISABLED || isset($targets[$row['user_id']]));
        $user = $user === null || $user === '' ? null : RecruitmentRequirements::id($user);
        if ($user !== null && !isset($users[$user])) throw new InvalidArgumentException('Recruiter unavailable.');
        $current = array('version'=>0, 'values'=>array_fill_keys(array_keys(self::MEASURES), null));
        if ($user !== null && isset($targets[$user])) $current = $targets[$user];
        $history = $user === null ? array() : $this->db->getAllAssoc("SELECT h.the_field, h.previous_value, h.new_value,
            h.set_date, h.entered_by, COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.user_name) AS editor
            FROM history h LEFT JOIN user u ON u.user_id=h.entered_by WHERE h.data_item_type = " . DATA_ITEM_USER .
            ' AND h.data_item_id = ' . $user . ' AND LEFT(h.the_field, 21) = ' .
            $this->db->makeQueryString('stage_target.' . $month . '.') . ' ORDER BY h.history_id DESC');
        return compact('month', 'user', 'users', 'current', 'history');
    }

    public function save($month, $user, $version, $values, $csrf)
    {
        $this->authorizeSettings();
        if (!$this->session->isCSRFTokenValid($csrf)) throw new InvalidArgumentException('Invalid security token.');
        $month = self::month($month);
        $user = RecruitmentRequirements::id($user);
        $version = self::nonnegative($version);
        if (!is_array($values) || count($values) !== count(self::MEASURES) || array_diff_key(self::MEASURES, $values))
            throw new InvalidArgumentException('Supply a value or blank for each measure.');
        $next = array();
        foreach (self::MEASURES as $key => $label)
            $next[$key] = $values[$key] === '' ? null : self::nonnegative($values[$key]);

        if (!$this->db->beginTransaction()) throw new RuntimeException('Unable to start target update.');
        try
        {
            // Serialize all edits for this recruiter, including the first save for a month.
            $recruiter = $this->db->getAssoc('SELECT access_level, is_demo FROM user WHERE user_id = ' . $user . ' FOR UPDATE');
            $stored = $this->targetRows($month, $user)[$user] ?? null;
            if (!$recruiter || $recruiter['is_demo'] || (!$stored && $recruiter['access_level'] <= ACCESS_LEVEL_DISABLED))
                throw new InvalidArgumentException('Recruiter unavailable.');
            $previous = $stored['values'] ?? array_fill_keys(array_keys(self::MEASURES), null);
            if ($previous !== $next)
            {
                if (($stored['version'] ?? 0) !== $version)
                    throw new DomainException('Targets changed since you opened this form. Review the latest values before saving.');
                $setting = $this->db->makeQueryString($month . '.' . $user);
                if (($stored && !$this->db->query('DELETE FROM settings WHERE settings_id = ' . $stored['version'])) ||
                    !$this->db->query('INSERT INTO settings (settings_type, setting, value) VALUES (' . SETTINGS_STAGE_TARGETS .
                        ', ' . $setting . ', ' . $this->db->makeQueryString(json_encode($next, JSON_THROW_ON_ERROR)) . ')'))
                    throw new RuntimeException('Unable to save stage targets.');

                $history = new History();
                foreach (self::MEASURES as $key => $label)
                {
                    if ($previous[$key] === $next[$key]) continue;
                    if (!$history->storeHistoryData(DATA_ITEM_USER, $user, 'stage_target.' . $month . '.' . $key,
                        $previous[$key], $next[$key], 'Monthly stage target changed'))
                        throw new RuntimeException('Unable to audit stage target change.');
                }
            }
            if (!$this->db->commitTransaction()) throw new RuntimeException('Unable to commit stage targets.');
        }
        catch (Throwable $e)
        {
            $this->db->rollbackTransaction();
            throw $e;
        }
    }

    private static function nonnegative($value)
    {
        if ((!is_string($value) && !is_int($value)) ||
            !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $value) || $value > 2147483647)
            throw new InvalidArgumentException('Enter a whole number from 0 to 2147483647.');
        return (int) $value;
    }

    public static function progress($actual, $target, $elapsed, $days, $complete)
    {
        $expected = $target === null || $elapsed === 0 ? null : $target * $elapsed / $days;
        $status = 'N/A';
        if ($complete && $actual !== null && $expected > 0)
        {
            // Compare whole numbers so rounding at 80% and 100% cannot affect the status.
            $observed = $actual * $days;
            $due = $target * $elapsed;
            $status = $observed >= $due ? 'Green' : ($observed * 5 >= $due * 4 ? 'Amber' : 'Red');
        }
        return compact('actual', 'target', 'expected', 'status');
    }

    public function report($query, ?JobOrders $reportJobs = null, $allowEmptyDesk = false)
    {
        $viewer = $this->viewer();
        $manager = $this->session->getAccessLevel('reports.show') >= ACCESS_LEVEL_SA;
        $can = fn($action) => $this->session->getAccessLevel($action) >= ACCESS_LEVEL_READ;
        if (!$can('reports.show')) throw new RuntimeException('Stage targets unavailable.');
        foreach (array('month', 'scope', 'desk', 'recruiter', 'measure', 'cutoff', 'page') as $field)
        {
            if (array_key_exists($field, $query) && !is_string($query[$field]))
                throw new InvalidArgumentException('Invalid stage targets selection.');
        }
        $today = $this->today();
        $month = self::month($query['month'] ?? substr($today, 0, 7));
        $start = $month . '-01';
        $days = (int) (new DateTimeImmutable($start))->format('t');
        $latest = min($today, $month . '-' . $days);
        $cutoff = $query['cutoff'] ?? ($latest < $start ? null : $latest);
        if ($cutoff !== null && (!DateUtility::isValidDatabaseDateTime($cutoff . ' 00:00:00') ||
            $cutoff < $start || $cutoff > $latest))
            throw new InvalidArgumentException('Invalid stage targets cutoff.');
        $elapsed = $cutoff === null ? 0 : (int) substr($cutoff, 8, 2);

        $scope = $query['scope'] ?? 'mine';
        $desk = $query['desk'] ?? 'auto';
        $measure = $query['measure'] ?? null;
        $recruiter = isset($query['recruiter']) ? RecruitmentRequirements::id($query['recruiter']) : null;
        if (!in_array($scope, array('mine', 'desk', 'everything'), true) ||
            (($measure === null) !== ($recruiter === null)) || ($measure !== null && !isset(self::MEASURES[$measure])))
            throw new InvalidArgumentException('Invalid stage targets selection.');
        $page = self::nonnegative($query['page'] ?? 1);
        $allDesks = array_column((new Desks())->getAll(true), 'name', 'deskID');
        $allDesks[0] = 'Unassigned Desk';
        $users = $this->users($manager ? null : $viewer);
        if (($users[$viewer]['access_level'] ?? ACCESS_LEVEL_DISABLED) <= ACCESS_LEVEL_DISABLED)
            throw new RuntimeException('Stage targets unavailable.');

        $canActivity = $can('companies.show') && $can('activity.listByViewDataGrid');
        $canInstructions = $can('companies.show') && $can('joborders.show');
        $available = array('conversations'=>$canActivity, 'meetings'=>$canActivity, 'instructions'=>$canInstructions);
        $targets = $this->targetRows($month, $manager ? null : $viewer);
        $users = array_filter($users, fn($user) => (int) $user['user_id'] === $viewer ||
            (($canActivity || $canInstructions) &&
                ($user['access_level'] > ACCESS_LEVEL_DISABLED || !empty(array_filter($targets[$user['user_id']]['values'] ?? array(),
                    fn($target) => $target !== null)))));
        $myDesk = (int) $users[$viewer]['desk_id'];
        $selectedDesk = $desk === 'auto' ? $myDesk : self::nonnegative($desk);
        $deskChoices = array();
        foreach ($users as $user)
        {
            $id = (int) $user['desk_id'];
            $deskChoices[$id] = $allDesks[$id] ?? ('Former Desk #' . $id);
        }
        asort($deskChoices, SORT_NATURAL | SORT_FLAG_CASE);
        if ($scope === 'desk' && !$allowEmptyDesk && !isset($deskChoices[$selectedDesk]))
            throw new InvalidArgumentException('Stage targets Desk unavailable.');
        $users = array_filter($users, fn($user) => match ($scope) {
            'mine' => (int) $user['user_id'] === $viewer,
            'desk' => (int) $user['desk_id'] === $selectedDesk,
            'everything' => true
        });
        if ($recruiter !== null && (!isset($users[$recruiter]) || !$available[$measure]))
            throw new RuntimeException('Contributing records unavailable.');

        $counts = $gaps = $details = $lastPage = array();
        $pageStart = max(0, $page - 1) * 25;
        $add = function ($id, $key, $row) use (&$counts, &$gaps, &$details, &$lastPage, $recruiter, $measure, $pageStart) {
            if (isset($row['restricted']))
            {
                $gaps[$id][$key] = true;
                return;
            }
            $index = $counts[$id][$key] ?? 0;
            $counts[$id][$key] = $index + 1;
            if ($id !== $recruiter || $key !== $measure) return;
            if ($index % 25 === 0) $lastPage = array();
            $lastPage[] = $row;
            if ($index >= $pageStart && $index < $pageStart + 25) $details[] = $row;
        };
        $jobs = $reportJobs ?? new JobOrders();
        $actors = array_keys($users);
        if ($actors && $cutoff !== null && $canActivity)
        {
            foreach ((new ActivityEntries())->getOperationsRows($start, $cutoff, $jobs, $actors) as $activity)
            {
                $key = (int) $activity['type'] === ACTIVITY_CALL_TALKED ? 'conversations' : 'meetings';
                $add((int) $activity['actor'], $key, $activity);
            }
        }
        if ($actors && $cutoff !== null && $canInstructions)
        {
            foreach ((new RecruitmentRequirements())->getStageTargetRows($start, $cutoff, $jobs, $actors) as $instruction)
                $add((int) $instruction['acquirer'], 'instructions', $instruction);
        }

        $rows = array();
        foreach ($users as $id => $user)
        {
            foreach ($available as $key => $readable)
            {
                if ($id !== $viewer && !$readable) continue;
                $partial = !empty($gaps[$id][$key]);
                $rows[$id][$key] = self::progress($readable ? ($counts[$id][$key] ?? 0) : null,
                    $targets[$id]['values'][$key] ?? null, $elapsed, $days, $readable && !$partial) +
                    array('partial'=>$partial);
            }
        }
        $detailCount = $recruiter === null ? 0 : ($counts[$recruiter][$measure] ?? 0);
        $pager = new Pager($detailCount, 25, $page);
        if (!$details) $details = $lastPage;
        $myDeskName = $deskChoices[$myDesk];
        $selectedDeskName = $deskChoices[$selectedDesk] ?? 'Unavailable';
        return compact('month', 'cutoff', 'elapsed', 'days', 'scope', 'desk', 'myDeskName', 'selectedDeskName',
            'deskChoices', 'recruiter', 'measure', 'details', 'pager', 'users', 'rows') +
            array('canMaintain'=>$this->canMaintain());
    }
}
