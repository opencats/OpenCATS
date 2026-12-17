<?php
include_once(LEGACY_ROOT . '/vendor/autoload.php');

use OpenCATS\Entity\JobOrder;
use OpenCATS\Entity\JobOrderRepository;
use OpenCATS\Entity\JobOrderRepositoryException;


/*
 * OpenCATS
 *
 * Portions Copyright (C) 2005-2007 Cognizo Technologies, Inc.
 * Originally released as part of CATS Standard Edition under the
 * CATS Public License 1.1a.
 *
 * See LICENSE.md.
 */

define('JOBORDERS_STATUS_SHARE',         100);
define('JOBORDERS_STATUS_ALL',           10100);

include_once(LEGACY_ROOT . '/lib/Desks.php');
include_once(LEGACY_ROOT . '/lib/Sectors.php');
include_once(LEGACY_ROOT . '/lib/Pipelines.php');
include_once(LEGACY_ROOT . '/lib/Calendar.php');
include_once(LEGACY_ROOT . '/lib/Pager.php');
include_once(LEGACY_ROOT . '/lib/History.php');
include_once(LEGACY_ROOT . '/lib/DataGrid.php');
include_once(LEGACY_ROOT . '/lib/JobOrderTypes.php');
include_once(LEGACY_ROOT . '/lib/JobOrderStatuses.php');

/**
 *	Job Orders Library
 *	@package    CATS
 *	@subpackage Library
 */
class JobOrders
{
    public $_db;

    public $extraFields;

    private $reportJobAccess = array();

    /** Complete the standard SQL visibility check when a report uses Job Show hooks. */
    public function passesReportShowHook($jobID)
    {
        if (empty($_SESSION['hooks']['JO_GET_1_SQL'])) return true;
        $jobID = (int) $jobID;
        if (!array_key_exists($jobID, $this->reportJobAccess))
        {
            $job = $this->get($jobID);
            $this->reportJobAccess[$jobID] = $job && (int) $job['jobOrderID'] === $jobID &&
                ($job['isAdminHidden'] != 1 || $_SESSION['CATS']->getAccessLevel('joborders.hidden') >= ACCESS_LEVEL_SA);
        }
        return $this->reportJobAccess[$jobID];
    }

