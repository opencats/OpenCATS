<?php
/*
 * OpenCATS
 *
 * Portions Copyright (C) 2005-2007 Cognizo Technologies, Inc.
 * Originally released as part of CATS Standard Edition under the
 * CATS Public License 1.1a.
 *
 * See LICENSE.md.
 */

include_once(LEGACY_ROOT . '/lib/Pipelines.php');
include_once(LEGACY_ROOT . '/lib/JobOrderStatuses.php');

/**
 *	Statistics Library
 *	@package    CATS
 *	@subpackage Library
 */
class Statistics
{
    private const CLIENT_REPORT_METRICS = array(
        'coverage'=>array(
            'Current relationship coverage'=>array('companies'=>'Eligible companies', 'withinPolicy'=>'Within contact policy',
                'nextAction'=>'Qualifying next action', 'overdue'=>'Overdue follow-up', 'stale'=>'Stale',
                'noContact'=>'No recorded meaningful contact'),
            'Selected-period client activity'=>array('clientActivity'=>'Recorded activities')),
        'business'=>array(
            'Client engagement in the period'=>array('calls'=>'Call attempts', 'conversations'=>'Recorded conversations',
                'meetings'=>'Recorded meetings'),
            'Requirements and instructions in the period'=>array('identified'=>'Requirements identified',
                'qualified'=>'Qualifications recorded', 'instructions'=>'Effective instructions acquired'),
            'Identified requirement conversion'=>array('cohort'=>'Eligible identified requirements'),
            'Current active Job coverage'=>array('activeJobs'=>'Active Jobs', 'jobFollowUp'=>'Jobs with a dated open follow-up'),
            'Recruitment outcomes in the period'=>array('submissions'=>'Submissions recorded', 'interviews'=>'Interview stage recorded',
                'offers'=>'Offers recorded', 'placements'=>'Placements recorded')));

    private $_db;
    private $_timeZoneOffset;


    public function __construct()
    {
        $this->_db = DatabaseConnection::getInstance();

        // FIXME: Session coupling...
        $this->_timeZoneOffset = $_SESSION['CATS']->getTimeZoneOffset();
    }


    /** Strict GET contract shared by the landing page and its contributing-record views. */
    public static function operationsFilters($input)
    {
        $filters = array('range' => 'month', 'start' => '', 'end' => '', 'recruiter' => 'all',
            'desk' => 'all', 'view' => 'overview', 'page' => '1', 'comparisonPage' => '1',
            'progress'=>'all', 'milestone'=>'submissions', 'outcomeSort'=>'date', 'outcomeDirection'=>'desc');
        $clientView = self::CLIENT_REPORT_METRICS[is_string($input['view'] ?? null) ? $input['view'] : ''] ?? null;
        if ($clientView)
            $filters += array('clientScope'=>'mine', 'clientDesk'=>'auto', 'clientMetric'=>array_key_first(reset($clientView)));
        if (($input['view'] ?? null) === 'tasks')
            $filters['taskFilter'] = 'all';
        if (array_key_exists('dashboard', $input))
        {
            if ($input['dashboard'] !== '1') throw new InvalidArgumentException('Invalid dashboard selection.');
            $filters['dashboard'] = '1';
            $filters['month'] = '';
            if (array_key_exists('cutoff', $input)) $filters['cutoff'] = '';
        }
        foreach ($filters as $key => $default)
        {
            if (isset($input[$key]) && !is_string($input[$key])) throw new InvalidArgumentException('Invalid reporting filter.');
            if (isset($input[$key])) $filters[$key] = $input[$key];
        }
        if (isset($filters['taskFilter']) && !in_array($filters['taskFilter'], array('all','overdue'), true))
            throw new InvalidArgumentException('Invalid Task reporting selection.');
        if (isset($filters['dashboard']))
        {
            include_once(LEGACY_ROOT . '/lib/StageTargets.php');
            StageTargets::month($filters['month']);
            if (isset($filters['cutoff']) && !DateUtility::isValidDatabaseDateTime($filters['cutoff'] . ' 00:00:00'))
                throw new InvalidArgumentException('Invalid dashboard target cutoff.');
        }
        if (!in_array($filters['range'], array('week','month','quarter','custom'), true) ||
            (!$clientView && !in_array($filters['view'], array('overview','activity','jobs','tasks','warnings','outcomes','conversion'), true)))
            throw new InvalidArgumentException('Invalid reporting selection.');
        if ($clientView && (!in_array($filters['clientScope'], array('mine','desk','everything'), true) ||
            ($filters['clientDesk'] !== 'auto' && (!preg_match('/^(0|[1-9][0-9]{0,9})$/D', $filters['clientDesk']) ||
                $filters['clientDesk'] > 2147483647)) ||
            !isset(array_merge(...array_values($clientView))[$filters['clientMetric']])))
            throw new InvalidArgumentException('Invalid client reporting selection.');
        if (!in_array($filters['milestone'], array('submissions','interviews','offers','placements'), true) ||
            !in_array($filters['outcomeSort'], array('date','candidate','job','repeats'), true) ||
            !in_array($filters['outcomeDirection'], array('asc','desc'), true))
            throw new InvalidArgumentException('Invalid outcome selection.');
        if (!in_array($filters['progress'],array('all','eligible','progressing','interviews','offers','placements','late'),true))
            throw new InvalidArgumentException('Invalid conversion selection.');
        foreach (array('recruiter','desk','page','comparisonPage') as $field)
            if (!(in_array($field, array('recruiter','desk'), true) && $filters[$field] === 'all') &&
                (!preg_match('/^(0|[1-9][0-9]*)$/D', $filters[$field]) || strlen($filters[$field]) > 10 || $filters[$field] > 2147483647))
                throw new InvalidArgumentException('Invalid reporting scope.');
        if ($filters['page'] === '0' || $filters['comparisonPage'] === '0') throw new InvalidArgumentException('Invalid reporting page.');
        $today = new DateTimeImmutable(($clientView || isset($filters['dashboard'])) ?
            date('Y-m-d', time() + (int) ($_SESSION['CATS']->getTimeZoneOffset() * 3600)) :
            DateUtility::getAdjustedDate('Y-m-d'));
        if ($filters['range'] !== 'custom')
        {
            $filters['end'] = $today->format('Y-m-d');
            $filters['start'] = match ($filters['range']) {
                'week' => $today->modify('monday this week')->format('Y-m-d'),
                'month' => $today->format('Y-m-01'),
                'quarter' => sprintf('%s-%02d-01', $today->format('Y'), 1 + 3 * intdiv((int) $today->format('n') - 1, 3))
            };
        }
        foreach (array('start','end') as $field)
            if (!DateUtility::isValidDatabaseDateTime($filters[$field] . ' 00:00:00'))
                throw new InvalidArgumentException('Choose valid reporting dates.');
        if ($filters['start'] > $filters['end'] || $filters['end'] > $today->format('Y-m-d') ||
            DateUtility::getCalendarDaysBetween($filters['start'], $filters['end']) > 366)
            throw new InvalidArgumentException('Choose an ordered reporting range of at most 367 days ending today or earlier.');
        return $filters;
    }

    /** Equal elapsed calendar-day windows; a shorter previous month/quarter caps both windows. */
    public static function operationsComparisonPeriod($filters)
    {
        $filters = self::operationsFilters($filters);
        $start = new DateTimeImmutable($filters['start']);
        $days = DateUtility::getCalendarDaysBetween($filters['start'], $filters['end']) + 1;
        $previous = $start->modify(match ($filters['range']) {
            'week' => '-7 days', 'month' => '-1 month', 'quarter' => '-3 months',
            'custom' => '-' . $days . ' days'
        });
        if (in_array($filters['range'], array('month','quarter'), true))
        {
            $capacity = (int) $previous->diff($start)->format('%a');
            $days = min($days, $capacity);
        }
        return array('currentStart'=>$start->format('Y-m-d'), 'currentEnd'=>$start->modify('+' . ($days - 1) . ' days')->format('Y-m-d'),
            'previousStart'=>$previous->format('Y-m-d'), 'previousEnd'=>$previous->modify('+' . ($days - 1) . ' days')->format('Y-m-d'),
            'days'=>$days);
    }

    /** Native read population only. Ownership and Desk selections never grant access. */
    public function getOperations($filters)
    {
        $filters = self::operationsFilters($filters);
        $this->authorizeOperations();
        if (isset(self::CLIENT_REPORT_METRICS[$filters['view']])) return $this->getClientOperations($filters);
        if ($filters['view'] === 'conversion')
        {
            $conversion = $this->getCandidateConversion($filters);
            return array('filters'=>$filters,'choices'=>$conversion['choices'],'conversion'=>$conversion);
        }
        if ($filters['view'] === 'outcomes')
        {
            $outcomes = $this->getRecruitmentOutcomes($filters);
            return array('filters'=>$filters, 'choices'=>$outcomes['choices'], 'outcomes'=>$outcomes);
        }
        return $this->getOperationalReport($filters, new JobOrders());
    }

    private function authorizeOperations()
    {
        include_once(LEGACY_ROOT . '/lib/Tasks.php');
        include_once(LEGACY_ROOT . '/lib/ActivityEntries.php');
        include_once(LEGACY_ROOT . '/lib/WarningReviews.php');
        include_once(LEGACY_ROOT . '/lib/Pager.php');
        if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() || $_SESSION['CATS']->getUserID() <= 0 ||
            $_SESSION['CATS']->getAccessLevel('reports.show') < ACCESS_LEVEL_READ)
            throw new RuntimeException('Reports unavailable.');
        $actor = $this->_db->getAssoc('SELECT access_level, desk_id, is_demo FROM user WHERE user_id = ' . (int) $_SESSION['CATS']->getUserID());
        if (!$actor || $actor['access_level'] <= ACCESS_LEVEL_DISABLED) throw new RuntimeException('Reports unavailable.');
        return $actor;
    }

    /**
     * Shared summaries for the Reports management dashboard. Every count and link uses the
     * native report's population, including the independently authorised target results.
     */
    public function getManagementDashboard($input)
    {
        $actor = $this->authorizeOperations();
        include_once(LEGACY_ROOT . '/lib/StageTargets.php');
        foreach (array('scope', 'desk', 'range', 'start', 'end', 'month', 'cutoff') as $key)
            if (array_key_exists($key, $input) && !is_string($input[$key]))
                throw new InvalidArgumentException('Invalid dashboard selection.');
        $viewer = (int) $_SESSION['CATS']->getUserID();
        $scope = $input['scope'] ?? 'mine';
        $desk = $input['desk'] ?? 'auto';
        $period = array_intersect_key($input, array_flip(array('range','start','end')));
        $businessFilters = self::operationsFilters($period + array('view'=>'business', 'clientScope'=>$scope, 'clientDesk'=>$desk));
        $period = array_intersect_key($businessFilters, array_flip(array('range','start','end')));
        $myDesk = max(0, (int) $actor['desk_id']);
        $selectedDesk = $desk === 'auto' ? $myDesk : (int) $desk;
        $clients = array('clientScope'=>$scope, 'clientDesk'=>(string) $selectedDesk);
        // The common event dates have already been validated on the client report's
        // session calendar. The current workload uses its existing native clock.
        $operational = $period + array('view'=>'warnings','page'=>'1',
            'recruiter'=>$scope === 'mine' ? (string) $viewer : 'all',
            'desk'=>$scope === 'desk' ? (string) $selectedDesk : 'all');

        $targetQuery = array_intersect_key($input, array_flip(array('month','cutoff'))) +
            array('scope'=>$scope, 'desk'=>(string) $selectedDesk);
        $jobs = new JobOrders();
        $targets = null;
        try
        {
            // A Desk can be valid in another report yet have no eligible target users.
            $targets = (new StageTargets())->report($targetQuery, $jobs, true);
        }
        catch (RuntimeException $e)
        {
            // Demo accounts are excluded from the native target population.
            if (!$actor['is_demo'] || $e->getMessage() !== 'Stage targets unavailable.') throw $e;
        }
        $now = time();
        $business = $this->getClientOperations($businessFilters, true, $jobs, $now);
        $coverage = $this->getClientOperations(self::operationsFilters(array_replace($period, array('range'=>'custom')) +
            $clients + array('view'=>'coverage')), true, $jobs, $now);
        $work = $this->getOperationalReport($operational, $jobs, true);
        $deskChoices = $business['deskChoices'] + $coverage['deskChoices'] + $work['choices']['desk'] +
            ($targets['deskChoices'] ?? array());
        // The suggested Desk remains valid even when no source contributes a row.
        if (!isset($deskChoices[$myDesk]))
        {
            $desks = array_column((new Desks())->getAll(true), 'name', 'deskID');
            $deskChoices[$myDesk] = $myDesk === 0 ? 'Unassigned Desk' : ($desks[$myDesk] ?? ('Former Desk #' . $myDesk));
        }
        if ($scope === 'desk' && !isset($deskChoices[$selectedDesk]))
            throw new InvalidArgumentException('Dashboard Desk unavailable.');
        if (isset($deskChoices[0])) $deskChoices[0] = 'Unassigned Desk';
        asort($deskChoices, SORT_NATURAL | SORT_FLAG_CASE);

        $month = $targets['month'] ?? StageTargets::month($input['month'] ?? substr($business['asOf'], 0, 7));
        $cutoff = $targets['cutoff'] ?? null;
        // Preserve the explicitly selected dates in links, even if the calendar rolls over.
        $detailPeriod = array('range'=>'custom', 'start'=>$period['start'], 'end'=>$period['end']);
        $context = array('dashboard'=>'1', 'month'=>$month);
        if ($cutoff !== null) $context['cutoff'] = $cutoff;
        $url = fn($params, $fragment = '') => CATSUtility::getIndexName() . '?' .
            http_build_query(array('m'=>'reports') + $params) . $fragment;
        $operationsURL = fn($params, $fragment = '') => $url(array('a'=>'reports') + $params + $detailPeriod + $context, $fragment);
        $metrics = array();
        foreach (array(
            'business'=>array('conversations','meetings','identified','qualified','instructions','activeJobs','submissions','interviews','offers','placements'),
            'coverage'=>array('stale','overdue')
        ) as $view=>$keys)
        {
            $report = $view === 'business' ? $business : $coverage;
            foreach ($keys as $key)
            {
                $value = $report['totals'][$key];
                $metrics[$view === 'coverage' && $key === 'overdue' ? 'overdueAccounts' : $key] =
                    array('value'=>$value, 'url'=>$value === null ? null :
                        $operationsURL(array('view'=>$view, 'clientMetric'=>$key) + $clients, '#client-records'));
            }
        }
        foreach (array('overdue'=>'tasks', 'warnings'=>'warnings') as $key=>$view)
        {
            $value = $work['available'][$view] ? $work['totals'][$key] : null;
            $params = array('view'=>$view, 'recruiter'=>$operational['recruiter'], 'desk'=>$operational['desk']);
            if ($view === 'tasks') $params['taskFilter'] = 'overdue';
            $metrics[$key === 'overdue' ? 'overdueTasks' : 'warnings'] = array('value'=>$value,
                'url'=>$value === null ? null : $operationsURL($params, '#operations-records'));
        }
        $cohort = array('eligible'=>$business['totals']['cohort'], 'linked'=>$business['totals']['cohort'] === null ? null : $business['linked'],
            'rate'=>$business['rate'], 'cutoff'=>$business['asOf'],
            'url'=>$business['totals']['cohort'] === null ? null :
                $operationsURL(array('view'=>'business', 'clientMetric'=>'cohort') + $clients, '#client-records'));

        if ($targets !== null)
        {
            $targetParams = array('a'=>'stageTargets','month'=>$month,'cutoff'=>$cutoff,'scope'=>$scope,'desk'=>(string) $selectedDesk);
            // No link to a Desk the native target report cannot select. The personal report remains available.
            $targets['urlScope'] = $scope;
            if ($scope === 'desk' && !isset($targets['deskChoices'][$selectedDesk]))
            {
                $targets['urlScope'] = 'mine';
                $targets['url'] = $url(array_replace($targetParams, array('scope'=>'mine','desk'=>'auto')));
            }
            else $targets['url'] = $url($targetParams);
            $targets['canViewPeers'] = $_SESSION['CATS']->getAccessLevel('reports.show') >= ACCESS_LEVEL_SA;
            $targets['distribution'] = array();
            foreach (StageTargets::MEASURES as $measure=>$label)
            {
                $distribution = array('Green'=>0, 'Amber'=>0, 'Red'=>0, 'N/A'=>0, 'visible'=>0, 'partial'=>0);
                foreach ($targets['rows'] as $id=>&$row)
                {
                    if (!isset($row[$measure])) continue;
                    ++$distribution[$row[$measure]['status']];
                    ++$distribution['visible'];
                    if ($row[$measure]['partial']) ++$distribution['partial'];
                    $row[$measure]['url'] = $row[$measure]['actual'] === null ? null :
                        $url($targetParams + array('recruiter'=>(string) $id, 'measure'=>$measure), '#target-records');
                }
                unset($row);
                $targets['distribution'][$measure] = $distribution;
            }
            unset($targets['details'], $targets['pager'], $targets['measure'], $targets['recruiter']);
        }
        return array('scope'=>$scope, 'desk'=>$desk, 'selectedDesk'=>$selectedDesk, 'myDesk'=>$myDesk,
            'deskChoices'=>$deskChoices, 'period'=>$period, 'asOf'=>$business['asOf'],
            'workAsOf'=>$work['asOf'], 'targetMonth'=>$month, 'targetCutoff'=>$cutoff,
            'targetCutoffFilter'=>$input['cutoff'] ?? '',
            'metrics'=>$metrics, 'cohort'=>$cohort, 'targets'=>$targets);
    }

    /** A contributing Desk from a different dashboard section may have zero rows here. */
    private function dashboardDeskName($filters, $desk)
    {
        $input = array_intersect_key($filters, array_flip(array('range','start','end','month','cutoff')));
        $dashboard = $this->getManagementDashboard($input + array('scope'=>'desk','desk'=>(string) $desk));
        return $dashboard['deskChoices'][$desk];
    }

    private function getOperationalReport($filters, JobOrders $reportJobs, $summary = false)
    {
        $can = fn($key) => $_SESSION['CATS']->getAccessLevel($key) >= ACCESS_LEVEL_READ;
        $asOf = DateUtility::getAdjustedDate('Y-m-d');
        $available = array('activity' => $can('activity.listByViewDataGrid'),
            'jobs' => $can('joborders.list') && $can('joborders.show'),
            'tasks' => $can('tasks.list') && $can('tasks.show'));
        $available['warnings'] = $available['tasks'] && $available['jobs'] && $can('candidates.show') &&
            $can('companies.show') && $can('contacts.show') && $available['activity'];
        $totals = array('activity'=>0, 'jobs'=>0, 'tasks'=>0, 'overdue'=>0, 'warnings'=>0);
        $groups = array('recruiter'=>array(), 'desk'=>array());
        $choices = array('recruiter'=>array(), 'desk'=>array());
        // Zero-activity users are included only as comparison labels, never as authority.
        $users = $this->_db->getAllAssoc("SELECT user_id, CONCAT_WS(' ',first_name,last_name) AS name, access_level, desk_id FROM user ORDER BY first_name,last_name,user_id");
        $userNames = array_column($users, 'name', 'user_id');
        $userNames[0] = 'Unassigned';
        $deskNames = array_column((new Desks())->getAll(true), 'name', 'deskID');
        $deskNames[0] = 'Unassigned / no Job Desk';
        $details = $lastPage = array();
        $detailCount = 0;
        $trend = array();
        $dispositions = array('remind_later'=>array(), 'close'=>array(), 'reappeared'=>array());
        $reviewActions = 0;
        $repeatedReviews = 0;
        $warningJobs = array();
        $offset = ((int) $filters['page'] - 1) * 25;
        $empty = array('activity'=>0,'calls'=>0,'conversations'=>0,'emails'=>0,'meetings'=>0,'statusChanges'=>0,'other'=>0,'jobs'=>0,'tasks'=>0,'overdue'=>0,'warnings'=>0);
        $add = function ($kind, $row) use (&$totals, &$groups, &$choices, &$details, &$lastPage, &$detailCount, &$trend,
            $filters, $offset, $empty, $userNames, $deskNames, $summary) {
            $actor = max(0, (int) ($row['actor'] ?? 0));
            $desk = max(0, (int) ($row['desk'] ?? 0));
            // Filter options are derived from readable contributing records before scope filtering.
            $choices['recruiter'][$actor] = $userNames[$actor] ?? ('Former user #' . $actor);
            $choices['desk'][$desk] = $deskNames[$desk] ?? ('Former Desk #' . $desk);
            if (($filters['recruiter'] !== 'all' && (int) $filters['recruiter'] !== $actor) ||
                ($filters['desk'] !== 'all' && (int) $filters['desk'] !== $desk)) return false;
            ++$totals[$kind];
            if ($kind === 'tasks' && $row['overdue']) ++$totals['overdue'];
            if ($summary) return true;
            foreach (array('recruiter'=>$actor,'desk'=>$desk) as $dimension=>$key)
            {
                if (!isset($groups[$dimension][$key])) $groups[$dimension][$key] = $empty;
                ++$groups[$dimension][$key][$kind];
                if ($kind === 'tasks' && $row['overdue']) ++$groups[$dimension][$key]['overdue'];
                if ($kind === 'activity')
                {
                    if (in_array((int) $row['type'], array(ACTIVITY_CALL,ACTIVITY_CALL_TALKED,ACTIVITY_CALL_LVM,ACTIVITY_CALL_MISSED), true)) ++$groups[$dimension][$key]['calls'];
                    if ((int) $row['type'] === ACTIVITY_CALL_TALKED) ++$groups[$dimension][$key]['conversations'];
                    if ((int) $row['type'] === ACTIVITY_EMAIL) ++$groups[$dimension][$key]['emails'];
                    if ((int) $row['type'] === ACTIVITY_MEETING) ++$groups[$dimension][$key]['meetings'];
                    if ((int) $row['type'] === ACTIVITY_STATUS_CHANGE) ++$groups[$dimension][$key]['statusChanges'];
                    if (!in_array((int) $row['type'], array(ACTIVITY_CALL,ACTIVITY_CALL_TALKED,ACTIVITY_CALL_LVM,
                        ACTIVITY_CALL_MISSED,ACTIVITY_EMAIL,ACTIVITY_MEETING,ACTIVITY_STATUS_CHANGE), true))
                        ++$groups[$dimension][$key]['other'];
                }
            }
            if ($kind === 'activity') $trend[$row['sourceDate']] = ($trend[$row['sourceDate']] ?? 0) + 1;
            if ($filters['view'] === $kind &&
                ($kind !== 'tasks' || ($filters['taskFilter'] ?? 'all') !== 'overdue' || $row['overdue']))
            {
                $row += array('actorName'=>$userNames[$actor] ?? ('Former user #' . $actor),
                    'deskName'=>$deskNames[$desk] ?? ('Former Desk #' . $desk));
                if ($detailCount % 25 === 0) $lastPage = array();
                $lastPage[] = $row;
                if ($detailCount >= $offset && $detailCount < $offset + 25) $details[] = $row;
                ++$detailCount;
            }
            return true;
        };
        if (!$summary) foreach ((new ActivityEntries())->getOperationsRows($filters['start'], $filters['end']) as $row)
        {
            $module = array(100=>'candidates',200=>'companies',300=>'contacts',400=>'joborders')[(int) $row['dataItemType']];
            $row['url'] = CATSUtility::getIndexName() . '?m=' . $module . '&a=show&' .
                array(100=>'candidateID',200=>'companyID',300=>'contactID',400=>'jobOrderID')[(int) $row['dataItemType']] . '=' . (int) $row['dataItemID'];
            $add('activity', $row);
        }
        $comparison = null;
        if ($filters['view'] === 'activity' && $available['activity'])
        {
            $comparison = self::operationsComparisonPeriod($filters) + array('current'=>0,'previous'=>0);
            foreach ($trend as $date=>$count)
                if ($date >= $comparison['currentStart'] && $date <= $comparison['currentEnd']) $comparison['current'] += $count;
            // Only the missing historical window is acquired; the current period reuses the authorised trend.
            foreach ((new ActivityEntries())->getOperationsRows($comparison['previousStart'], $comparison['previousEnd']) as $row)
            {
                $actorID = max(0, (int) $row['actor']);
                $deskID = max(0, (int) $row['desk']);
                if (($filters['recruiter'] === 'all' || (int) $filters['recruiter'] === $actorID) &&
                    ($filters['desk'] === 'all' || (int) $filters['desk'] === $deskID)) ++$comparison['previous'];
            }
        }
        if (!$summary) foreach ($reportJobs->getOperationsRows(true) as $row)
        {
            $row['url'] = CATSUtility::getIndexName() . '?m=joborders&a=show&jobOrderID=' . (int) $row['id'];
            $add('jobs', $row);
        }
        // Resolve Task Desk through its readable explicit Job or pipeline; never through assignee membership.
        $batch = array();
        $consume = function ($batch) use ($add, $can, $asOf) {
            if (!$batch) return;
            $ids = array_column($batch, 'candidateJobOrderID');
            $ids = array_filter(array_map('intval', $ids), fn($id) => $id > 0);
            $pipelines = $ids ? array_column($this->_db->getAllAssoc('SELECT candidate_joborder_id,joborder_id FROM candidate_joborder WHERE candidate_joborder_id IN (' . implode(',', $ids) . ')'), 'joborder_id','candidate_joborder_id') : array();
            $jobIDs = array();
            foreach ($batch as $task)
            {
                $id = $task['dataItemType'] == DATA_ITEM_JOBORDER ? $task['dataItemID'] : ($pipelines[(int) $task['candidateJobOrderID']] ?? null);
                if ($id > 0) $jobIDs[] = (int) $id;
            }
            $desks = $jobIDs && $can('joborders.show') ? array_column($this->_db->getAllAssoc('SELECT joborder_id,desk_id FROM joborder WHERE joborder_id IN (' . implode(',', array_unique($jobIDs)) . ')'), 'desk_id','joborder_id') : array();
            foreach ($batch as $task)
            {
                $jobID = $task['dataItemType'] == DATA_ITEM_JOBORDER ? $task['dataItemID'] : ($pipelines[(int) $task['candidateJobOrderID']] ?? null);
                $add('tasks', array('id'=>$task['taskID'],'title'=>$task['title'],'actor'=>$task['assignedTo'],
                    'desk'=>$desks[(int) $jobID] ?? null, 'sourceDate'=>$task['dueDate'],
                    'overdue'=>DateUtility::getCalendarDaysBetween($task['dueDate'], $asOf) > 0,
                    'url'=>CATSUtility::getIndexName() . '?m=tasks&a=show&taskID=' . (int) $task['taskID'], 'status'=>$task['status']));
            }
        };
        foreach ((new Tasks())->getOperationsRows($reportJobs, false) as $task)
        {
            $batch[] = $task;
            if (count($batch) === 200) { $consume($batch); $batch = array(); }
        }
        $consume($batch);
        $oversight = $_SESSION['CATS']->getAccessLevel('reports.show') >= ACCESS_LEVEL_SA;
        $warnings = array();
        if ($available['warnings'])
        {
            if ($oversight && !$summary)
            {
                $result = (new WarningReviews())->getOversight('', '', 0, null, $filters['start'], $filters['end']);
                $warnings = $result['rows'];
            }
            else
                foreach ((new Tasks())->getRecruitmentWarnings()['warnings'] as $warning)
                    $warnings[] = array('warning'=>$warning,'state'=>null,'status'=>'outstanding');
        }
        // Reuse the existing enumeration. W07 remains the viewer's account scope.
        $jobIDs = array();
        foreach ($warnings as $row) if ($row['warning']['jobOrderID']) $jobIDs[] = (int) $row['warning']['jobOrderID'];
        $jobDesks = array();
        foreach (array_chunk(array_unique($jobIDs), 200) as $ids)
            foreach ($this->_db->getAllAssoc('SELECT joborder_id,desk_id FROM joborder WHERE joborder_id IN (' . implode(',', $ids) . ')') as $job)
                $jobDesks[$job['joborder_id']] = $job['desk_id'];
        $warningSubjects = array();
        $warningGroups = array('recruiter'=>array(),'desk'=>array());
        $acceptedKeys = array();
        foreach ($warnings as $item)
        {
            $w = $item['warning'];
            if ($w['jobOrderID'] && !$reportJobs->passesReportShowHook($w['jobOrderID'])) continue;
            $key = isset($item['identity']) ? implode(':', array_values($item['identity'])) : $w['identity'];
            $subject = $w['entityType'] . ':' . $w['entityID'];
            $actor = max(0, (int) $w['responsibleUserID']);
            $desk = max(0, (int) ($jobDesks[(int) $w['jobOrderID']] ?? 0));
            $choices['recruiter'][$actor] = $userNames[$actor] ?? ('Former user #' . $actor);
            $choices['desk'][$desk] = $deskNames[$desk] ?? ('Former Desk #' . $desk);
            if (($filters['recruiter'] !== 'all' && (int) $filters['recruiter'] !== $actor) ||
                ($filters['desk'] !== 'all' && (int) $filters['desk'] !== $desk)) continue;
            foreach (array('recruiter'=>$actor,'desk'=>$desk) as $dimension=>$id)
                $warningGroups[$dimension][$id][$subject] = true;
            if (isset($dispositions[$item['status']])) $dispositions[$item['status']][$key] = true;
            $acceptedKeys[$key] = true;
            if ($w['jobOrderID']) $warningJobs[$w['jobOrderID']] = true;
            $type = (int) $w['entityType'];
            $route = array(DATA_ITEM_TASK=>array('tasks','taskID'), DATA_ITEM_JOBORDER=>array('joborders','jobOrderID'), DATA_ITEM_COMPANY=>array('companies','companyID'))[$type];
            if (!isset($warningSubjects[$subject]))
                $warningSubjects[$subject] = array('id'=>$w['entityID'],'title'=>$w['title'],'actor'=>$actor,'desk'=>$desk,
                    'sourceDate'=>$w['sourceDate'], 'conditions'=>array(), 'actors'=>array(),
                    'url'=>CATSUtility::getIndexName() . '?m=' . $route[0] . '&a=show&' . $route[1] . '=' . (int) $w['entityID']);
            $warningSubjects[$subject]['conditions'][$w['code'] . ': ' . str_replace('_',' ',$w['reason'])] = true;
            $warningSubjects[$subject]['actors'][$actor] = $userNames[$actor] ?? ('Former user #' . $actor);
        }
        foreach ($warningSubjects as $row)
        {
            $row['status'] = implode('; ', array_keys($row['conditions']));
            $row['actorName'] = implode(', ', $row['actors']);
            unset($row['conditions'], $row['actors']);
            $add('warnings', $row);
        }
        if ($summary)
            return array('available'=>$available, 'totals'=>$totals, 'choices'=>$choices, 'asOf'=>$asOf);
        // Distinct subjects per native responsibility may overlap across recruiters.
        foreach ($warningGroups as $dimension=>$byID)
            foreach ($byID as $id=>$sourceSubjects)
            {
                if (!isset($groups[$dimension][$id])) $groups[$dimension][$id] = $empty;
                $groups[$dimension][$id]['warnings'] = count($sourceSubjects);
            }
        if ($oversight && isset($result))
            foreach ($result['eventCounts'] as $key=>$count)
                if (isset($acceptedKeys[$key]))
                {
                    $reviewActions += $count;
                    if ($count > 1) ++$repeatedReviews;
                }
        // Current comparisons/selectors follow native Users::getSelectList() eligibility.
        // Historical Activity keeps its recorded contributors regardless of current user status.
        if ($filters['view'] !== 'activity')
        {
            $levels = array_column($users, 'access_level', 'user_id');
            foreach ($choices['recruiter'] as $id=>$name)
                if ($id > 0 && (!isset($levels[$id]) || $levels[$id] <= ACCESS_LEVEL_DISABLED))
                    unset($choices['recruiter'][$id]);
            foreach ($groups['recruiter'] as $id=>$row)
                if ($id > 0 && (!isset($levels[$id]) || $levels[$id] <= ACCESS_LEVEL_DISABLED))
                    unset($groups['recruiter'][$id]);
        }
        foreach (array('recruiter','desk') as $dimension)
        {
            $names = $dimension === 'recruiter' ? $userNames : $deskNames;
            foreach ($groups[$dimension] as $key=>&$row) $row['name'] = $names[$key] ?? ('Former #' . $key);
            unset($row);
            uasort($groups[$dimension], fn($a,$b) => array(-$a['overdue'],-$a['warnings'],-$a['jobs'],$a['name']) <=> array(-$b['overdue'],-$b['warnings'],-$b['jobs'],$b['name']));
            if ($filters[$dimension] !== 'all' && !array_key_exists((int) $filters[$dimension], $choices[$dimension]))
            {
                $id = (int) $filters[$dimension];
                if (isset($filters['dashboard']) && $dimension === 'recruiter' && $id === (int) $_SESSION['CATS']->getUserID())
                    $choices[$dimension][$id] = $userNames[$id];
                elseif (isset($filters['dashboard']) && $dimension === 'desk')
                {
                    $myDesk = (int) (array_column($users,'desk_id','user_id')[(int) $_SESSION['CATS']->getUserID()] ?? 0);
                    $choices[$dimension][$id] = $id === $myDesk ?
                        ($deskNames[$id] ?? ('Former Desk #' . $id)) : $this->dashboardDeskName($filters, $id);
                }
                else
                    throw new InvalidArgumentException('Reporting scope unavailable.');
            }
            asort($choices[$dimension]);
        }
        ksort($trend);
        $pager = new Pager($detailCount,25,(int) $filters['page']);
        // Exact native details remain readable even if an earlier page disappears.
        $filters['page'] = (string) $pager->getCurrentPage();
        return array('filters'=>$filters, 'available'=>$available, 'totals'=>$totals, 'groups'=>$groups,
            'choices'=>$choices, 'details'=>$details ?: $lastPage, 'pager'=>$pager,
            'trend'=>$trend, 'comparison'=>$comparison, 'oversight'=>$oversight, 'dispositions'=>array_map('count',$dispositions),
            'reviewActions'=>$oversight ? $reviewActions : null, 'repeatedReviews'=>$oversight ? $repeatedReviews : null, 'jobsAtRisk'=>count($warningJobs),
            'outcomes'=>$filters['view']==='overview' ? $this->getRecruitmentOutcomes($filters) : null);
    }

    private function getClientOperations($filters, $summary = false, ?JobOrders $reportJobs = null, ?int $now = null)
    {
        $coverage = $filters['view'] === 'coverage';
        $groups = self::CLIENT_REPORT_METRICS[$filters['view']];
        $metrics = array_merge(...array_values($groups));
        $can = fn($action) => $_SESSION['CATS']->getAccessLevel($action) >= ACCESS_LEVEL_READ;
        $viewer = (int) $_SESSION['CATS']->getUserID();
        $now = $now ?? time();
        $offset = (int) ($this->_timeZoneOffset * 3600);
        $asOf = date('Y-m-d', $now + $offset);
        $users = array_column($this->_db->getAllAssoc("SELECT user_id, desk_id,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ',first_name,last_name)), ''), NULLIF(user_name, '')) AS name
            FROM user"), null, 'user_id');
        $deskNames = array_column((new Desks())->getAll(true), 'name', 'deskID');
        $deskNames[0] = 'Unassigned Desk';
        $deskName = fn($desk) => $desk === null ? 'Unknown' : ($deskNames[$desk] ?? ('Former Desk #' . $desk));
        $userName = fn($id, $current = false) => $id > 0 ?
            ($users[$id]['name'] ?? ($current ? 'Unassigned' : 'Former user #' . (int) $id)) :
            ($current ? 'Unassigned' : 'Unknown');
        $actorDesk = fn($id) => isset($users[(int) $id]) ? max(0, (int) $users[(int) $id]['desk_id']) : null;
        $myDesk = $actorDesk($viewer) ?? 0;
        $selectedDesk = $filters['clientDesk'] === 'auto' ? $myDesk : (int) $filters['clientDesk'];
        $scope = $filters['clientScope'];

        $canCompany = $can('companies.show');
        $canContacts = $can('contacts.show');
        $canActivity = $canCompany && $can('activity.listByViewDataGrid');
        $canTasks = $can('tasks.list') && $can('tasks.show');
        $canJobs = $can('joborders.list') && $can('joborders.show');
        $canRequirements = $canCompany && $can('joborders.show');
        $totals = array_fill_keys(array_keys($metrics), null);
        $outcomeKeys = array(PIPELINE_STATUS_SUBMITTED=>'submissions', PIPELINE_STATUS_INTERVIEWING=>'interviews',
            PIPELINE_STATUS_OFFERED=>'offers', PIPELINE_STATUS_PLACED=>'placements');
        if ($coverage)
        {
            $available = array('companies'=>$canCompany, 'clientActivity'=>$canActivity,
                'withinPolicy'=>$canActivity && $canContacts, 'stale'=>$canActivity && $canContacts,
                'noContact'=>$canActivity && $canContacts, 'nextAction'=>$canCompany && $canContacts && $canTasks,
                'overdue'=>$canCompany && $canContacts && $canTasks);
        }
        else
        {
            $available = array('calls'=>$canActivity,'conversations'=>$canActivity,'meetings'=>$canActivity,
                'identified'=>$canRequirements,'qualified'=>$canRequirements,'instructions'=>$canRequirements,
                'cohort'=>$canRequirements,'activeJobs'=>$canJobs,'jobFollowUp'=>$canJobs && $canTasks);
            $statuses = array_column((new Pipelines())->getStatuses(), 'status', 'statusID');
            foreach ($outcomeKeys as $id=>$key)
                $available[$key] = isset($statuses[$id]) && $can('candidates.show') && $can('joborders.show');
        }
        foreach ($available as $key=>$readable)
            if ($readable) $totals[$key] = 0;

        $details = $lastPage = $desks = array();
        $linked = 0;
        $metric = $summary ? null : $filters['clientMetric'];
        $pageStart = ((int) $filters['page'] - 1) * 25;
        $add = function ($key, $actor, $desk, $row) use (&$totals, &$desks, &$details, &$lastPage, $scope,
            $selectedDesk, $viewer, $metric, $pageStart, $deskName) {
            if ($totals[$key] === null) return false;
            if ($desk !== null) $desks[$desk] = $deskName($desk);
            if (($scope === 'mine' && (int) $actor !== $viewer) ||
                ($scope === 'desk' && $desk !== $selectedDesk)) return false;
            $index = $totals[$key]++;
            if ($key === $metric)
            {
                if ($index % 25 === 0) $lastPage = array();
                $lastPage[] = $row;
                if ($index >= $pageStart && $index < $pageStart + 25) $details[] = $row;
            }
            return true;
        };

        $jobs = $reportJobs ?? new JobOrders();
        $indexURL = CATSUtility::getIndexName();
        $companyURL = fn($id) => $indexURL . '?m=companies&a=show&companyID=' . (int) $id;
        $jobURL = fn($id) => $indexURL . '?m=joborders&a=show&jobOrderID=' . (int) $id;
        $accounts = array();
        if ($coverage)
        {
            foreach ((new Companies())->getRelationshipCoverage($jobs, $asOf) as $company)
            {
                $accounts[$company['companyID']] = $company;
                $desk = max(0, (int) $company['desk']);
                $row = array('title'=>$company['name'], 'url'=>$companyURL($company['companyID']),
                    'date'=>$company['contactDate'] ?? ($company['noContact'] === null ? 'N/A' : 'None recorded'),
                    'facts'=>array('Current owner'=>$userName($company['owner'], true), 'Owner’s current Desk'=>$deskName($desk),
                        'Tier'=>$company['tierLabel'], 'Contact policy'=>$company['reviewDays'] . ' days'));
                foreach (array('withinPolicy'=>'Within contact policy','nextAction'=>'Qualifying next action',
                    'overdue'=>'Overdue follow-up','stale'=>'Stale','noContact'=>'No recorded meaningful contact') as $key=>$label)
                    $row['facts'][$label] = $company[$key] === null ? 'N/A' : ($company[$key] ? 'Yes' : 'No');
                $add('companies', $company['owner'], $desk, $row);
                foreach (array('withinPolicy','nextAction','overdue','stale','noContact') as $key)
                    if ($company[$key]) $add($key, $company['owner'], $desk, $row);
            }
        }
        if ($canActivity && (!$summary || !$coverage)) foreach ((new ActivityEntries())->getOperationsRows($filters['start'], $filters['end'], $jobs) as $activity)
        {
            $account = $accounts[$activity['companyID']] ?? null;
            if ($coverage && !$account) continue;
            $type = (int) $activity['type'];
            $actor = $activity['actor'];
            $desk = $coverage ? max(0, (int) $account['desk']) : $actorDesk($actor);
            $companySubject = (int) $activity['dataItemType'] === DATA_ITEM_COMPANY;
            $url = $companySubject ? $companyURL($activity['dataItemID']) :
                $indexURL . '?m=contacts&a=show&contactID=' . (int) $activity['dataItemID'] . '#activityType' . (int) $activity['id'];
            $row = array('title'=>$activity['title'], 'url'=>$url, 'date'=>$activity['sourceDate'], 'type'=>$type,
                'facts'=>array('Recorded by'=>$userName($actor)));
            if ($coverage)
            {
                $row['facts'] += array('Current Company owner'=>$userName($account['owner'], true),
                    'Owner’s current Desk'=>$deskName($desk));
                $add('clientActivity', $account['owner'], $desk, $row);
                continue;
            }
            $row['facts']['Recorder’s current Desk'] = $deskName($desk);
            if (in_array($type, array(ACTIVITY_CALL,ACTIVITY_CALL_TALKED,ACTIVITY_CALL_LVM,ACTIVITY_CALL_MISSED), true))
                $add('calls', $actor, $desk, $row);
            if ($type === ACTIVITY_CALL_TALKED) $add('conversations', $actor, $desk, $row);
            if ($type === ACTIVITY_MEETING) $add('meetings', $actor, $desk, $row);
        }

        if (!$coverage)
        {
            if ($canRequirements)
            {
                $from = date('Y-m-d H:i:s', strtotime($filters['start']) - $offset);
                $until = date('Y-m-d H:i:s', strtotime($filters['end'] . ' +1 day') - $offset);
                $periodDate = function ($stamp) use ($from, $until, $offset, $now) {
                    if (!DateUtility::isValidDatabaseDateTime($stamp) || $stamp < $from || $stamp >= $until ||
                        strtotime($stamp) > $now) return null;
                    return date('Y-m-d', strtotime($stamp) + $offset);
                };
                include_once(LEGACY_ROOT . '/lib/RecruitmentRequirements.php');
                foreach ((new RecruitmentRequirements())->getOperationsRows($from, $until, $filters['start'], $filters['end'], $jobs) as $req)
                {
                    $identified = $periodDate($req['identified_at']);
                    $qualified = $periodDate($req['qualified_at']);
                    $date = $req['instruction_date'];
                    $effective = RecruitmentRequirements::isEffectiveInstruction($req);
                    $neverInstructed = in_array($req['disposition'], array('open','closed'), true) &&
                        !$req['joborder_id'] && !$date && !$req['acquirer'] && !$req['instruction_request'] &&
                        empty($req['everInstructed']);
                    $originator = $req['originator'];
                    $qualifier = $req['qualificationOperator'] ?? null;
                    $acquirer = $req['acquirer'];
                    $id = (int) $req['requirement_id'];
                    $row = array('title'=>$req['brief'],
                        'url'=>$companyURL($req['company_id']) . ($id < 2147483647 ? '&beforeRequirement=' . ($id + 1) : '') .
                            '&requirementView=details&selectedRequirement=' . $id . '#requirement-' . $id,
                        'facts'=>array('Originator'=>$userName($originator),'Identification recorded by'=>$userName($req['identificationOperator'] ?? null)));
                    if ($req['qualified_at']) $row['facts']['Qualification recorded by'] = $userName($qualifier);
                    if ($effective && $date <= $asOf)
                    {
                        $row['facts'] += array('Instruction acquirer'=>$userName($acquirer),
                            'Effective instruction recorded by'=>$userName($req['instructionOperator'] ?? null),
                            'Current Job owner'=>$userName($req['jobOwner'], true),
                            'Current Job recruiter'=>$userName($req['jobRecruiter'], true),
                            'Current Job Desk'=>$deskName(max(0, (int) $req['jobDesk'])));
                        $row['jobURL'] = $jobURL($req['joborder_id']);
                        $row['jobTitle'] = $req['jobTitle'];
                        if ($date >= $filters['start'] && $date <= $filters['end'])
                            $add('instructions', $acquirer, $actorDesk($acquirer), $row + array('date'=>$date));
                    }
                    if ($identified)
                    {
                        $row['date'] = $identified;
                        $add('identified', $originator, $actorDesk($originator), $row);
                        if ($neverInstructed || ($effective && $date >= $identified))
                        {
                            $won = $effective && $date <= $asOf;
                            $cohortRow = $row;
                            $cohortRow['facts']['Linked instruction by cutoff'] = $won ? $date : 'None';
                            if ($add('cohort', $originator, $actorDesk($originator), $cohortRow) && $won) ++$linked;
                        }
                    }
                    if ($qualified)
                    {
                        $row['date'] = $qualified;
                        $add('qualified', $qualifier, $actorDesk($qualifier), $row);
                    }
                }
            }
            if ($canJobs)
            {
                $followUps = array();
                if ($canTasks && !$summary) foreach ((new Tasks())->getOperationsRows($jobs) as $task)
                    if (DateUtility::isValidDatabaseDateTime(($task['dueDate'] ?? '') . ' 00:00:00'))
                        $followUps[$task['dataItemID']] = true;
                foreach ($jobs->getOperationsRows(true) as $job)
                {
                    if (!$jobs->passesReportShowHook($job['id'])) continue;
                    $covered = isset($followUps[$job['id']]);
                    $desk = max(0, (int) $job['desk']);
                    $row = array('title'=>$job['title'],'url'=>$jobURL($job['id']), 'date'=>$asOf,
                        'facts'=>array('Current recruiter'=>$userName($job['actor'], true), 'Current owner'=>$userName($job['owner'], true),
                            'Current Job Desk'=>$deskName($desk),'Dated open Job follow-up'=>$canTasks ? ($covered ? 'Yes' : 'No') : 'N/A'));
                    $add('activeJobs', $job['actor'], $desk, $row);
                    if ($covered) $add('jobFollowUp', $job['actor'], $desk, $row);
                }
            }
            if (array_filter(array_intersect_key($available, array_flip($outcomeKeys))))
            {
                foreach ((new Pipelines())->getOutcomeRows($filters['start'], $filters['end'], array('reportJobs'=>$jobs)) as $row)
                {
                    $desk = max(0, (int) $row['desk']);
                    $add($outcomeKeys[(int) $row['milestone']], $row['recruiter'], $desk, array(
                        'title'=>$row['title'],'url'=>$indexURL . '?m=candidates&a=show&candidateID=' . (int) $row['candidateID'],
                        'jobURL'=>$jobURL($row['jobID']),'jobTitle'=>$row['jobTitle'],'date'=>$row['sourceDate'],
                        'facts'=>array('Milestone contributor'=>'Unknown', 'Current Job recruiter'=>$userName($row['recruiter'], true),
                            'Current Job owner'=>$userName($row['owner'], true), 'Current Job Desk'=>$deskName($desk))));
                }
            }
        }

        if (!$summary && $scope === 'desk' && $filters['clientDesk'] !== 'auto' && !isset($desks[$selectedDesk]))
        {
            if (!isset($filters['dashboard'])) throw new InvalidArgumentException('Client report Desk unavailable.');
            $desks[$selectedDesk] = $selectedDesk === $myDesk ?
                $deskName($myDesk) : $this->dashboardDeskName($filters, $selectedDesk);
        }
        asort($desks);
        $rate = ($totals['cohort'] ?? 0) > 0 ? 100 * $linked / $totals['cohort'] : null;
        if ($summary)
            return array('totals'=>$totals, 'deskChoices'=>$desks, 'asOf'=>$asOf, 'linked'=>$linked, 'rate'=>$rate);
        $pager = new Pager($totals[$metric] ?? 0, 25, (int) $filters['page']);
        $filters['page'] = (string) $pager->getCurrentPage();
        return array('filters'=>$filters, 'client'=>array('groups'=>$groups, 'metrics'=>$metrics, 'totals'=>$totals,
            'deskChoices'=>$desks, 'myDesk'=>$deskName($myDesk), 'selectedDesk'=>$deskName($selectedDesk), 'asOf'=>$asOf,
            'linked'=>$linked, 'rate'=>$rate,
            'details'=>$details ?: $lastPage, 'pager'=>$pager, 'canContacts'=>$canContacts));
    }

    /** R03: matched submission population, fixed 90-day window, one request cutoff. */
    private function getCandidateConversion($filters)
    {
        $available = $_SESSION['CATS']->getAccessLevel('candidates.show') >= ACCESS_LEVEL_READ &&
            $_SESSION['CATS']->getAccessLevel('joborders.show') >= ACCESS_LEVEL_READ;
        $cutoff = date('Y-m-d H:i:s');
        $empty = array('submissions'=>0,'eligible'=>0,'progressing'=>0,'interviews'=>0,'offers'=>0,'placements'=>0,
            'converted_interviews'=>0,'converted_offers'=>0,'converted_placements'=>0,
            'late_interviews'=>0,'late_offers'=>0,'late_placements'=>0,'undated'=>0);
        $totals = $empty;
        $groups = array('recruiter'=>array(),'desk'=>array());
        $choices = array('recruiter'=>array(),'desk'=>array());
        $deskNames = array_column((new Desks())->getAll(true),'name','deskID');
        $deskNames[0] = 'Unassigned';
        $months = array();
        for ($month=(new DateTimeImmutable($filters['start']))->modify('first day of this month');
            $month->format('Y-m-d') <= $filters['end']; $month=$month->modify('+1 month'))
            $months[$month->format('Y-m')] = $empty + array('name'=>$month->format('Y-m'));
        $details = array(); $lastPage = array(); $detailCount = 0;
        $pageStart = ((int) $filters['page'] - 1) * 25;
        if ($available) foreach ((new Pipelines())->getConversionRows($filters['start'],$filters['end'],$cutoff) as $row)
        {
            $desk = (int) $row['desk'];
            $recruiter = (int) $row['recruiter'];
            $choices['desk'][$desk] = $deskNames[$desk] ?? ('Former Desk #' . $desk);
            $choices['recruiter'][$recruiter] = $recruiter === 0 ? 'Unassigned' :
                (trim($row['recruiterFullName']) ?: 'Recruiter #' . $recruiter);
            if (($filters['desk'] !== 'all' && (int) $filters['desk'] !== $desk) ||
                ($filters['recruiter'] !== 'all' && (int) $filters['recruiter'] !== $recruiter)) continue;
            $counts = $empty;
            $row['deskName'] = $choices['desk'][$desk];
            $row['eligible'] = (bool) $row['eligible'];
            $counts['undated'] = (int) $row['undated'];
            if (!$counts['undated'])
            {
                $counts['submissions'] = 1;
                $counts['eligible'] = (int) $row['eligible'];
                $counts['progressing'] = (int) !$row['eligible'];
                $deadline = $row['deadline'];
                foreach (array('interviews','offers','placements') as $key)
                {
                    $counts[$key] = (int) ($row[$key] !== null && $row[$key] <= $deadline);
                    $counts['converted_'.$key] = $row['eligible'] ? $counts[$key] : 0;
                    $counts['late_'.$key] = (int) ($row[$key] !== null && $row[$key] > $deadline);
                    $row['late_'.$key] = $counts['late_'.$key];
                }
                $month = substr($row['sourceDate'],0,7);
                if (!isset($months[$month])) $months[$month] = $empty + array('name'=>$month);
                foreach ($counts as $key=>$value) $months[$month][$key] += $value;
            }
            foreach ($counts as $key=>$value) $totals[$key] += $value;
            foreach (array('recruiter'=>$recruiter,'desk'=>$desk) as $dimension=>$id)
            {
                if (!isset($groups[$dimension][$id])) $groups[$dimension][$id] = $empty + array('name'=>$choices[$dimension][$id]);
                foreach ($counts as $key=>$value) $groups[$dimension][$id][$key] += $value;
            }
            $selection = $filters['progress'];
            $matches = !$counts['undated'] && match ($selection) {
                'all' => true, 'eligible' => $row['eligible'], 'progressing' => !$row['eligible'],
                'interviews','offers','placements' => $counts['converted_'.$selection] > 0,
                'late' => $counts['late_interviews'] + $counts['late_offers'] + $counts['late_placements'] > 0
            };
            if (!$matches) continue;
            if ($detailCount % 25 === 0) $lastPage = array();
            $lastPage[] = $row;
            if ($detailCount >= $pageStart && count($details) < 25) $details[] = $row;
            ++$detailCount;
        }
        foreach (array('recruiter','desk') as $dimension)
        {
            asort($choices[$dimension]);
            uasort($groups[$dimension],fn($a,$b)=>strcmp($a['name'],$b['name']));
            if ($filters[$dimension] !== 'all' && !isset($choices[$dimension][(int) $filters[$dimension]]))
                throw new InvalidArgumentException('Conversion scope unavailable.');
        }
        $pager = new Pager($detailCount,25,(int) $filters['page']);
        if ($detailCount && !$details) $details = $lastPage;
        ksort($months);
        return array('available'=>$available,'cutoff'=>$cutoff,'totals'=>$totals,'groups'=>$groups,
            'choices'=>$choices,'months'=>array_values($months),'details'=>$details,'pager'=>$pager,
            'timeZoneOffset'=>(float) $_SESSION['CATS']->getTimeZoneOffset());
    }

    /** R02: period-distinct recorded attainments, never inferred recruiter credit or conversion. */
    private function getRecruitmentOutcomes($filters)
    {
        $definitions = array(
            'submissions'=>array('id'=>PIPELINE_STATUS_SUBMITTED,'label'=>'Submissions recorded'),
            'interviews'=>array('id'=>PIPELINE_STATUS_INTERVIEWING,'label'=>'Interview stage recorded'),
            'offers'=>array('id'=>PIPELINE_STATUS_OFFERED,'label'=>'Offers recorded'),
            'placements'=>array('id'=>PIPELINE_STATUS_PLACED,'label'=>'Placements recorded'));
        $canRead = $_SESSION['CATS']->getAccessLevel('candidates.show') >= ACCESS_LEVEL_READ &&
            $_SESSION['CATS']->getAccessLevel('joborders.show') >= ACCESS_LEVEL_READ;
        // Named recruiter filters refer to current operational responsibility, not a known outcome actor.
        $actorUnavailable = !in_array($filters['recruiter'], array('all','0'), true);
        $enabled = array_column((new Pipelines())->getStatuses(), 'status', 'statusID');
        $totals = array_fill_keys(array_keys($definitions), 0);
        $available = array();
        foreach ($definitions as $key=>&$definition)
        {
            $definition['configuredLabel'] = $enabled[$definition['id']] ?? null;
            $available[$key] = $canRead && !$actorUnavailable && $definition['configuredLabel'] !== null;
        }
        unset($definition);
        $comparison = self::operationsComparisonPeriod($filters);
        $current = $previous = $totals;
        $desks = array();
        $deskNames = array_column((new Desks())->getAll(true), 'name', 'deskID');
        $deskNames[0] = 'Unassigned / no Job Desk';
        $choices = array('recruiter'=>array(0=>'Unknown event actor'), 'desk'=>array());
        $trend = array();
        for ($date=new DateTimeImmutable($filters['start']); $date->format('Y-m-d') <= $filters['end']; $date=$date->modify('+1 day'))
            $trend[$date->format('Y-m-d')] = $totals;
        $metricKeys = array_combine(array_column($definitions, 'id'), array_keys($definitions));
        if ($canRead && !$actorUnavailable)
        {
            foreach ((new Pipelines())->getOutcomeRows($filters['start'], $filters['end'], array('summary'=>true)) as $row)
            {
                $key = $metricKeys[(int) $row['milestone']];
                if (!$available[$key]) continue;
                $desk = max(0, (int) $row['desk']);
                $choices['desk'][$desk] = $deskNames[$desk] ?? ('Former Desk #' . $desk);
                if ($filters['desk'] !== 'all' && (int) $filters['desk'] !== $desk) continue;
                $count = (int) $row['pairs'];
                $totals[$key] += $count;
                if ($row['sourceDate'] <= $comparison['currentEnd']) $current[$key] += $count;
                if (!isset($desks[$desk])) $desks[$desk] = array_fill_keys(array_keys($definitions),0);
                $desks[$desk][$key] += $count;
                $trend[$row['sourceDate']][$key] += $count;
            }
            foreach ((new Pipelines())->getOutcomeRows($comparison['previousStart'], $comparison['previousEnd'], array('summary'=>true)) as $row)
            {
                $key = $metricKeys[(int) $row['milestone']];
                if (!$available[$key]) continue;
                $desk = max(0, (int) $row['desk']);
                $choices['desk'][$desk] = $deskNames[$desk] ?? ('Former Desk #' . $desk);
                if ($filters['desk'] === 'all' || (int) $filters['desk'] === $desk) $previous[$key] += (int) $row['pairs'];
            }
        }
        if ($filters['view'] === 'outcomes')
        {
            if ($actorUnavailable) throw new InvalidArgumentException('Outcome event actor is unavailable.');
            if ($filters['desk'] !== 'all' && !isset($choices['desk'][(int) $filters['desk']]))
                throw new InvalidArgumentException('Outcome Desk scope unavailable.');
        }
        asort($choices['desk']);
        foreach ($desks as $id=>&$row) $row['name'] = $deskNames[$id] ?? ('Former Desk #' . $id);
        unset($row);
        uasort($desks, fn($a,$b) => strcmp($a['name'],$b['name']));
        $changes = array();
        foreach ($totals as $key=>$count)
            $changes[$key] = array('current'=>$current[$key], 'previous'=>$previous[$key],
                'absolute'=>$current[$key]-$previous[$key],
                'percent'=>$previous[$key]>0 ? 100*($current[$key]-$previous[$key])/$previous[$key] : null);
        $pager = new Pager($totals[$filters['milestone']],25,(int) $filters['page']);
        $details = array();
        if ($filters['view'] === 'outcomes' && $available[$filters['milestone']])
        {
            $options = array('milestone'=>$definitions[$filters['milestone']]['id'], 'sort'=>$filters['outcomeSort'],
                'direction'=>$filters['outcomeDirection'], 'page'=>(int) $pager->getCurrentPage());
            if ($filters['desk'] !== 'all') $options['desk'] = (int) $filters['desk'];
            foreach ((new Pipelines())->getOutcomeRows($filters['start'], $filters['end'], $options) as $row)
            {
                $row['deskName'] = $deskNames[max(0,(int) $row['desk'])] ?? ('Former Desk #' . (int) $row['desk']);
                $details[] = $row;
            }
        }
        $weeks = array();
        foreach ($trend as $date=>$counts)
        {
            $week = (new DateTimeImmutable($date))->modify('monday this week');
            $name = $week->format('Y-m-d');
            if ($name < $filters['start'] || $week->modify('+6 days')->format('Y-m-d') > $filters['end']) $name .= ' (partial)';
            if (!isset($weeks[$name])) $weeks[$name] = array_fill_keys(array_keys($definitions),0) + array('name'=>$name);
            foreach ($counts as $key=>$count) $weeks[$name][$key] += $count;
        }
        return array('definitions'=>$definitions, 'available'=>$available, 'totals'=>$totals,
            'comparison'=>$comparison, 'changes'=>$changes, 'desks'=>$desks, 'choices'=>$choices,
            'trend'=>$trend, 'weeks'=>array_values($weeks), 'details'=>$details, 'pager'=>$pager, 'actorUnavailable'=>$actorUnavailable,
            'timeZoneOffset'=>(float) $_SESSION['CATS']->getTimeZoneOffset());
    }

    /**
     * Returns the total number of candidates created in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getCandidateCount($period)
    {
        $criterion = $this->makePeriodCriterion('date_created', $period);

        $sql = sprintf(
            "SELECT
                COUNT(*) AS candidate_count
            FROM
                candidate
            WHERE
                1=1
            %s",
            $criterion
        );
        $rs = $this->_db->getAssoc($sql);

        return $rs['candidate_count'];
    }

    /**
     * Returns the total number of submissions created in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getSubmissionCount($period)
    {
        $criterion = $this->makePeriodCriterion('date', $period);

        $sql = sprintf(
            "SELECT
                COUNT(*) AS submissionCount
            FROM
                candidate_joborder_status_history
            LEFT JOIN joborder
                ON joborder.joborder_id = candidate_joborder_status_history.joborder_id
            WHERE
                status_to = 400
            AND
                joborder.status IN %s
            %s",
            JobOrderStatuses::getStatisticsStatusSQL(),
            $criterion
        );
        $rs = $this->_db->getAssoc($sql);

        return $rs['submissionCount'];
    }

	/**
     * Returns the total number of placements in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getPlacementCount($period)
    {
        $criterion = $this->makePeriodCriterion('date', $period);

        $sql = sprintf(
            "SELECT
                COUNT(*) AS placementCount
            FROM
                candidate_joborder_status_history
            WHERE
                status_to = 800
            %s",
            $criterion
        );
        $rs = $this->_db->getAssoc($sql);

        return $rs['placementCount'];
    }

    /**
     * Returns the total number of companies created in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getCompanyCount($period)
    {
        $criterion = $this->makePeriodCriterion('date_created', $period);

        $sql = sprintf(
            "SELECT
                COUNT(*) AS company_count
            FROM
                company
            WHERE
                1=1
            %s",
            $criterion
        );
        $rs = $this->_db->getAssoc($sql);

        return $rs['company_count'];
    }

    /**
     * Returns the total number of contacts created in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getContactCount($period)
    {
        $criterion = $this->makePeriodCriterion('date_created', $period);

        $sql = sprintf(
            "SELECT
                COUNT(*) AS contact_count
            FROM
                contact
            WHERE
                1=1
            %s",
            $criterion
        );
        $rs = $this->_db->getAssoc($sql);

        return $rs['contact_count'];
    }

    /**
     * Returns the total number of job orders created in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getJobOrderCount($period)
    {
        $criterion = $this->makePeriodCriterion('date_created', $period);

        $sql = sprintf(
            "SELECT
                COUNT(*) AS joborder_count
            FROM
                joborder
            WHERE
                1=1
            %s",
            $criterion
        );
        $rs = $this->_db->getAssoc($sql);

        return $rs['joborder_count'];
    }

    /**
     * Returns all job orders with submissions created in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getSubmissionJobOrders($period)
    {
        $criterion = $this->makePeriodCriterion(
            'candidate_joborder_status_history.date', $period
        );
        $adminHiddenCriterion = $_SESSION['CATS']->getAccessLevel('candidates.hidden') < ACCESS_LEVEL_SA
            ? 'AND (candidate.is_admin_hidden <> 1 OR candidate.is_admin_hidden IS NULL)'
            : '';

        $sql = sprintf(
            "SELECT
                joborder.joborder_id AS jobOrderID,
                joborder.title AS title,
                joborder.company_id AS companyID,
                SUM(
                    IF(candidate_joborder_status_history.status_to = 400, 1, 0)
                ) AS submittedCount,
                CONCAT(
                    owner_user.first_name, ' ', owner_user.last_name
                ) AS ownerFullName,
                company.name AS companyName
            FROM
                joborder
            LEFT OUTER JOIN candidate_joborder_status_history
                ON candidate_joborder_status_history.joborder_id = joborder.joborder_id
                %s
            LEFT JOIN candidate
                ON candidate.candidate_id = candidate_joborder_status_history.candidate_id
            LEFT JOIN company
                ON company.company_id = joborder.company_id
            LEFT JOIN user AS owner_user
                ON owner_user.user_id = joborder.owner
            WHERE
                joborder.status IN %s
            %s
            GROUP BY
                jobOrderID
            HAVING
                submittedCount > 0",
            $criterion,
            JobOrderStatuses::getStatisticsStatusSQL(),
            $adminHiddenCriterion
        );

        return $this->_db->getAllAssoc($sql);
    }

    /**
     * Returns all submissions for the specified job order created in the
     * given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getSubmissionsByJobOrder($period, $jobOrderID)
    {
        $criterion = $this->makePeriodCriterion(
            'candidate_joborder_status_history.date', $period
        );
        $adminHiddenCriterion = $_SESSION['CATS']->getAccessLevel('candidates.hidden') < ACCESS_LEVEL_SA
            ? 'AND (candidate.is_admin_hidden <> 1 OR candidate.is_admin_hidden IS NULL)'
            : '';

        $sql = sprintf(
            "SELECT
                candidate.candidate_id AS candidateID,
                candidate.first_name AS firstName,
                candidate.last_name AS lastName,
                joborder.joborder_id AS jobOrderID,
                joborder.title AS title,
                joborder.company_id AS companyID,
                CONCAT(
                    owner_user.first_name, ' ', owner_user.last_name
                ) AS ownerFullName,
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '" . DateUtility::getMysqlDateTimeFormat() . "'
                ) AS dateSubmitted
            FROM
                candidate_joborder_status_history
            LEFT JOIN candidate
                ON candidate.candidate_id = candidate_joborder_status_history.candidate_id
            LEFT JOIN joborder
                ON joborder.joborder_id = candidate_joborder_status_history.joborder_id
            LEFT JOIN company
                ON company.company_id = joborder.company_id
            LEFT JOIN user AS owner_user
                ON owner_user.user_id = candidate.owner
            WHERE
                candidate_joborder_status_history.joborder_id = %s
            AND
                candidate_joborder_status_history.status_to = 400
            %s
            %s
            ORDER BY
                candidate.last_name ASC,
                candidate.first_name ASC",
            $jobOrderID,
            $criterion,
            $adminHiddenCriterion
        );

        return $this->_db->getAllAssoc($sql);
    }
    
    /**
     * Returns all job orders with placements created in the given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getPlacementsJobOrders($period)
    {
        $criterion = $this->makePeriodCriterion(
            'candidate_joborder_status_history.date', $period
        );
        $adminHiddenCriterion = $_SESSION['CATS']->getAccessLevel('candidates.hidden') < ACCESS_LEVEL_SA
            ? 'AND (candidate.is_admin_hidden <> 1 OR candidate.is_admin_hidden IS NULL)'
            : '';

        $sql = sprintf(
            "SELECT
                joborder.joborder_id AS jobOrderID,
                joborder.title AS title,
                joborder.company_id AS companyID,
                SUM(
                    IF(candidate_joborder_status_history.status_to = 800, 1, 0)
                ) AS submittedCount,
                CONCAT(
                    owner_user.first_name, ' ', owner_user.last_name
                ) AS ownerFullName,
                company.name AS companyName
            FROM
                joborder
            LEFT OUTER JOIN candidate_joborder_status_history
                ON candidate_joborder_status_history.joborder_id = joborder.joborder_id
                %s
            LEFT JOIN candidate
                ON candidate.candidate_id = candidate_joborder_status_history.candidate_id
            LEFT JOIN company
                ON company.company_id = joborder.company_id
            LEFT JOIN user AS owner_user
                ON owner_user.user_id = joborder.owner
            WHERE
                joborder.status IN %s
            %s
            GROUP BY
                jobOrderID
            HAVING
                submittedCount > 0",
            $criterion,
            JobOrderStatuses::getStatisticsStatusSQL(),
            $adminHiddenCriterion
        );

        return $this->_db->getAllAssoc($sql);
    }
    
    /**
     * Returns all placements for the specified job order created in the
     * given period.
     *
     * @param flag statistics period flag
     * @return integer candidate count
     */
    public function getPlacementsByJobOrder($period, $jobOrderID)
    {
        $criterion = $this->makePeriodCriterion(
            'candidate_joborder_status_history.date', $period
        );
        $adminHiddenCriterion = $_SESSION['CATS']->getAccessLevel('candidates.hidden') < ACCESS_LEVEL_SA
            ? 'AND (candidate.is_admin_hidden <> 1 OR candidate.is_admin_hidden IS NULL)'
            : '';

        $sql = sprintf(
            "SELECT
                candidate.candidate_id AS candidateID,
                candidate.first_name AS firstName,
                candidate.last_name AS lastName,
                joborder.joborder_id AS jobOrderID,
                joborder.title AS title,
                joborder.company_id AS companyID,
                CONCAT(
                    owner_user.first_name, ' ', owner_user.last_name
                ) AS ownerFullName,
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '" . DateUtility::getMysqlDateTimeFormat() . "'
                ) AS dateSubmitted
            FROM
                candidate_joborder_status_history
            LEFT JOIN candidate
                ON candidate.candidate_id = candidate_joborder_status_history.candidate_id
            LEFT JOIN joborder
                ON joborder.joborder_id = candidate_joborder_status_history.joborder_id
            LEFT JOIN company
                ON company.company_id = joborder.company_id
            LEFT JOIN user AS owner_user
                ON owner_user.user_id = candidate.owner
            WHERE
                candidate_joborder_status_history.joborder_id = %s
            AND
                candidate_joborder_status_history.status_to = 800
            %s
            %s
            ORDER BY
                candidate.last_name ASC,
                candidate.first_name ASC",
            $jobOrderID,
            $criterion,
            $adminHiddenCriterion
        );

        return $this->_db->getAllAssoc($sql);
    }
    
    // FIXME: Document me.
    public function getActivitiesByPeriod($period)
    {
        $criterion = $this->makePeriodCriterion(
            'activity.date_occurred', $period
        );

        $sql = sprintf(
            "SELECT
                activity.activity_id AS activityID,
                DATE_FORMAT(
                    activity.date_occurred, '%%m'
                ) AS month,
                DATE_FORMAT(
                    activity.date_occurred, '%%d'
                ) AS day,
                DATE_FORMAT(
                    activity.date_occurred, '%%y'
                ) AS year
            FROM
                activity
            WHERE
                1=1
            %s",
            $criterion
        );

        return $this->_db->getAllAssoc($sql);
    }

    // FIXME: Document me.
    public function getCandidatesByPeriod($period)
    {
        $criterion = $this->makePeriodCriterion(
            'candidate.date_created', $period
        );

        $sql = sprintf(
            "SELECT
                candidate.candidate_id AS candidateID,
                DATE_FORMAT(
                    candidate.date_created, '%%m'
                ) AS month,
                DATE_FORMAT(
                    candidate.date_created, '%%d'
                ) AS day,
                DATE_FORMAT(
                    candidate.date_created, '%%y'
                ) AS year
            FROM
                candidate
            WHERE
                1=1
            %s",
            $criterion
        );

        return $this->_db->getAllAssoc($sql);
    }

    // FIXME: Document me.
    public function getJobOrdersByPeriod($period)
    {
        $criterion = $this->makePeriodCriterion(
            'joborder.date_created', $period
        );

        $sql = sprintf(
            "SELECT
                joborder.joborder_id AS jobOrderID,
                DATE_FORMAT(
                    joborder.date_created, '%%m'
                ) AS month,
                DATE_FORMAT(
                    joborder.date_created, '%%d'
                ) AS day,
                DATE_FORMAT(
                    joborder.date_created, '%%y'
                ) AS year
            FROM
                joborder
            WHERE
                1=1
            %s",
            $criterion
        );

        return $this->_db->getAllAssoc($sql);
    }

    // FIXME: Document me.
    public function getSubmissionsByPeriod($period)
    {
        $criterion = $this->makePeriodCriterion(
            'candidate_joborder_status_history.date', $period
        );

        $sql = sprintf(
            "SELECT
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '%%m'
                ) AS month,
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '%%d'
                ) AS day,
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '%%y'
                ) AS year
            FROM
                candidate_joborder_status_history
            WHERE
                candidate_joborder_status_history.status_to = 400
            %s",
            $criterion
        );

        return $this->_db->getAllAssoc($sql);
    }

	// FIXME: Document me.
    public function getPlacementsByPeriod($period)
    {
        $criterion = $this->makePeriodCriterion(
            'candidate_joborder_status_history.date', $period
        );

        $sql = sprintf(
            "SELECT
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '%%m'
                ) AS month,
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '%%d'
                ) AS day,
                DATE_FORMAT(
                    candidate_joborder_status_history.date, '%%y'
                ) AS year
            FROM
                candidate_joborder_status_history
            WHERE
                candidate_joborder_status_history.status_to = 800
            %s",
            $criterion
        );

        return $this->_db->getAllAssoc($sql);
    }

    // FIXME: Document me.
    public function getJobOrderReport($jobOrderID)
    {
        $sql = sprintf(
            "SELECT
                joborder.joborder_id AS jobOrderID,
                joborder.company_id AS companyID,
                company.name AS companyName,
                joborder.client_job_id AS clientJobID,
                joborder.title AS title,
                joborder.city AS city,
                joborder.state AS state,
                CONCAT(
                    recruiter_user.first_name, ' ', recruiter_user.last_name
                ) AS recruiterFullName,
                CONCAT(
                    owner_user.first_name, ' ', owner_user.last_name
                ) AS ownerFullName,
                DATE_FORMAT(
                    joborder.date_created, '" . DateUtility::getMysqlDateTimeFormat() . "'
                ) AS dateCreated,
                COUNT(
                    candidate_joborder.joborder_id
                ) AS pipeline,
                (
                    SELECT
                        COUNT(*)
                    FROM
                        candidate_joborder_status_history
                    WHERE
                        joborder_id = %s
                    AND
                        status_to = %s
                ) AS submitted,
                (
                    SELECT
                        COUNT(*)
                    FROM
                        candidate_joborder_status_history
                    WHERE
                        joborder_id = %s
                    AND
                        status_to = %s
                ) AS pipelinePlaced,
                (
                    SELECT
                        COUNT(*)
                    FROM
                        candidate_joborder_status_history
                    WHERE
                        joborder_id = %s
                    AND
                        status_to = %s
                ) AS pipelineInterving
            FROM
                joborder
            LEFT JOIN company
                ON joborder.company_id = company.company_id
            LEFT JOIN user AS recruiter_user
                ON joborder.recruiter = recruiter_user.user_id
            LEFT JOIN user AS owner_user
                ON joborder.owner = owner_user.user_id
            LEFT JOIN user AS entered_by_user
                ON joborder.entered_by = entered_by_user.user_id
            LEFT JOIN candidate_joborder
                ON joborder.joborder_id = candidate_joborder.joborder_id
            WHERE
                joborder.joborder_id = %s
            GROUP BY
                joborder.joborder_id",
            $this->_db->makeQueryInteger($jobOrderID),
            PIPELINE_STATUS_SUBMITTED,
            $this->_db->makeQueryInteger($jobOrderID),
            PIPELINE_STATUS_PLACED,
            $this->_db->makeQueryInteger($jobOrderID),
            PIPELINE_STATUS_INTERVIEWING,
            $this->_db->makeQueryInteger($jobOrderID)
        );

        return $this->_db->getAssoc($sql);
    }
    
    public function getEEOReport($modePeriod, $modeStatus)
    {
        switch ($modePeriod)
        {
            case 'month':
                $periodChriterion = 'AND TO_DAYS(candidate.date_modified) >= TO_DAYS(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))';
                break;
                
            case 'week':
                $periodChriterion = 'AND TO_DAYS(candidate.date_modified) >= TO_DAYS(DATE_SUB(CURDATE(), INTERVAL 7 DAY))';
                break;
            
            default:
                $periodChriterion = '';
                break;
        }
        
        switch ($modeStatus)
        {
            case 'placed':
                $statusChriterion = 'AND IF(candidate_joborder_status.candidate_joborder_id, 1, 0) = 1';
                $join = 'LEFT JOIN candidate_joborder AS candidate_joborder_status
                            ON candidate_joborder_status.candidate_id = candidate.candidate_id
                            AND candidate_joborder_status.status >= '.PIPELINE_STATUS_PLACED.'
                        ';
                break;
                
            case 'rejected':
                $statusChriterion = 'AND IF(candidate_joborder_status.candidate_joborder_id, 1, 0) = 1';
                $join = 'LEFT JOIN candidate_joborder AS candidate_joborder_status
                            ON candidate_joborder_status.candidate_id = candidate.candidate_id
                            AND candidate_joborder_status.status = '.PIPELINE_STATUS_NOTINCONSIDERATION.'
                        ';
                break;
            
            default:
                $statusChriterion = '';
                $join = '';
                break;
        }
        
        $chriterion = $periodChriterion . $statusChriterion;
        
        $sql = sprintf(
            "SELECT
                COUNT(candidate.candidate_id) AS totalCandidates
             FROM   
                candidate
                %s
             WHERE
                1=1
                %s
            ",
            $join,
            $chriterion
        );
        
        $statistics['rsTotalCandidates'] = $this->_db->getAssoc($sql);
        
        $sql = sprintf(
            "SELECT
                (
                    SELECT
                        COUNT(candidate.candidate_id)
                    FROM 
                        candidate
                        %s
                    WHERE
                        candidate.eeo_ethnic_type_id = eeo_ethnic_type.eeo_ethnic_type_id
                        %s
                ) AS numberOfCandidates,
                eeo_ethnic_type.eeo_ethnic_type_id as EEOEthnicTypeID,
                eeo_ethnic_type.type as EEOEthnicType
             FROM   
                eeo_ethnic_type
            ",
            $join,
            $chriterion
        );
             
        $statistics['rsEthnicStatistics'] = $this->_db->getAllAssoc($sql);

        $sql = sprintf(
            "SELECT
                (
                    SELECT
                        COUNT(candidate.candidate_id)
                    FROM 
                        candidate
                        %s
                    WHERE
                        candidate.eeo_veteran_type_id = eeo_veteran_type.eeo_veteran_type_id
                        %s
                ) AS numberOfCandidates,
                eeo_veteran_type.eeo_veteran_type_id as EEOVeteranTypeID,
                eeo_veteran_type.type as EEOVeteranType
             FROM   
                eeo_veteran_type
            ",
            $join,
            $chriterion
        );
             
        $statistics['rsVeteranStatistics'] = $this->_db->getAllAssoc($sql);

        $sql = sprintf(
            "SELECT
                (
                    SELECT
                        COUNT(candidate.candidate_id)
                    FROM 
                        candidate
                        %s
                    WHERE
                        candidate.eeo_disability_status = 'Yes'
                        %s
                ) AS numberOfCandidatesDisabled,
                (
                    SELECT
                        COUNT(candidate.candidate_id)
                    FROM 
                        candidate
                        %s
                    WHERE
                        candidate.eeo_disability_status = 'No'
                        %s
                ) AS numberOfCandidatesNonDisabled
             FROM   
                candidate
            ",
            $join,
            $chriterion,
            $join,
            $chriterion
        );
             
        $statistics['rsDisabledStatistics'] = $this->_db->getAssoc($sql);
        
        $sql = sprintf(
            "SELECT
                (
                    SELECT
                        COUNT(candidate.candidate_id)
                    FROM 
                        candidate
                        %s
                    WHERE
                        candidate.eeo_gender = 'm'
                        %s
                ) AS numberOfCandidatesMale,
                (
                    SELECT
                        COUNT(candidate.candidate_id)
                    FROM 
                        candidate
                        %s
                    WHERE
                        candidate.eeo_gender = 'f'
                        %s
                ) AS numberOfCandidatesFemale
             FROM   
                candidate
            ",
            $join,
            $chriterion,
            $join,
            $chriterion
        );
             
        $statistics['rsGenderStatistics'] = $this->_db->getAssoc($sql);
        
        return $statistics;
    }
    

    /**
     * Returns an array containing the number of candidates currently in each
     * "status" in the pipeline.
     *
     * @return array statistics data
     */
    public function getPipelineData($jobOrderID = -1)
    {
        $sql = sprintf(
            "SELECT
                COUNT(*) AS totalPipeline,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS noStatus,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) +
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS noContact,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS contacted,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS qualifying,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS submitted,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS interviewing,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS offered,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS candidateDeclined,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS passedOn,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS placed,
                SUM(IF(candidate_joborder.status = %s, 1, 0)) AS replied
            FROM
                candidate_joborder
            LEFT JOIN joborder
                ON joborder.joborder_id = candidate_joborder.joborder_id
            WHERE
                joborder.status != 'Closed'
            %s",
            PIPELINE_STATUS_NOSTATUS,
            PIPELINE_STATUS_NOCONTACT,
            PIPELINE_STATUS_NOTINCONSIDERATION,
            PIPELINE_STATUS_CONTACTED,
            PIPELINE_STATUS_QUALIFYING,
            PIPELINE_STATUS_SUBMITTED,
            PIPELINE_STATUS_INTERVIEWING,
            PIPELINE_STATUS_OFFERED,
            PIPELINE_STATUS_CANDIDATEDECLINED,
            PIPELINE_STATUS_CLIENTDECLINED,
            PIPELINE_STATUS_PLACED,
            PIPELINE_STATUS_CANDIDATE_REPLIED,
            ($jobOrderID != -1 ? "AND candidate_joborder.joborder_id = ".$jobOrderID : "")
        );
        $rs = $this->_db->getAssoc($sql);

        if (empty($rs))
        {
            return array(
                'totalPipeline' => 0,
                'noStatus' => 0,
                'noContact' => 0,
                'contacted' => 0,
                'qualifying' => 0,
                'submitted' => 0,
                'interviewing' => 0,
                'offered' => 0,
                'candidateDeclined' => 0,
                'passedOn' => 0,
                'placed' => 0
            );
        }

        return $rs;
    }


    // FIXME: Document me.
    private function makePeriodCriterion($dateField, $period)
    {
        /* Note: we add a bogus "AND date > '1900-01-01'" condition to the
         * WHERE clause to force MySQL to use an index containing the date
         * column. MySQL can then build the entire result set without scanning
         * any rows.
         */
        $criteria = '';
        switch ($period)
        {
            case TIME_PERIOD_TODAY:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND DATE(%s) = CURDATE()',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_YESTERDAY:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND DATE(%s) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_THISWEEK:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND YEARWEEK(%s) = YEARWEEK(NOW())',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_LASTWEEK:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND YEARWEEK(%s) = YEARWEEK(DATE_SUB(CURDATE(), INTERVAL 7 DAY))',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_LASTTWOWEEKS:
                $criteria =sprintf(
                    'AND %s > \'1900-01-01\' AND (YEARWEEK(%s) = YEARWEEK(NOW()) OR YEARWEEK(%s) = YEARWEEK(NOW() - INTERVAL 7 DAY))',
                    $dateField,
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_THISMONTH:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND EXTRACT(YEAR_MONTH FROM %s) = EXTRACT(YEAR_MONTH FROM CURDATE())',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_LASTMONTH:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND EXTRACT(YEAR_MONTH FROM %s) = EXTRACT(YEAR_MONTH FROM DATE_SUB(CURDATE(), INTERVAL 1 MONTH))',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_THISYEAR:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND YEAR(%s) = YEAR(NOW())',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_LASTYEAR:
                $criteria = sprintf(
                    'AND %s > \'1900-01-01\' AND YEAR(%s) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 YEAR))',
                    $dateField,
                    $dateField
                );
                break;

            case TIME_PERIOD_TODATE:
            default:
                return sprintf('AND %s > \'1900-01-01\'', $dateField);
                break;
        }

        if ($this->_timeZoneOffset != 0)
        {
            $criteria = str_replace('CURDATE()', 'DATE_ADD(CURDATE(), INTERVAL ' . $this->_timeZoneOffset . ' HOUR)', $criteria);
            $criteria = str_replace('NOW()', 'DATE_ADD(NOW(), INTERVAL ' . $this->_timeZoneOffset . ' HOUR)', $criteria);
            $criteria = str_replace($dateField, 'DATE_ADD(' . $dateField . ', INTERVAL ' . $this->_timeZoneOffset . ' HOUR)', $criteria);
        }

        return $criteria;
    }
}

?>