    /** Active vacancy preview; actor is owner or recruiter. */
    public function getHomeCurrent($limit = 3)
    {
        if (!is_int($limit) || $limit < 1 || $limit > 10) throw new InvalidArgumentException('Invalid preview size.');
        if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() || $_SESSION['CATS']->getUserID() <= 0 ||
            $_SESSION['CATS']->getAccessLevel('joborders.list') < ACCESS_LEVEL_READ ||
            $_SESSION['CATS']->getAccessLevel('joborders.show') < ACCESS_LEVEL_READ) return null;
        $userID = (int) $_SESSION['CATS']->getUserID();
        $where = (JobOrderStatuses::isActionable('Active') ? "j.status = 'Active'" : '1=0') .
            ' AND (j.owner = ' . $userID . ' OR j.recruiter = ' . $userID . ')';
        if ($_SESSION['CATS']->getAccessLevel('joborders.hidden') < ACCESS_LEVEL_SA)
            $where .= ' AND COALESCE(j.is_admin_hidden, 0) <> 1';
        $total = $this->_db->getAssoc('SELECT COUNT(*) AS total FROM joborder j WHERE ' . $where);
        $company = $_SESSION['CATS']->getAccessLevel('companies.show') >= ACCESS_LEVEL_READ;
        $rows = $this->_db->getAllAssoc('SELECT j.joborder_id AS jobOrderID, j.title, j.status,
            j.openings_available AS openingsAvailable, DATEDIFF(CURDATE(), j.date_created) AS daysOld, ' .
            ($company ? 'c.name' : 'NULL') . ' AS companyName FROM joborder j ' .
            ($company ? 'LEFT JOIN company c ON c.company_id = j.company_id ' : '') .
            'WHERE ' . $where . ' ORDER BY j.date_created DESC, j.joborder_id DESC LIMIT ' . $limit);
        return array('total' => (int) ($total['total'] ?? 0), 'rows' => $rows);
    }


    /** Same record visibility and configured Open statuses as native Job lists. */
    public function getOperationsRows($activeOnly = false)
    {
        if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() || $_SESSION['CATS']->getUserID() <= 0 ||
            $_SESSION['CATS']->getAccessLevel('joborders.list') < ACCESS_LEVEL_READ ||
            $_SESSION['CATS']->getAccessLevel('joborders.show') < ACCESS_LEVEL_READ) return;
        $where = $activeOnly ? (JobOrderStatuses::isActionable('Active') ? "status = 'Active'" : '1=0') :
            'status IN ' . JobOrderStatuses::getOpenStatusSQL();
        if ($_SESSION['CATS']->getAccessLevel('joborders.hidden') < ACCESS_LEVEL_SA)
            $where .= ' AND COALESCE(is_admin_hidden,0) <> 1';
        $after = 0;
        do
        {
            $rows = $this->_db->getAllAssoc('SELECT joborder_id AS id, title, status, recruiter AS actor,
                owner, desk_id AS desk, sector_id AS sector, date_created AS sourceDate FROM joborder WHERE ' .
                $where . ' AND joborder_id > ' . $after . ' ORDER BY joborder_id LIMIT 200');
            foreach ($rows as $row) { $after = (int) $row['id']; yield $row; }
        } while (count($rows) === 200);
    }

    /** Native pipeline visibility, shared by reopening and both association entry points. */
    public function getForPipeline($jobOrderID, $forReopening = false)
    {
        if (!is_scalar($jobOrderID) || !ctype_digit((string) $jobOrderID) || (int) $jobOrderID <= 0 ||
            !isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() || $_SESSION['CATS']->getUserID() <= 0 ||
            $_SESSION['CATS']->getAccessLevel('pipelines.addToPipeline') < ACCESS_LEVEL_EDIT ||
            $_SESSION['CATS']->getAccessLevel('joborders.show') < ACCESS_LEVEL_READ ||
            ($forReopening && ($_SESSION['CATS']->getAccessLevel('joborders.edit') < ACCESS_LEVEL_EDIT ||
                $_SESSION['CATS']->getAccessLevel('pipelines.addActivity') < ACCESS_LEVEL_EDIT)))
            throw new RuntimeException('Job Order unavailable or permission denied.');
        $record = $this->get($jobOrderID);
        if (!$record || ($record['isAdminHidden'] == 1 &&
            $_SESSION['CATS']->getAccessLevel('joborders.hidden') < ACCESS_LEVEL_SA))
            throw new RuntimeException('Job Order unavailable or permission denied.');
        if ($forReopening || JobOrderStatuses::requiresReopening($record['status']))
        {
            $version = $this->_db->getAssoc('SELECT date_modified,
                (SELECT MAX(history_id) FROM history WHERE data_item_type = 400
                    AND data_item_id = j.joborder_id AND the_field = \'status\') AS statusHistoryID
                FROM joborder j WHERE joborder_id = ' . $this->_db->makeQueryInteger($jobOrderID));
            $record['reopenVersion'] = hash('sha256', json_encode(array($record, $version)));
        }
        return $record;
    }

    /** One explicit Full/Closed -> Active transition; History and Activity commit together. */
    public function reopen($jobOrderID, $vacancies, $expectedVersion)
    {
        if ((!is_string($vacancies) && !is_int($vacancies)) ||
            !preg_match('/^[1-9][0-9]{0,3}$/D', (string) $vacancies))
            throw new InvalidArgumentException('Enter a whole number of new vacancies from 1 to 9999.');
        if (!is_string($expectedVersion) || !preg_match('/^[a-f0-9]{64}$/D', $expectedVersion))
            throw new InvalidArgumentException('Reload the Job Order before reopening it.');
        $this->getForPipeline($jobOrderID, true);
        if (!JobOrderStatuses::isActionable('Active')) throw new RuntimeException('Active status is unavailable.');
        if (!$this->_db->beginTransaction()) throw new RuntimeException('Unable to begin reopening.');
        try
        {
            $this->_db->getAssoc('SELECT joborder_id FROM joborder WHERE joborder_id = ' .
                $this->_db->makeQueryInteger($jobOrderID) . ' FOR UPDATE');
            $before = $this->getForPipeline($jobOrderID, true);
            if (!JobOrderStatuses::requiresReopening($before['status']) ||
                !hash_equals($before['reopenVersion'], $expectedVersion))
                throw new RuntimeException('This Job Order has changed or has already been reopened. Reload its current state.');
            $total = $before['openings'];
            $available = $before['openingsAvailable'];
            if (!ctype_digit((string) $total) || !ctype_digit((string) $available) || $available > $total ||
                (int) $total - (int) $available > 2147483647 - (int) $vacancies)
                throw new RuntimeException('Existing vacancy capacity needs review before this Job Order can be reopened.');
            $total = (int) $total - (int) $available + (int) $vacancies;
            if (!$this->_db->query("UPDATE joborder SET status = 'Active', openings = " . $total .
                ', openings_available = ' . (int) $vacancies .
                ', first_actionable_at = IF(is_speculative = 0 AND first_actionable_at IS NULL, NOW(), first_actionable_at), date_modified = NOW() WHERE joborder_id = ' .
                $this->_db->makeQueryInteger($jobOrderID), true))
                throw new RuntimeException('Unable to reopen the Job Order.');
            $after = $this->get($jobOrderID);
            unset($before['reopenVersion']);
            if (!(new History())->storeHistoryChanges(DATA_ITEM_JOBORDER, $jobOrderID, $before, $after))
                throw new RuntimeException('Unable to record Job Order History.');
            include_once(LEGACY_ROOT . '/lib/ActivityEntries.php');
            if ((new ActivityEntries())->add($jobOrderID, DATA_ITEM_JOBORDER, ACTIVITY_STATUS_CHANGE,
                'Moved Job to Active. New vacancies: ' . (int) $vacancies . '.', $_SESSION['CATS']->getUserID(), $jobOrderID) <= 0)
                throw new RuntimeException('Unable to record Job Order Activity.');
            if (!$this->_db->commitTransaction()) throw new RuntimeException('Unable to commit reopening.');
            return true;
        }
        catch (Throwable $e)
        {
            $this->_db->rollbackTransaction();
            throw $e;
        }
    }

    /** Field-only administrative handover; caller must authorise and lock the record. */
    public function updateHandoverAssignment($id, $from, $to, $field = 'owner')
    {
        if (!in_array($field, array('owner', 'recruiter'), true)) return false;
        return $this->_db->query('UPDATE joborder SET ' . $field . ' = ' .
            $this->_db->makeQueryInteger($to) . ', date_modified = NOW() WHERE joborder_id = ' .
            $this->_db->makeQueryInteger($id) . ' AND ' . $field . ' = ' .
            $this->_db->makeQueryInteger($from), true) && $this->_db->getAffectedRows() === 1;
    }

    public function __construct()
    {
        $this->_db = DatabaseConnection::getInstance();
        $this->extraFields = new ExtraFields(DATA_ITEM_JOBORDER);
    }


    /** W08 uses existing administrator privileges and ordinary Job visibility. */
    public function getUnassignedWorkWarnings()
    {
        if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() ||
            $_SESSION['CATS']->getUserID() <= 0 ||
            $_SESSION['CATS']->getRealAccessLevel() < ACCESS_LEVEL_SA ||
            $_SESSION['CATS']->getAccessLevel('joborders.list') < ACCESS_LEVEL_READ ||
            $_SESSION['CATS']->getAccessLevel('joborders.edit') < ACCESS_LEVEL_EDIT ||
            $_SESSION['CATS']->getAccessLevel('joborders.show') < ACCESS_LEVEL_READ) return array();
        // Job statuses are stored identifiers, not numeric pipeline statuses.
        // Custom statuses have no authoritative actionable mapping. Fail closed.
        if (!in_array('Active', JobOrderStatuses::getAll()['Open'] ?? array(), true)) return array();
        $hidden = $_SESSION['CATS']->getAccessLevel('joborders.hidden') >= ACCESS_LEVEL_SA ? '' :
            ' AND (j.is_admin_hidden IS NULL OR j.is_admin_hidden <> 1)';
        $lastID = 0;
        $result = array();
        do
        {
            $rows = $this->_db->getAllAssoc('SELECT j.joborder_id AS jobOrderID, j.title, j.owner,
                j.recruiter, j.is_hot AS isHot, owner_user.user_id AS activeOwner,
                recruiter_user.user_id AS activeRecruiter FROM joborder j
                LEFT JOIN user owner_user ON owner_user.user_id = j.owner AND owner_user.access_level > ' . ACCESS_LEVEL_DISABLED . '
                LEFT JOIN user recruiter_user ON recruiter_user.user_id = j.recruiter AND recruiter_user.access_level > ' . ACCESS_LEVEL_DISABLED . '
                WHERE j.status = ' . $this->_db->makeQueryString('Active') . $hidden . '
                AND (owner_user.user_id IS NULL OR recruiter_user.user_id IS NULL)
                AND j.joborder_id > ' . $lastID . ' ORDER BY j.joborder_id LIMIT 200');
            foreach ($rows as $job)
            {
                $lastID = (int) $job['jobOrderID'];
                foreach (array('owner' => 'activeOwner', 'recruiter' => 'activeRecruiter') as $role => $active)
                {
                    if ($job[$active] !== null) continue;
                    $result[] = array('code' => 'W08', 'identity' => 'W08:joborder:' . $lastID . ':' . $role,
                        'entityType' => DATA_ITEM_JOBORDER, 'entityID' => $lastID, 'title' => $job['title'],
                        'reason' => 'invalid_' . $role, 'responsibility' => $role,
                        'sourceDate' => null, 'ageDays' => null, 'responsibleUserID' => $job[$role],
                        'routing' => 'joborders_administrator', 'taskID' => null, 'jobOrderID' => $lastID,
                        'coverage' => 'uncovered', 'priority' => $job['isHot'] ? 'high' : 'normal',
                        'sortGroup' => 1, 'evidence' => array('table' => 'joborder', 'id' => $lastID, 'field' => $role));
                }
            }
        } while (count($rows) === 200);
        return $result;
    }

    /**
     * Adds a job order to the database and returns its job order ID.
     *
     * @param string title
     * @param integer company ID
     * @param integer contact ID
     * @param string job description
     * @param string job order notes
     * @param string duration
     * @param string maximum rate
     * @param string job order type
     * @param boolean is job order hot
     * @param string (numeric) number of openings
     * @param string salary
     * @param string city
     * @param string state
     * @param string start date
     * @param integer entered-by user
     * @param integer recruiter user
     * @param integer owner user
     * @return new job order ID, or -1 on failure.
     */
    public function add($title, $companyId, $contactId, $description, $notes,
        $duration, $maxRate, $type, $isHot, $public, $openings, $companyJobId,
        $salary, $city, $state, $startDate, $enteredBy, $recruiter, $owner,
        $department, $questionnaire = false, $country = '', $deskID = false, $sectorID = null, $isSpeculative = 0, $requireHistory = false)
    {
        /* Get the department ID of the selected department. */
        // FIXME: Move this up to the UserInterface level. I don't like this
        //        tight coupling, and calling Contacts methods as static is
        //        bad.
        $departmentId = (new Contacts())->getDepartmentIDByName(
            $department, $companyId, $this->_db
        );
        $jobOrder = JobOrder::create(
            $title,
            $companyId,
            $contactId,
            $description,
            $notes,
            $duration,
            $maxRate,
            $type,
            $isHot,
            $public,
            $openings,
            $companyJobId,
            $salary,
            $city,
            $state,
            $country,
            $startDate,
            $enteredBy,
            $recruiter,
            $owner,
            $departmentId,
            $questionnaire,
            $deskID,
            $sectorID,
            $isSpeculative
        );
        $JobOrderRepository = new JobOrderRepository($this->_db);
        try {
            $jobOrderId = $JobOrderRepository->persist($jobOrder, new History(), $requireHistory);
        } catch (JobOrderRepositoryException $e) {
            return -1;
        }
        return $jobOrderId;
    }

    /**
     * Updates a job order.
     *
     * @param integer job order ID
     * @param string title
     * @param integer company ID
     * @param integer contact ID
     * @param string job description
     * @param string job order notes
     * @param string duration
     * @param string maximum rate
     * @param string job order type
     * @param boolean is job order hot
     * @param string (numeric) number of openings total
     * @param string (numeric) number of openings available
     * @param string salary
     * @param string city
     * @param string state
     * @param string start date
     * @param string status
     * @param integer recruiter user
     * @param integer owner user
     * @return boolean True if successful; false otherwise.
     */
    public function update($jobOrderID, $title, $companyJobID, $companyID,
        $contactID, $description, $notes, $duration, $maxRate, $type, $isHot,
        $openings, $openingsAvailable, $salary, $city, $state, $startDate, $status, $recruiter,
        $owner, $public, $email, $emailAddress, $department, $questionnaire = false, $country = false, $deskID = false, $sectorID = false, $isSpeculative = null)
    {
        if ($status === 'Active')
        {
            $current = $this->get($jobOrderID);
            if ($current && JobOrderStatuses::requiresReopening($current['status'])) return false;
        }
        // Evaluate the old row inside the same write, before status/classification assignments.
        // NULL means an existing caller omitted classification; preserve the stored value.
        $speculativeValue = $isSpeculative === null ? 'is_speculative' :
            (string) JobOrder::validateSpeculative($isSpeculative);
        $evidenceSQL = '';
        if (JobOrderStatuses::isActionable($status))
        {
            $evidenceSQL = "first_actionable_at = IF(first_actionable_at IS NULL AND " .
                $speculativeValue . " = 0 AND (NOT (status <=> 'Active') OR is_speculative = 1), " .
                "NOW(), first_actionable_at), ";
        }
        if ($isSpeculative !== null) $evidenceSQL .= 'is_speculative = ' . $speculativeValue . ', ';
        $deskSQL = '';
        if ($deskID !== false)
        {
            $current = $this->get($jobOrderID);
            if (empty($current)) return false;
            $deskID = (new Desks())->validateAssignment($deskID, $current['deskID']);
            $deskSQL = 'desk_id = ' . $this->_db->makeQueryIntegerOrNULL($deskID ?? -1) . ', ';
        }
        $sectorSQL = '';
        if ($sectorID !== false)
        {
            $current = $this->get($jobOrderID);
            if (empty($current)) return false;
            $sectorID = (new Sectors())->validateAssignment($sectorID, $current['sectorID']);
            $sectorSQL = 'sector_id = ' . $this->_db->makeQueryIntegerOrNULL($sectorID ?? -1) . ', ';
        }
        /* Get the department ID of the selected department. */
        // FIXME: Move this up to the UserInterface level. I don't like this
        //        tight coupling, and calling Contacts methods as static is
        //        bad.
        $departmentID = (new Contacts())->getDepartmentIDByName(
            $department, $companyID, $this->_db
        );

        if ($country === false)
        {
            $countrySQL = ",\n";
        }
        else
        {
            $countrySQL = sprintf(
                ",\n                country            = %s,\n",
                $this->_db->makeQueryStringOrNULL($country)
            );
        }

        // FIXME: Is the OrNULL usage below correct? Can these fields be NULL?
        $sql = sprintf(
            "UPDATE
                joborder
             SET
                %stitle              = %s,
                client_job_id      = %s,
                company_id         = %s,
                contact_id         = %s,
                start_date         = %s,
                description        = %s,
                notes              = %s,
                duration           = %s,
                rate_max           = %s,
                type               = %s,
                is_hot             = %s,
                openings           = %s,
                openings_available = %s,
                status             = %s,
                salary             = %s,
                city               = %s,
                state              = %s%s
                company_department_id = %s,
                recruiter          = %s,
                owner              = %s,
                public             = %s,
                date_modified      = NOW(),
                questionnaire_id   = %s
            WHERE
                joborder_id = %s",
            $evidenceSQL . $deskSQL . $sectorSQL,
            $this->_db->makeQueryString($title),
            $this->_db->makeQueryString($companyJobID),
            $this->_db->makeQueryInteger($companyID),
            $this->_db->makeQueryInteger($contactID),
            $this->_db->makeQueryStringOrNULL($startDate),
            $this->_db->makeQueryString($description),
            $this->_db->makeQueryString($notes),
            $this->_db->makeQueryString($duration),
            $this->_db->makeQueryString($maxRate),
            $this->_db->makeQueryString($type),
            ($isHot ? '1' : '0'),
            $this->_db->makeQueryInteger($openings),
            $this->_db->makeQueryInteger($openingsAvailable),
            $this->_db->makeQueryString($status),
            $this->_db->makeQueryString($salary),
            $this->_db->makeQueryString($city),
            $this->_db->makeQueryStringOrNULL($state),
            $countrySQL,
            $this->_db->makeQueryInteger($departmentID),
            $this->_db->makeQueryInteger($recruiter),
            $this->_db->makeQueryInteger($owner),
            ($public ? '1' : '0'),
            // Questionnaire ID or NULL if none
            $questionnaire !== false ? $this->_db->makeQueryInteger($questionnaire) : 'NULL',
            $this->_db->makeQueryInteger($jobOrderID)
        );

        if ($status === 'Active') $sql .= " AND status NOT IN ('Full', 'Closed')";
        $preHistory = $this->get($jobOrderID);
        $queryResult = $this->_db->query($sql);
        $postHistory = $this->get($jobOrderID);
        if ($status === 'Active' && JobOrderStatuses::requiresReopening($postHistory['status'])) return false;

        /* Store history. */
        $history = new History();
        $history->storeHistoryChanges(
            DATA_ITEM_JOBORDER, $jobOrderID, $preHistory, $postHistory
        );

        if (!$queryResult)
        {
            return false;
        }

        if (!empty($emailAddress))
        {
            /* Send e-mail notification. */
            //FIXME: Make subject configurable.
            $mailer = new Mailer();
            $mailerStatus = $mailer->sendToOne(
                array($emailAddress, ''),
                'CATS Notification: Job Order Ownership Change',
                $email,
                true
            );
        }

        return true;
    }

    /**
     * Removes a job order and all associated records from the system.
     *
     * @param integer job order ID
     * @return void
     */
    public function delete($jobOrderID)
    {
        /* Delete pipeline entries from candidate_joborder. */
        $sql = sprintf(
            "DELETE FROM
                candidate_joborder
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($jobOrderID)
        );
        $this->_db->query($sql);

        /* Delete pipeline history from candidate_joborder_status_history. */
        $sql = sprintf(
            "DELETE FROM
                candidate_joborder_status_history
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($jobOrderID)
        );
        $this->_db->query($sql);

        /* Delete job order activity entries. */
        $sql = sprintf(
            "DELETE FROM
                activity
            WHERE
                data_item_type = %s
            AND
                data_item_id = %s",
            DATA_ITEM_JOBORDER,
            $this->_db->makeQueryInteger($jobOrderID)
        );
        $this->_db->query($sql);

        /* Delete job order calendar events. */
        $sql = sprintf(
            "DELETE FROM
                calendar_event
            WHERE
                data_item_type = %s
            AND
                data_item_id = %s",
            DATA_ITEM_JOBORDER,
            $this->_db->makeQueryInteger($jobOrderID)
        );
        $this->_db->query($sql);

        $sql = sprintf(
            "UPDATE
                activity
            SET
                joborder_id = NULL
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($jobOrderID)
        );
        $this->_db->query($sql);

        $sql = sprintf(
            "UPDATE
                calendar_event
            SET
                joborder_id = -1
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($jobOrderID)
        );
        $this->_db->query($sql);

        /* Delete attachments. */
        $attachments = new Attachments();
        $attachmentsRS = $attachments->getAll(
            DATA_ITEM_JOBORDER, $jobOrderID
        );

        foreach ($attachmentsRS as $rowNumber => $row)
        {
            $attachments->delete($row['attachmentID']);
        }

        /* Delete from saved lists. */
        $sql = sprintf(
            "DELETE FROM
                saved_list_entry
            WHERE
                data_item_id = %s
            AND
                data_item_type = %s",
            $this->_db->makeQueryInteger($jobOrderID),
            DATA_ITEM_JOBORDER
        );
        $this->_db->query($sql);

        /* Delete extra fields. */
        $this->extraFields->deleteValueByDataItemID($jobOrderID);

        /* Delete the job order. */
        $sql = sprintf(
            "DELETE FROM
                joborder
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($jobOrderID)
        );
        $this->_db->query($sql);

        /* Store history. */
        $history = new History();
        $history->storeHistoryDeleted(DATA_ITEM_JOBORDER, $jobOrderID);
    }

    /**
     * Returns number of total activities (for joborders datagrid).
     *
     * @return integer count
     */
    public function getCount()
    {
        $sql = "SELECT
                COUNT(*) AS totalJobOrders
            FROM
                joborder";

        return $this->_db->getColumn($sql, 0, 0);
    }

    /**
     * Returns all relevent job order information for a given job order ID.
     *
     * @param integer job order ID
     * @return array job order data
     */
    public function get($jobOrderID, $forUpdate = false)
    {
        $sql = sprintf(
            "SELECT
                joborder.desk_id AS deskID,
                joborder.sector_id AS sectorID,
                joborder.is_speculative AS isSpeculative,
                joborder.first_actionable_at AS firstActionableAt,
                joborder.w02_reviewed_at AS w02ReviewedAt,
                joborder.w03_reviewed_at AS w03ReviewedAt,
                (SELECT name FROM desk WHERE desk.desk_id = joborder.desk_id) AS deskName,
                (SELECT name FROM sector WHERE sector.sector_id = joborder.sector_id) AS sectorName,
                joborder.joborder_id AS jobOrderID,
                joborder.company_id AS companyID,
                joborder.contact_id AS contactID,
                joborder.client_job_id AS companyJobID,
                joborder.title AS title,
                joborder.description AS description,
                joborder.type AS type,
                joborder.is_hot AS isHot,
                joborder.openings AS openings,
                joborder.openings_available AS openingsAvailable,
                joborder.notes AS notes,
                joborder.duration AS duration,
                joborder.rate_max AS maxRate,
                joborder.salary AS salary,
                joborder.status AS status,
                joborder.city AS city,
                joborder.state AS state,
                joborder.country AS country,
                joborder.recruiter AS recruiter,
                joborder.owner AS owner,
                joborder.public AS public,
                joborder.questionnaire_id as questionnaireID,
                joborder.is_admin_hidden AS isAdminHidden,
                company_department.name AS department,
                CONCAT(
                    contact.first_name, ' ', contact.last_name
                ) AS contactFullName,
                contact.phone_work AS contactWorkPhone,
                contact.email1 AS contactEmail,
                CONCAT(
                    recruiter_user.first_name, ' ', recruiter_user.last_name
                ) AS recruiterFullName,
                CONCAT(
                    entered_by_user.first_name, ' ', entered_by_user.last_name
                ) AS enteredByFullName,
                CONCAT(
                    owner_user.first_name, ' ', owner_user.last_name
                ) AS ownerFullName,
                owner_user.email AS owner_email,
                recruiter_user.email AS recruiter_email,
                DATE_FORMAT(
                    joborder.start_date, '%%m-%%d-%%y'
                ) AS startDate,
                DATEDIFF(
                    NOW(), joborder.date_created
                ) AS daysOld,
                DATE_FORMAT(
                    joborder.date_created, '" . DateUtility::getMysqlDateTimeFormat() . "'
                ) AS dateCreated,
                DATE_FORMAT(
                    joborder.date_modified, '" . DateUtility::getMysqlDateTimeFormat() . "'
                ) AS dateModified,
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
                company.name AS companyName
            FROM
                joborder
            LEFT JOIN company
                ON joborder.company_id = company.company_id
            LEFT JOIN contact
                ON joborder.contact_id = contact.contact_id
            LEFT JOIN user AS recruiter_user
                ON joborder.recruiter = recruiter_user.user_id
            LEFT JOIN user AS owner_user
                ON joborder.owner = owner_user.user_id
            LEFT JOIN user AS entered_by_user
                ON joborder.entered_by = entered_by_user.user_id
            LEFT JOIN candidate_joborder
                ON joborder.joborder_id = candidate_joborder.joborder_id
            LEFT JOIN company_department
                ON joborder.company_department_id = company_department.company_department_id
            WHERE
                joborder.joborder_id = %s
            GROUP BY
                joborder.joborder_id",
            $this->_db->makeQueryInteger($jobOrderID),
            PIPELINE_STATUS_SUBMITTED,
            $this->_db->makeQueryInteger($jobOrderID)
        );

        if (!eval(Hooks::get('JO_GET_1_SQL'))) return;

        return $this->_db->getAssoc($forUpdate ? rtrim($sql, " ;\t\r\n") . ' FOR UPDATE' : $sql);
    }

    /**
     * Returns all job order information relevant to the Edit Job Order page
     * for a given job order ID.
     *
     * @param integer job order ID
     * @return array job order data
     */
    public function getForEditing($jobOrderID)
    {
        $sql = sprintf(
            "SELECT
                joborder.desk_id AS deskID,
                joborder.sector_id AS sectorID,
                joborder.is_admin_hidden AS isAdminHidden,
                joborder.is_speculative AS isSpeculative,
                joborder.first_actionable_at AS firstActionableAt,
                joborder.w02_reviewed_at AS w02ReviewedAt,
                joborder.w03_reviewed_at AS w03ReviewedAt,
                (SELECT name FROM desk WHERE desk.desk_id = joborder.desk_id) AS deskName,
                (SELECT name FROM sector WHERE sector.sector_id = joborder.sector_id) AS sectorName,
                joborder.joborder_id AS jobOrderID,
                joborder.company_id AS companyID,
                company.name AS companyName,
                company_department.name AS department,
                joborder.contact_id AS contactID,
                joborder.client_job_id AS companyJobID,
                joborder.title AS title,
                joborder.description AS description,
                joborder.type AS type,
                joborder.is_hot AS isHot,
                joborder.openings AS openings,
                joborder.openings_available AS openingsAvailable,
                joborder.notes AS notes,
                joborder.duration AS duration,
                joborder.rate_max AS maxRate,
                joborder.salary AS salary,
                joborder.status AS status,
                joborder.city AS city,
                joborder.state AS state,
                joborder.country AS country,
                joborder.recruiter AS recruiter,
                joborder.owner AS owner,
                joborder.public AS public,
                joborder.questionnaire_id as questionnaireID,
                joborder.company_department_id AS departmentID,
                DATE_FORMAT(
                    joborder.start_date, '%%m-%%d-%%y'
                ) AS startDate
            FROM
                joborder
            LEFT JOIN company
                ON joborder.company_id = company.company_id
            LEFT JOIN company_department
                ON joborder.company_department_id = company_department.company_department_id
            WHERE
                joborder.joborder_id = %s",
            $jobOrderID
        );

        if (!eval(Hooks::get('JO_GET_EDIT_SQL'))) return;

        $rs = $this->_db->getAssoc($sql);

        return $rs;
    }

    /**
     * Returns the entire job orders list.
     *
     * @param flag job order status flag
     * @param integer assigned-to owner/recruiter user ID (optional)
     * @param integer assigned-to company ID (optional)
     * @param integer assigned-to contact ID (optional)
     * @param boolean only hot job orders
     * @return array job orders data
     */
    public function getAll($status, $userID = -1, $companyID = -1,
        $contactID = -1, $onlyHot = false, $onlyPublic = false, $allowAdministrativeHidden = false)
    {
        if ($userID >= 0)
        {
            $userCriterion = sprintf(
                "AND (joborder.recruiter = %s OR joborder.owner = %s)",
                $this->_db->makeQueryInteger($userID),
                $this->_db->makeQueryInteger($userID)
            );
        }
        else
        {
            $userCriterion = '';
        }

        if ($companyID >= 0)
        {
            $companyCriterion = sprintf(
                "AND company.company_id = %s",
                $this->_db->makeQueryInteger($companyID)
            );
        }
        else
        {
            $companyCriterion = '';
        }

        if ($contactID >= 0)
        {
            $contactCriterion = sprintf(
                "AND contact.contact_id = %s",
                $this->_db->makeQueryInteger($contactID)
            );
        }
        else
        {
            $contactCriterion = '';
        }

        if ($onlyHot)
        {
            $hotCriterion = "AND joborder.is_hot = 1";
        }
        else
        {
            $hotCriterion = '';
        }

        if ($onlyPublic)
        {
            $publicCriterion = "AND joborder.public = 1";
        }
        else
        {
            $publicCriterion = '';
        }

        if (!$allowAdministrativeHidden)
        {
            $adminHiddenCriterion = 'AND joborder.is_admin_hidden = 0';
        }
        else
        {
            $adminHiddenCriterion = '';
        }
        switch ($status)
        {
            case JOBORDERS_STATUS_SHARE:
                $statusCriterion = "AND joborder.status IN ".JobOrderStatuses::getShareStatusSQL();
                break;

            case JOBORDERS_STATUS_ALL:
            default:
                $statusCriterion = '';
                break;
        }

        $sql = sprintf(
            "SELECT
                joborder.joborder_id AS jobOrderID,
                joborder.client_job_id AS jobID,
                IF(attachment_id, 1, 0) AS attachmentPresent,
                joborder.title AS title,
                joborder.description AS jobDescription,
                joborder.notes AS notes,
                joborder.type AS type,
                joborder.is_hot AS isHot,
                joborder.openings AS openings,
                joborder.openings_available AS openingsAvailable,
                joborder.duration AS duration,
                joborder.city AS city,
                joborder.state AS state,
                joborder.country AS country,
                joborder.status AS status,
                joborder.company_department_id AS departmentID,
                joborder.questionnaire_id as questionnaireID,
                company.company_id AS companyID,
                company.name AS companyName,
                company_department.name AS departmentName,
                contact.contact_id AS contactID,
                recruiter_user.first_name AS recruiterFirstName,
                recruiter_user.last_name AS recruiterLastName,
                owner_user.first_name AS ownerFirstName,
                owner_user.last_name AS ownerLastName,
                DATE_FORMAT(
                    joborder.start_date, '%%m-%%d-%%y'
                ) AS startDate,
                DATE_FORMAT(
                    joborder.date_created, '%%m-%%d-%%y'
                ) AS dateCreated,
                DATE_FORMAT(
                    joborder.date_modified, '%%m-%%d-%%y'
                ) AS dateModified,
                DATEDIFF(
                    NOW(), joborder.date_created
                ) AS daysOld,
                COUNT(
                    candidate_joborder.joborder_id
                ) AS pipeline,
                (
                    SELECT
                        COUNT(*)
                    FROM
                        candidate_joborder_status_history
                    WHERE
                        joborder_id = joborder.joborder_id
                    AND
                        status_to = %s
                ) AS submitted,
                joborder.is_admin_hidden AS isAdminHidden,
                joborder.date_created AS dateCreatedSort
            FROM
                joborder
            LEFT JOIN company
                ON joborder.company_id = company.company_id
            LEFT JOIN contact
                ON joborder.contact_id = contact.contact_id
            LEFT JOIN company_department
                ON joborder.company_department_id = company_department.company_department_id
            LEFT JOIN candidate_joborder
                ON joborder.joborder_id = candidate_joborder.joborder_id
            LEFT JOIN user AS recruiter_user
                ON joborder.recruiter = recruiter_user.user_id
            LEFT JOIN user AS owner_user
                ON joborder.owner = owner_user.user_id
            LEFT JOIN attachment
                ON
                (
                    joborder.joborder_id = attachment.data_item_id
                    AND attachment.data_item_type = 400
                )
            WHERE
                1=1
            %s
            %s
            %s
            %s
            %s
            %s
            %s
            GROUP BY
                joborder.joborder_id
            ORDER BY
                daysOld ASC,
                dateCreatedSort DESC",
            PIPELINE_STATUS_SUBMITTED,
            $statusCriterion,
            $userCriterion,
            $companyCriterion,
            $contactCriterion,
            $hotCriterion,
            $publicCriterion,
            $adminHiddenCriterion
        );

        if (!eval(Hooks::get('JO_GET_ALL_SQL'))) return;

        return $this->_db->getAllAssoc($sql);
    }

    /**
     * Updates a job order's modified timestamp.
     *
     * @param integer job order ID
     * @return boolean True if successful; false otherwise.
     */
    public function updateModified($jobOrderID)
    {
        $sql = sprintf(
            "UPDATE
                joborder
            SET
                date_modified = NOW()
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($jobOrderID)
        );

        return (bool) $this->_db->query($sql);
    }

    /**
     * Updates a job order's openings available count.
     *
     * @param integer job order ID
     * @param integer openings
     * @return boolean True if successful; false otherwise.
     */
    public function updateOpeningsAvailable($jobOrderID, $count)
    {
        $sql = sprintf(
            "UPDATE
                joborder
            SET
                openings_available = %s
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($count),
            $this->_db->makeQueryInteger($jobOrderID)
        );

        return (bool) $this->_db->query($sql);
    }

    /**
     * Returns a human readable string representation
     * of the given typecode.
     *
     * @param string typecode
     * @return string human readable typecode
     */
    public static function typeCodeToString($typeCode)
    {
        $jobTypes = (new JobOrderTypes())->getAll();
        if(array_key_exists($typeCode, $jobTypes) && isset($jobTypes[$typeCode]))
        {
            return $jobTypes[$typeCode];
        }
        return '(Unknown)';
    }

    /**
     * Sets the administrative hide feature.  ASP site administrators
     * (root users) can use this to hide a job order from the site
     * owners.
     *
     * @param integer job order ID
     * @param integer new hidden state (1 = true)
     * @return boolean query response
     */
    public function administrativeHideShow($jobOrderID, $state)
    {
        $sql = sprintf(
            "UPDATE
                joborder
            SET
                is_admin_hidden = %s
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($state),
            $this->_db->makeQueryInteger($jobOrderID)
        );

        return (bool) $this->_db->query($sql);
    }

    public function checkOpenings($regardingID)
    {

        $sql = sprintf(
            "SELECT
                joborder.openings_available AS openingsAvailable
            FROM
                joborder
            WHERE
                joborder_id = %s",
            $this->_db->makeQueryInteger($regardingID)
        );

        $rs = $this->_db->getAllAssoc($sql);
        if(!$rs)
        {
            return false;
        }

        $openingsAvailable = intval($rs[0]['openingsAvailable']);

        if($openingsAvailable > 0)
        {
            return true;
        }
        else
        {
            return false;
        }
    }
}


class JobOrdersDataGrid extends DataGrid
{
    // FIXME: Fix ugly indenting - ~400 character lines = bad.
    public function __construct($instanceName, $parameters, $misc)
    {
        $this->_db = DatabaseConnection::getInstance();
        $this->_assignedCriterion = "";
        $this->_dataItemIDColumn = 'joborder.joborder_id';

        $this->_classColumns = array(
            'Desk' => array(
                'select' => 'desk.name AS deskName',
                'join' => 'LEFT JOIN desk ON desk.desk_id = joborder.desk_id',
                'pagerRender' => 'return Template::escapeHtml($rsData[\'deskName\'] ?? \'Unassigned\');',
                'sortableColumn' => 'deskName',
                'filter' => "COALESCE(desk.name, 'Unassigned')",
                'filterTypes' => '==',
                'exportable' => false,
                'pagerWidth' => 100),
            'Sector' => array(
                'select' => 'sector.name AS sectorName',
                'join' => 'LEFT JOIN sector ON sector.sector_id = joborder.sector_id',
                'pagerRender' => 'return Template::escapeHtml($rsData[\'sectorName\'] ?? \'Unclassified\');',
                'sortableColumn' => 'sectorName',
                'filter' => "COALESCE(sector.name, 'Unclassified')",
                'filterTypes' => '==',
                'exportable' => false,
                'pagerWidth' => 100),
            'Attachments' => array(  'select'   => 'IF(attachment_id, 1, 0) AS attachmentPresent',
                                     'pagerRender' => '
                                                    if ($rsData[\'attachmentPresent\'] == 1)
                                                    {
                                                        $return = \'<img src="images/paperclip.gif" alt="" width="16" height="16" title="Attachment Present" />\';
                                                    }
                                                    else
                                                    {
                                                        $return = \'<img src="images/mru/blank.gif" alt="" width="16" height="16" />\';
                                                    }

                                                    return $return;
                                                   ',

                                     'pagerWidth'    => 10,
                                     'pagerOptional' => true,
                                     'pagerNoTitle' => true,
                                     'sizable'  => false,
                                     'exportable' => false,
                                     'filterable' => false),

            'ID' =>        array(     'pagerRender'    => 'return $rsData[\'jobOrderID\'];',
                                      'sortableColumn' => 'jobOrderID',
                                      'pagerWidth'     => 33,
                                      'pagerOptional'  => true,
                                      'alphaNavigation'=> false,
                                      'exportColumnHeaderText' => 'id',
                                      'filter'         => 'joborder.joborder_id',
                                      'filterTypes'   => '===>=<'),

            'Company Job ID'  => array ('select' => 'joborder.client_job_id AS cpyJobID',
                                        'sortableColumn' => 'cpyJobID',
                                        'pagerWidth'     => 65,
                                        'pagerOptional'  => true,
                                        'alphaNavigation'=> false,
                                        'exportColumnHeaderText' => 'Company Job id',
                                        'columnHeaderText' => 'Cpy Job ID',
                                        'filter'         => 'joborder.client_job_id',
                                        'filterTypes'   => '===>=<'),

            'Title' =>       array('select'         => 'joborder.title AS title',
                                      'pagerRender'    => 'if ($rsData[\'isHot\'] == 1) $className =  \'jobLinkHot\'; else $className = \'jobLinkCold\'; return \'<a href="'.CATSUtility::getIndexName().'?m=joborders&amp;a=show&amp;jobOrderID=\'.$rsData[\'jobOrderID\'].\'" class="\'.$className.\'">\'.htmlspecialchars($rsData[\'title\']).\'</a>\';',
                                      'sortableColumn' => 'title',
                                      'pagerWidth'     => 165,
                                      'pagerOptional'  => false,
                                      'alphaNavigation'=> true,
                                      'filter'         => 'joborder.title'),

            'Company' =>       array('select'         => 'company.name AS companyName,
                                                          company.company_id AS companyID',
                                      'pagerRender'    => 'return \'<a href="'.CATSUtility::getIndexName().'?m=companies&amp;a=show&amp;companyID=\'.$rsData[\'companyID\'].\'">\'.htmlspecialchars($rsData[\'companyName\']).\'</a>\';',
                                      'sortableColumn' => 'companyName',
                                      'pagerWidth'     => 125,
                                      'pagerOptional'  => true,
                                      'alphaNavigation'=> true,
                                      'filter'         => 'company.name'),

            'Department' =>           array('select'   => 'company_department.name AS department',
                                      'join'           => 'LEFT JOIN company_department ON company_department.company_department_id = joborder.company_department_id',
                                      'pagerRender'    => 'return Template::escapeHtml($rsData[\'department\']);',
                                      'sortableColumn' => 'department',
                                      'pagerWidth'     => 95,
                                      'pagerOptional'  => true,
                                      'alphaNavigation'=> true,
                                      'filter'         => 'company_department.name'),

            'Type' =>           array('select'         => 'joborder.type AS type',
                                      'pagerRender'    => 'return Template::escapeHtml($rsData[\'type\']);',
                                      'sortableColumn' => 'type',
                                      'pagerWidth'     => 45,
                                      'pagerOptional'  => true,
                                      'alphaNavigation'=> false,
                                      'exportRender'   => 'return $rsData[\'type\'];',
                                      'filter'         => 'joborder.type'),

            'Status' =>         array('select'         => 'joborder.status AS status',
                                      'pagerRender'    => 'return Template::escapeHtml($rsData[\'status\']);',
                                      'exportRender'   => 'return $rsData[\'status\'];',
                                      'sortableColumn' => 'status',
                                      'pagerWidth'     => 45,
                                      'pagerOptional'  => true,
                                      'alphaNavigation'=> false,
                                      'filter'         => 'joborder.status'),

            'Age' =>            array('select'         => 'DATEDIFF(NOW(), joborder.date_created) AS daysOld',
                                      'pagerRender'    => 'return $rsData[\'daysOld\'];',
                                      'sortableColumn' => 'daysOld',
                                      'pagerWidth'     => 45,
                                      'pagerOptional'  => true,
                                      'alphaNavigation'=> false,
                                      'filterHaving'  => 'daysOld',
                                      'filterTypes'   => '===>=<'),

            'Created' =>       array('select'   => 'DATE_FORMAT(joborder.date_created, \'%m-%d-%y\') AS dateCreated',
                                     'pagerRender'      => 'return $rsData[\'dateCreated\'];',
                                     'sortableColumn'     => 'dateCreatedSort',
                                     'pagerWidth'    => 60,
                                     'filterHaving' => 'DATE_FORMAT(joborder.date_created, \'%m-%d-%y\')'),

            'Modified' =>      array('select'   => 'DATE_FORMAT(joborder.date_modified, \'%m-%d-%y\') AS dateModified',
                                     'pagerRender'      => 'return $rsData[\'dateModified\'];',
                                     'sortableColumn'     => 'dateModifiedSort',
                                     'pagerWidth'    => 60,
                                     'pagerOptional' => true,
                                     'filterHaving' => 'DATE_FORMAT(joborder.date_modified, \'%m-%d-%y\')'),
            'In Pipeline' => array('select'     => '(
                                                            SELECT
                                                                COUNT(*)
                                                            FROM
                                                                candidate_joborder
                                                            WHERE
                                                                joborder_id = joborder.joborder_id
                                                          ) AS totalPipeline',
                                       'pagerRender'      => 'return $rsData[\'totalPipeline\'];',
                                       'sortableColumn'     => 'totalPipeline',
                                       'columnHeaderText' => 'Total',
                                       'pagerWidth'    => 25,
                                       'filterHaving'  => 'totalPipeline',
                                       'filterTypes'   => '===>=<'),

            'Not Contacted' => array('select'   => '(
                                                              SELECT
                                                                  COUNT(*)
                                                              FROM
                                                                  candidate_joborder
                                                              WHERE
                                                                  joborder_id = joborder.joborder_id
                                                              AND
                                                                  (status = '.PIPELINE_STATUS_NOCONTACT.' OR status = '.PIPELINE_STATUS_NOSTATUS.')
                                                          ) AS notContacted',
                                       'pagerRender'      => 'return $rsData[\'notContacted\'];',
                                       'sortableColumn'     => 'notContacted',
                                       'columnHeaderText' => 'NC',
                                       'pagerWidth'    => 25,
                                       'filterHaving'  => 'notContacted',
                                       'filterTypes'   => '===>=<'),

            'Submitted' =>       array('select'   => '(
                                                            SELECT
                                                                COUNT(*)
                                                            FROM
                                                                candidate_joborder_status_history
                                                            WHERE
                                                                joborder_id = joborder.joborder_id
                                                            AND
                                                                status_to = '.PIPELINE_STATUS_SUBMITTED.'
                                                        ) AS submitted',
                                     'pagerRender'      => 'return $rsData[\'submitted\'];',
                                     'sortableColumn'     => 'submitted',
                                     'columnHeaderText' => 'S',
                                     'pagerWidth'    => 25,
                                     'filterHaving'  => 'submitted',
                                     'filterTypes'   => '===>=<'),

            'Pipeline' =>       array('select'   => '(
                                                            SELECT
                                                                COUNT(*)
                                                            FROM
                                                                candidate_joborder
                                                            WHERE
                                                                joborder_id = joborder.joborder_id
                                                        ) AS pipeline',
                                     'pagerRender'      => 'return $rsData[\'pipeline\'];',
                                     'sortableColumn'     => 'pipeline',
                                     'columnHeaderText' => 'P',
                                     'pagerWidth'    => 25,
                                     'filterHaving'  => 'pipeline',
                                     'filterTypes'   => '===>=<'),

             'Interviews' =>       array('select'   => '(
                                                             SELECT
                                                                 COUNT(*)
                                                             FROM
                                                                 candidate_joborder_status_history
                                                             WHERE
                                                                 joborder_id = joborder.joborder_id
                                                             AND
                                                                 status_to = '.PIPELINE_STATUS_INTERVIEWING.'
                                                         ) AS interviewingCount',
                                      'pagerRender'      => 'return $rsData[\'interviewingCount\'];',
                                      'sortableColumn'     => 'interviewingCount',
                                      'columnHeaderText' => 'I',
                                      'pagerWidth'    => 25,
                                      'filterHaving'  => 'interviewingCount',
                                      'filterTypes'   => '===>=<'),

            'Owner' =>         array('select'   => 'owner_user.first_name AS ownerFirstName,' .
                                                   'owner_user.last_name AS ownerLastName,' .
                                                   'CONCAT(owner_user.last_name, owner_user.first_name) AS ownerSort',
                                     'join'     => 'LEFT JOIN user AS owner_user ON joborder.owner = owner_user.user_id',
                                     'pagerRender'      => 'return Template::escapeHtml(StringUtility::makeInitialName($rsData[\'ownerFirstName\'], $rsData[\'ownerLastName\'], false, LAST_NAME_MAXLEN));',
                                     'exportRender'     => 'return $rsData[\'ownerFirstName\'] . " " .$rsData[\'ownerLastName\'];',
                                     'sortableColumn'     => 'ownerSort',
                                     'pagerWidth'    => 75,
                                     'alphaNavigation' => true,
                                     'filter'         => 'CONCAT(owner_user.first_name, owner_user.last_name)'),

            'Recruiter' =>     array('select'   => 'recruiter_user.first_name AS recruiterFirstName,' .
                                                   'recruiter_user.last_name AS recruiterLastName,' .
                                                   'CONCAT(recruiter_user.last_name, recruiter_user.first_name) AS recruiterSort',
                                     'join'     => 'LEFT JOIN user AS recruiter_user ON joborder.recruiter = recruiter_user.user_id',
                                     'pagerRender'      => 'return Template::escapeHtml(StringUtility::makeInitialName($rsData[\'recruiterFirstName\'], $rsData[\'recruiterLastName\'], false, LAST_NAME_MAXLEN));',
                                     'exportRender'     => 'return $rsData[\'recruiterFirstName\'] . " " .$rsData[\'recruiterLastName\'];',
                                     'sortableColumn'     => 'recruiterSort',
                                     'pagerWidth'    => 75,
                                     'alphaNavigation' => true,
                                     'filter'         => 'CONCAT(recruiter_user.first_name, recruiter_user.last_name)'),

            'Contact' =>       array('select'   => 'contact.first_name AS contactFirstName,' .
                                                   'contact.last_name AS contactLastName,' .
                                                   'CONCAT(contact.last_name, contact.first_name) AS contactSort,' .
                                                   'contact.contact_id AS contactID',
                                     'pagerRender'      => 'return \'<a href="'.CATSUtility::getIndexName().'?m=contacts&amp;a=show&amp;contactID=\'.$rsData[\'contactID\'].\'">\'.Template::escapeHtml(StringUtility::makeInitialName($rsData[\'contactFirstName\'], $rsData[\'contactLastName\'], false, LAST_NAME_MAXLEN)).\'</a>\';',
                                     'exportRender'     => 'return $rsData[\'contactFirstName\'] . " " .$rsData[\'contactLastName\'];',
                                     'sortableColumn'     => 'contactSort',
                                     'pagerWidth'    => 75,
                                     'alphaNavigation' => true,
                                     'filter'         => 'CONCAT(contact.first_name, contact.last_name)'),

            'Contact Phone' => array('select'   => 'contact.phone_work AS contactPhone',
                                     'pagerRender'      => 'return Template::escapeHtml($rsData[\'contactPhone\']);',
                                     'exportRender'     => 'return $rsData[\'contactPhone\'];',
                                     'sortableColumn'     => 'contactPhone',
                                     'pagerWidth'    => 85,
                                     'alphaNavigation' => false,
                                     'filter'         => 'contact.phone_work'),

            'City'          => array('select'   => 'joborder.city AS locationCity',
                                     'pagerRender'      => 'return Template::escapeHtml($rsData[\'locationCity\']);',
                                     'exportRender'     => 'return $rsData[\'locationCity\'];',
                                     'sortableColumn'     => 'locationCity',
                                     'pagerWidth'    => 65,
                                     'alphaNavigation' => true,
                                     'filter'         => 'joborder.city'),

            'State'          => array('select'   => 'joborder.state AS locationState',
                                     'pagerRender'      => 'return Template::escapeHtml($rsData[\'locationState\']);',
                                     'exportRender'     => 'return $rsData[\'locationState\'];',
                                     'sortableColumn'     => 'locationState',
                                     'pagerWidth'    => 65,
                                     'alphaNavigation' => true,
                                     'filter'         => 'joborder.state'),

            'Max Rate'          => array('select'   => 'joborder.rate_max AS maxRate',
                                     'pagerRender'      => 'return Template::escapeHtml($rsData[\'maxRate\']);',
                                     'exportRender'     => 'return $rsData[\'maxRate\'];',
                                     'sortableColumn'     => 'maxRate',
                                     'pagerWidth'    => 85,
                                     'alphaNavigation' => false,
                                     'filter'         => 'joborder.rate_max',
                                     'filterTypes'   => '===>=<'),

            'Salary'          => array('select'   => 'joborder.salary AS salary',
                                     'pagerRender'      => 'return Template::escapeHtml($rsData[\'salary\']);',
                                     'exportRender'     => 'return $rsData[\'salary\'];',
                                     'sortableColumn'     => 'salary',
                                     'pagerWidth'    => 85,
                                     'alphaNavigation' => false,
                                     'filter'         => 'joborder.salary',
                                     'filterTypes'   => '===>=<'),

            'Duration'          => array('select'   => 'joborder.duration AS duration',
                                     'pagerRender'      => 'return Template::escapeHtml($rsData[\'duration\']);',
                                     'exportRender'     => 'return $rsData[\'duration\'];',
                                     'sortableColumn'     => 'duration',
                                     'pagerWidth'    => 85,
                                     'alphaNavigation' => false,
                                     'filter'         => 'joborder.duration',
                                     'filterTypes'   => '===>=<'),

            'Openings'      => array('select'   => 'joborder.openings_available AS openingsAvailable',
                                     'pagerRender'      => 'return $rsData[\'openingsAvailable\'];',
                                     'exportRender'     => 'return $rsData[\'openingsAvailable\'];',
                                     'sortableColumn'     => 'openingsAvailable',
                                     'pagerWidth'    => 85,
                                     'alphaNavigation' => false,
                                     'filter'         => 'joborder.openings_available',
                                     'filterTypes'   => '===>=<'),

            'Misc Notes' =>    array('select'  => 'joborder.notes AS notes',
                                     'pagerRender'    => 'return CATSUtility::sanitizeHtmlAllowlist($rsData[\'notes\']);',
                                     'sortableColumn'    => 'notes',
                                     'pagerWidth'   => 300,
                                     'filter'         => 'joborder.notes'),

            'OwnerID' =>       array('select'    => '',
                                     'filter'    => 'joborder.owner, joborder.recruiter',
                                     'filterInList' => true,
                                     'pagerOptional' => false,
                                     'filterable' => false,
                                     'filterDescription' => 'Only My Job Orders'),

            'IsHot' =>         array('select'    => '',
                                     'filter'    => 'joborder.is_hot',
                                     'pagerOptional' => false,
                                     'filterable' => false,
                                     'filterDescription' => 'Only Hot Job Orders'),

            'Public/Private' => array('select'  => 'IF(joborder.public, \'Public\', \'Private\') AS public',
                                    'sortableColumn'    => 'public',
                                    'pagerWidth'   => 50,
                                    'filter'         => 'IF(joborder.public, \'Public\', \'Private\')')
        );

        if (!eval(Hooks::get('JOBORDERS_DATAGRID_COLUMNS'))) return;

        /* Extra fields get added as columns here. */
        $jobOrders = new JobOrders();
        $extraFieldsRS = $jobOrders->extraFields->getSettings();
        foreach ($extraFieldsRS as $index => $data)
        {
            $fieldName = $data['fieldName'];

            if (!isset($this->_classColumns[$fieldName]))
            {
                $columnDefinition = $jobOrders->extraFields->getDataGridDefinition($index, $data, $this->_db);

                /* Return false for extra fields that should not be columns. */
                if ($columnDefinition !== false)
                {
                    $this->_classColumns[$fieldName] = $columnDefinition;
                }
            }
        }

        parent::__construct($instanceName, $parameters, $misc);
    }

    /**
     * Returns the sql statment for the pager.
     *
     * @return array clients data
     */
    public function getSQL($selectSQL, $joinSQL, $whereSQL, $havingSQL, $orderSQL, $limitSQL, $distinct = '')
    {
        // FIXME: Factor out Session dependency.
        if ($_SESSION['CATS']->isLoggedIn() && $_SESSION['CATS']->getAccessLevel(ACL::SECOBJ_ROOT) < ACCESS_LEVEL_SA)
        {
            $adminHiddenCriterion = 'AND joborder.is_admin_hidden = 0';
        }
        else
        {
            $adminHiddenCriterion = '';
        }

        if ($this->getMiscArgument() != 0)
        {
            $savedListID = (int) $this->getMiscArgument();
            $joinSQL  .= ' INNER JOIN saved_list_entry
                                    ON saved_list_entry.data_item_type = '.DATA_ITEM_JOBORDER.'
                                    AND saved_list_entry.data_item_id = joborder.joborder_id
                                    AND saved_list_entry.saved_list_id = '.$savedListID;
        }
        else
        {
            $joinSQL  .= ' LEFT JOIN saved_list_entry
                                    ON saved_list_entry.data_item_type = '.DATA_ITEM_JOBORDER.'
                                    AND saved_list_entry.data_item_id = joborder.joborder_id';
        }

        if (!eval(Hooks::get('JOBORDER_DATAGRID_GETSQL'))) return;

        $sql = sprintf(
            "SELECT SQL_CALC_FOUND_ROWS %s
                joborder.joborder_id AS jobOrderID,
                joborder.joborder_id AS exportID,
                joborder.date_modified AS dateModifiedSort,
                joborder.date_created AS dateCreatedSort,
                joborder.is_hot AS isHot,
            %s
            FROM
                joborder
            LEFT JOIN company
                ON joborder.company_id = company.company_id
            LEFT JOIN contact
                ON joborder.contact_id = contact.contact_id
            LEFT JOIN attachment
                ON joborder.joborder_id = attachment.data_item_id
                AND attachment.data_item_type = %s
            %s
            WHERE
                1=1
            %s
            %s
            %s
            GROUP BY joborder.joborder_id
            %s
            %s
            %s",
            $distinct,
            $selectSQL,
            DATA_ITEM_JOBORDER,
            $joinSQL,
            $adminHiddenCriterion,
            (strlen($whereSQL) > 0) ? ' AND ' . $whereSQL : '',
            $this->_assignedCriterion,
            (strlen($havingSQL) > 0) ? ' HAVING ' . $havingSQL : '',
            $orderSQL,
            $limitSQL
        );

        return $sql;
    }
}

?>
