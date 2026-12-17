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

/* Calendar event type flags. */
define('CALENDAR_EVENT_CALL',      100);
define('CALENDAR_EVENT_EMAIL',     200);
define('CALENDAR_EVENT_MEETING',   300);
define('CALENDAR_EVENT_INTERVIEW', 400);
define('CALENDAR_EVENT_PERSONAL',  500);
define('CALENDAR_EVENT_OTHER',     600);


include_once(LEGACY_ROOT . '/lib/Template.php');
include_once(LEGACY_ROOT . '/lib/ResultSetUtility.php');
include_once(LEGACY_ROOT . '/lib/DateUtility.php');
include_once(LEGACY_ROOT . '/lib/Companies.php');
include_once(LEGACY_ROOT . '/lib/Candidates.php');
include_once(LEGACY_ROOT . '/lib/JobOrders.php');
include_once(LEGACY_ROOT . '/lib/Contacts.php');
include_once(LEGACY_ROOT . '/lib/Mailer.php');


/**
 *	Calendar Library
 *	@package    CATS
 *	@subpackage Library
 */
class Calendar
{
    private $_db;
    private $_userID;


    /** Own appointments today and later, using native Calendar dates and association visibility. */
    public function getHomeUpcoming($limit = 3)
    {
        if (!is_int($limit) || $limit < 1 || $limit > 10) throw new InvalidArgumentException('Invalid preview size.');
        if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() || $this->_userID <= 0 ||
            $_SESSION['CATS']->getAccessLevel('calendar.show') < ACCESS_LEVEL_READ) return null;
        $can = function ($action) { return $_SESSION['CATS']->getAccessLevel($action) >= ACCESS_LEVEL_READ; };
        $job = $can('joborders.show') ? '1' : '0';
        $hiddenJob = $_SESSION['CATS']->getAccessLevel('joborders.hidden') >= ACCESS_LEVEL_SA ? '' : ' AND COALESCE(j.is_admin_hidden,0) <> 1';
        $linkedHidden = str_replace('j.', 'linked.', $hiddenJob);
        $candidate = $can('candidates.show') ? '1' : '0';
        $hiddenCandidate = $_SESSION['CATS']->getAccessLevel('candidates.hidden') >= ACCESS_LEVEL_SA ? '' : ' AND COALESCE(c.is_admin_hidden,0) <> 1';
        return $this->_db->getAllAssoc("SELECT e.calendar_event_id AS eventID, e.title, DATE_FORMAT(e.date, '%Y-%m-%d') AS date, e.all_day AS allDay,
            e.data_item_id AS dataItemID, e.data_item_type AS dataItemType, e.joborder_id AS jobOrderID,
            DATE_FORMAT(e.date, '" . str_replace('%%', '%', DateUtility::getMysqlTimeFormat()) . "') AS time
            FROM calendar_event e
            LEFT JOIN candidate c ON e.data_item_type = 100 AND c.candidate_id = e.data_item_id
            LEFT JOIN contact ct ON e.data_item_type = 300 AND ct.contact_id = e.data_item_id
            LEFT JOIN company co ON e.data_item_type = 200 AND co.company_id = e.data_item_id
            LEFT JOIN joborder j ON e.data_item_type = 400 AND j.joborder_id = e.data_item_id
            LEFT JOIN joborder linked ON linked.joborder_id = e.joborder_id
            WHERE e.entered_by = " . (int) $this->_userID . " AND e.date >= CURDATE()
            AND ((COALESCE(e.data_item_type,0) <= 0 AND COALESCE(e.data_item_id,0) <= 0)
                OR (e.data_item_type = 100 AND " . $candidate . " AND c.candidate_id IS NOT NULL" . $hiddenCandidate . ")
                OR (e.data_item_type = 300 AND " . ($can('contacts.show') ? '1' : '0') . " AND ct.contact_id IS NOT NULL)
                OR (e.data_item_type = 200 AND " . ($can('companies.show') ? '1' : '0') . " AND co.company_id IS NOT NULL)
                OR (e.data_item_type = 400 AND " . $job . " AND j.joborder_id IS NOT NULL" . $hiddenJob . "))
            AND (COALESCE(e.joborder_id,0) <= 0 OR (" . $job . " AND linked.joborder_id IS NOT NULL" . $linkedHidden . "))
            ORDER BY e.date, e.calendar_event_id LIMIT " . $limit);
    }


    public function __construct()
    {
        // FIXME: Factor out Session dependency.
        $this->_userID = $_SESSION['CATS']->getUserID();

        $this->_db = DatabaseConnection::getInstance();
    }


    /** Read-only leaver inventory. updateEvent() has no reassignment parameter. */
    public function getHandoverInventory($userID)
    {
        (new Users())->assertHandoverAdministrator();
        if ($_SESSION['CATS']->getAccessLevel('calendar.show') < ACCESS_LEVEL_READ) return array();
        $userID = Desks::normalizeID($userID);
        if ($userID === null) throw new InvalidArgumentException('Invalid Calendar user.');
        $visibility = $_SESSION['CATS']->getAccessLevel('calendar.show') >= ACCESS_LEVEL_SA ? '' :
            ' AND (public = 1 OR entered_by = ' . (int) $_SESSION['CATS']->getUserID() . ')';
        $result = array();
        $after = 0;
        do
        {
            $rows = $this->_db->getAllAssoc('SELECT calendar_event_id AS eventID, title, date,
                data_item_type AS dataItemType, data_item_id AS dataItemID, joborder_id AS jobOrderID
                FROM calendar_event WHERE entered_by = ' . $userID . ' AND date >= UTC_TIMESTAMP()' .
                $visibility . ' AND calendar_event_id > ' . $after . ' ORDER BY calendar_event_id LIMIT 100');
            foreach ($rows as $row)
            {
                $after = (int) $row['eventID'];
                $allowed = true;
                $parents = array(DATA_ITEM_CANDIDATE => 'Candidates', DATA_ITEM_JOBORDER => 'JobOrders',
                    DATA_ITEM_CONTACT => 'Contacts', DATA_ITEM_COMPANY => 'Companies');
                $associations = array();
                if ((int) $row['dataItemID'] > 0)
                {
                    $model = $parents[$row['dataItemType']] ?? null;
                    if (!$model) continue;
                    $associations[] = array($model, $row['dataItemID']);
                }
                if ((int) $row['jobOrderID'] > 0) $associations[] = array('JobOrders', $row['jobOrderID']);
                foreach ($associations as [$model, $id])
                {
                    if ($_SESSION['CATS']->getAccessLevel(strtolower($model) . '.show') < ACCESS_LEVEL_READ) { $allowed = false; break; }
                    $parent = (new $model())->get($id);
                    if (!$parent || ($model === 'Candidates' && !CandidateAuthorization::canAccessCandidateRecord($parent)) ||
                        ($model === 'JobOrders' && $parent['isAdminHidden'] == 1 &&
                         $_SESSION['CATS']->getAccessLevel('joborders.hidden') < ACCESS_LEVEL_SA)) { $allowed = false; break; }
                }
                if ($allowed) $result[] = $row;
                if (count($result) === 51) return $result;
            }
        } while (count($rows) === 100);
        return $result;
    }

    /**
     * Returns an array of events in a month, keyed by each day of the month.
     * There will always be a key present for each day of the month, but if
     * there are no events for a day then it's corresponding value will be an
     * empty array.
     *
     * @param integer Month number (1-12).
     * @param integer Year (four-digit).
     * @return array Multi-dimensional result set array.
     */
    public function getEventArray($month, $year)
    {
        $adminHiddenCriterion = $_SESSION['CATS']->getAccessLevel('candidates.hidden') < ACCESS_LEVEL_SA
            ? 'AND NOT EXISTS (
                SELECT 1 FROM candidate
                WHERE calendar_event.data_item_type = ' . DATA_ITEM_CANDIDATE . '
                  AND candidate.candidate_id = calendar_event.data_item_id
                  AND candidate.is_admin_hidden = 1
            )'
            : '';

        // FIXME: Rewrite this query to use date ranges in WHERE, so that
        //        indexes can be used.
        $sql = sprintf(
            "SELECT
                calendar_event.calendar_event_id AS eventID,
                calendar_event.data_item_id AS dataItemID,
                calendar_event.data_item_type AS dataItemType,
                calendar_event.joborder_id AS jobOrderID,
                calendar_event.duration AS duration,
                calendar_event.all_day AS allDay,
                calendar_event.title AS title,
                calendar_event.description AS description,
                calendar_event.reminder_enabled AS reminderEnabled,
                calendar_event.reminder_email AS reminderEmail,
                calendar_event.reminder_time AS reminderTime,
                calendar_event.public AS public,
                DATE_FORMAT(
                    calendar_event.date, '%%d'
                ) AS day,
                DATE_FORMAT(
                    calendar_event.date, '%%m'
                ) AS month,
                DATE_FORMAT(
                    calendar_event.date, '%%y'
                ) AS year,
                DATE_FORMAT(
                    calendar_event.date, '%%m-%%d-%%y'
                ) AS date,
                DATE_FORMAT(
                    calendar_event.date, '" . DateUtility::getMysqlTimeFormat() . "'
                ) AS time,
                DATE_FORMAT(
                    calendar_event.date, '%%H'
                ) AS hour,
                DATE_FORMAT(
                    calendar_event.date, '%%i'
                ) AS minute,
                calendar_event.date AS dateSort,
                DATE_FORMAT(
                    calendar_event.date_created, '" . DateUtility::getMysqlDateTimeFormat() . "'
                ) AS dateCreated,
                calendar_event_type.calendar_event_type_id AS eventType,
                calendar_event_type.short_description AS eventTypeDescription,
                entered_by_user.user_id AS userID,
                entered_by_user.first_name AS enteredByFirstName,
                entered_by_user.last_name AS enteredByLastName
            FROM
                calendar_event
            LEFT JOIN calendar_event_type
                ON calendar_event.type = calendar_event_type.calendar_event_type_id
            LEFT JOIN user AS entered_by_user
                ON calendar_event.entered_by = entered_by_user.user_id
            WHERE
                DATE_FORMAT(calendar_event.date, '%%c') = %s
            AND
                DATE_FORMAT(calendar_event.date, '%%Y') = %s
            %s
            ORDER BY
                dateSort ASC",
            $month,
            $year,
            $adminHiddenCriterion
        );

        $rs = $this->_db->getAllAssoc($sql);

        /* Build an array of result set arrays for each day of the month.
         * Days without any events scheduled will have an empty array.
         */
        $daysInMonth = DateUtility::getDaysInMonth($month, $year);
        for ($i = 1; $i <= $daysInMonth; ++$i)
        {
            /* See if we can find a row in the result set that has 'day' set
             * to $i.
             */
            $firstOffset = ResultSetUtility::findRowByColumnValue(
                $rs, 'day', $i
            );

            /* Found? If yes, $firstOffset now contains the offset of the row;
             * otherwise false.
             */
            if ($firstOffset === false)
            {
                /* No events for this date. */
                $array[$i] = array();
                continue;
            }

            /* Store the first row we found that has 'day' set to $i. */
            $array[$i] = array($rs[$firstOffset]);

            /* There could be more than one row that has 'day' set to $i
             * (multiple events on the same day). We are going to tell
             * findRowByColumnValue() to skip the first row (we found it
             * and stored it already), and then keep increasing the number
             * of rows to skip until we can't find any more rows.
             */
            for ($skip = 1; ; ++$skip)
            {
                $nextOffset = ResultSetUtility::findRowByColumnValue(
                    $rs, 'day', $i, $skip
                );
                if ($nextOffset === false)
                {
                    /* No more rows for this date. */
                    break;
                }

                /* Found another one; store the row. */
                $array[$i][] = $rs[$nextOffset];
            }
        }

        return $array;
    }

    /**
     * Returns all events which are due for every site.
     *
     * @return array Multi-dimensional result set array of events data, or
     *               array() if no records are present.
     */
    public function getAllDueReminders()
    {
        /* The date-math below is done in a backwards kindof way intentionally.
         * Leaving calendar_event.date outside of a function call should allow
         * an index to be used on it.
         */
        $sql = sprintf(
            "SELECT
                calendar_event.calendar_event_id AS eventID,
                calendar_event.data_item_id AS dataItemID,
                calendar_event.data_item_type AS dataItemType,
                calendar_event.joborder_id AS jobOrderID,
                calendar_event.duration AS duration,
                calendar_event.all_day AS allDay,
                calendar_event.title AS title,
                calendar_event.description AS description,
                calendar_event.reminder_enabled AS reminderEnabled,
                calendar_event.reminder_email AS reminderEmail,
                calendar_event.reminder_time AS reminderTime,
                calendar_event.public AS public,
                calendar_event.date AS dateSort,
                calendar_event_type.calendar_event_type_id AS eventType,
                calendar_event_type.short_description AS eventTypeDescription,
                entered_by_user.user_id AS userID,
                entered_by_user.first_name AS enteredByFirstName,
                entered_by_user.last_name AS enteredByLastName
            FROM
                calendar_event
            LEFT JOIN calendar_event_type
                ON calendar_event.type = calendar_event_type.calendar_event_type_id
            LEFT JOIN user AS entered_by_user
                ON calendar_event.entered_by = entered_by_user.user_id
            WHERE
                calendar_event.reminder_enabled = 1
            AND
                DATE_ADD(NOW(), INTERVAL calendar_event.reminder_time MINUTE) >= calendar_event.date"
        );

        return $this->_db->getAllAssoc($sql);
    }

    /**
     * Returns all calendar event types defined in the database.
     *
     * @return array Multi-dimensional result set array of event types data, or
     *               array() if no records are present.
     */
    public function getAllEventTypes()
    {
        $sql = sprintf(
            "SELECT
                calendar_event_type.calendar_event_type_id AS typeID,
                calendar_event_type.short_description AS description,
                calendar_event_type.icon_image AS iconImage
            FROM
                calendar_event_type
            ORDER BY
                typeID ASC"
        );

        return $this->_db->getAllAssoc($sql);
    }

    /**
     * Returns a calendar event.
     *
     * @param integer Calendar Event ID.
     * @return array Calendar event data array, or empty array if no record
     *               is present.
     */
    public function get($eventID)
    {
        $sql = sprintf(
            "SELECT
                calendar_event.calendar_event_id AS eventID,
                calendar_event.entered_by AS enteredBy
            FROM
                calendar_event
            WHERE
                calendar_event.calendar_event_id = %s",
            $this->_db->makeQueryInteger($eventID)
        );

        return $this->_db->getAssoc($sql);
    }

    /**
     * Adds a calendar event to the database.
     *
     * @param flag Calendar event type flag.
     * @param string SQL-format date / time string for the event.
     * @param string Long event description
     * @param boolean Is this an all-day event?
     * @param integer Entered-by user ID.
     * @param integer Data Item ID with which to associate this event, or -1
     *                if none.
     * @param flag Data Item type flag corresponding with $dataItemID, or -1
     *             if none.
     * @param integer|null Job Order ID with which to associate this event, or
     *                     NULL if none.
     * @param string Short event title.
     * @param integer Event duration in minutes.
     * @param boolean Enable reminders?
     * @param string E-mail address to send reminders.
     * @param integer Minutes before event occurrs to send reminders.
     * @param boolean Is this a public event entry?
     * @param integer Time zone offset from GMT.
     * @return integer New Calendar Event ID, or -1 on failure.
     */
    // FIXME: Time Zone Offset probably shouldn't be paramaterized.
    public function addEvent($type, $date, $description, $allDay, $enteredBy,
        $dataItemID, $dataItemType, $jobOrderID, $title, $duration,
        $reminderEnabled, $reminderEmail, $reminderTime, $isPublic,
        $timeZoneOffset)
    {
        if ($jobOrderID === null)
        {
            $jobOrderIDSQL = 'NULL';
        }
        else
        {
            $jobOrderIDSQL = $this->_db->makeQueryInteger($jobOrderID);
        }

        $sql = sprintf(
            "INSERT INTO calendar_event (
                type,
                date,
                description,
                all_day,
                entered_by,
                data_item_id,
                data_item_type,
                joborder_id,
                date_created,
                date_modified,
                title,
                duration,
                reminder_enabled,
                reminder_email,
                reminder_time,
                public
            )
            VALUES (
                %s,
                DATE_SUB(%s, INTERVAL %s HOUR),
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                NOW(),
                NOW(),
                %s,
                %s,
                %s,
                %s,
                %s,
                %s
            )",
            $this->_db->makeQueryInteger($type),
            $this->_db->makeQueryString($date),
            $this->_db->makeQueryInteger($timeZoneOffset),
            $this->_db->makeQueryString($description),
            ($allDay ? '1' : '0'),
            $this->_db->makeQueryInteger($enteredBy),
            $this->_db->makeQueryInteger($dataItemID),
            $this->_db->makeQueryInteger($dataItemType),
            $jobOrderIDSQL,
            $this->_db->makeQueryString($title),
            $this->_db->makeQueryInteger($duration),
            ($reminderEnabled ? '1' : '0'),
            $this->_db->makeQueryString($reminderEmail),
            $this->_db->makeQueryInteger($reminderTime),
            ($isPublic ? '1' : '0')
        );

        $queryResult = $this->_db->query($sql);
        if (!$queryResult)
        {
            return -1;
        }

        return $this->_db->getLastInsertID();
    }

    /**
     * Adds a calendar event to the database.
     *
     * @param integer Calendar Event ID.
     * @param flag Calendar event type flag.
     * @param string SQL-format date / time string for the event.
     * @param string Long event description
     * @param boolean Is this an all-day event?
     * @param integer Data Item ID with which to associate this event, or -1
     *                if none.
     * @param flag Data Item type flag corresponding with $dataItemID, or -1
     *             if none.
     * @param integer|null Job Order ID with which to associate this event, or
     *                     NULL if none.
     * @param string Short event title.
     * @param integer Event duration in minutes.
     * @param boolean Enable reminders?
     * @param string E-mail address to send reminders.
     * @param integer Minutes before event occurrs to send reminders.
     * @param boolean Is this a public event entry?
     * @param integer Time zone offset from GMT.
     * @return boolean True if successful; false otherwise.
     */
    // FIXME: Time Zone Offset probably shouldn't be paramaterized.
    public function updateEvent($eventID, $type, $date, $description, $allDay,
        $dataItemID, $dataItemType, $jobOrderID, $title, $duration,
        $reminderEnabled, $reminderEmail, $reminderTime, $isPublic,
        $timeZoneOffset)
    {
        if ($jobOrderID === null)
        {
            $jobOrderIDSQL = 'NULL';
        }
        else
        {
            $jobOrderIDSQL = $this->_db->makeQueryInteger($jobOrderID);
        }

        $sql = sprintf(
            "UPDATE
                calendar_event
            SET
                type             = %s,
                date             = DATE_SUB(%s, INTERVAL %s HOUR),
                description      = %s,
                all_day          = %s,
                data_item_id     = %s,
                data_item_type   = %s,
                joborder_id      = %s,
                date_modified    = NOW(),
                title            = %s,
                duration         = %s,
                reminder_enabled = %s,
                reminder_email   = %s,
                reminder_time    = %s,
                public           = %s
            WHERE
                calendar_event_id = %s",
            $this->_db->makeQueryInteger($type),
            $this->_db->makeQueryString($date),
            $this->_db->makeQueryInteger($timeZoneOffset),
            $this->_db->makeQueryString($description),
            ($allDay ? '1' : '0'),
            $this->_db->makeQueryInteger($dataItemID),
            $this->_db->makeQueryInteger($dataItemType),
            $jobOrderIDSQL,
            $this->_db->makeQueryString($title),
            $this->_db->makeQueryInteger($duration),
            ($reminderEnabled ? '1' : '0'),
            $this->_db->makeQueryString($reminderEmail),
            $this->_db->makeQueryInteger($reminderTime),
            ($isPublic ? '1' : '0'),
            $this->_db->makeQueryInteger($eventID)
        );

        return (bool) $this->_db->query($sql);
    }

    /**
     * Sets the reminder_enabled flag for an event to 0 in the database.
     * This is generally done after a reminder is sent for an event.
     *
     * FIXME: Add a new flag to mark reminders as triggered, so that events
     * that HAD reminders still have history preserved.
     *
     * @param integer Event ID on which to operate.
     * @return boolean Did the query execute successfully?
     */
    public function updateEventDisableReminder($eventID)
    {
        $sql = sprintf(
            "UPDATE
                calendar_event
            SET
                reminder_enabled = 0
            WHERE
                calendar_event_id = %s",
            $this->_db->makeQueryInteger($eventID)
        );

        return (bool) $this->_db->query($sql);
    }

    /**
     * Removes a calendar event from the system.
     *
     * @param integer Event ID to delete.
     * @return boolean Did the query execute successfully?
     */
    public function deleteEvent($eventID)
    {
        $sql = sprintf(
            "DELETE FROM
                calendar_event
            WHERE
                calendar_event_id = %s",
            $this->_db->makeQueryInteger($eventID)
        );

        return (bool) $this->_db->query($sql);
    }

    /**
     * Returns a string for parsing by calendar.js from an event array.
     *
     * FIXME: Refactor so that this method grabs the event data too?
     * Look into.
     *
     * FIXME: Document this format!
     *
     * @param array Event array (for example, from Calendar::getEventArray().
     * @param integer Month number (1-12).
     * @param integer Year (four-digit).
     * @param boolean Show events from EVERYONE?
     * @return string Event data string for calendar.js to parse.
     */
    public function makeEventString($eventArray, $month, $year,
        $showAllUsersEvents = true)
    {
        $stringArray = array();

        foreach ($eventArray as $day => $dayData)
        {
            foreach ($dayData as $event)
            {
                $eventParameters = array();
                $eventParameters[] = sprintf(
                    'datetime|%s,%s,%s,%s,%s',
                    $event['year'] + 2000,
                    $event['month'],
                    $event['day'],
                    $event['hour'],
                    $event['minute']
                );

                unset($event['year']);
                unset($event['month']);
                unset($event['day']);
                unset($event['hour']);
                unset($event['minute']);

                if ($event['dataItemType'] > 0)
                {
                    $event['displayDataItemSmall'] = $this->getHTMLOfLink(
                        $event['dataItemID'], $event['dataItemType'], false
                    );
                    $event['displayDataItemLarge'] = $this->getHTMLOfLink(
                        $event['dataItemID'], $event['dataItemType'], true
                    );
                }

                foreach ($event AS $field => $value)
                {
                    if (empty($value))
                    {
                        continue;
                    }

                    $eventParameters[] = $field . '|' . str_replace(
                        '+', ' ', urlencode($value)
                    );
                }

                /* Filter out events user should not see here. */
                if ($showAllUsersEvents || $event['public'] == '1' ||
                    $event['userID'] == $this->_userID)
                {
                    $stringArray[] = implode('*', $eventParameters);
                }
            }
        }

        if (empty($stringArray))
        {
            return 'noentries|' . $year . ',' . $month;
        }

        return implode('@', $stringArray);
    }

    /**
     * Returns all upcoming calendar events for a data item.
     *
     * @param flag Data Item type flag.
     * @param integer Data Item ID.
     * @return array Multi-dimensional result set array of events data, or
     *               array() if no records are present.
     */
    public function getUpcomingEventsByDataItem($dataItemType, $dataItemID)
    {
        $currentDateForMySQL = date('Y-m-d 00:00:00', time());

        $sql = sprintf(
            "SELECT
                calendar_event.calendar_event_id AS eventID,
                calendar_event.title AS title,
                calendar_event.all_day AS allDay,
                calendar_event.description AS description,
                calendar_event.public AS public,
                DATE_FORMAT(
                    calendar_event.date, '" . DateUtility::getMysqlDateTimeFormat() . "'
                ) AS dateShow,
                DATE_FORMAT(
                    calendar_event.date, '%%d'
                ) AS day,
                DATE_FORMAT(
                    calendar_event.date, '%%m'
                ) AS month,
                DATE_FORMAT(
                    calendar_event.date, '%%y'
                ) AS year,
                calendar_event.date AS dateSort,
                entered_by_user.user_id AS userID,
                entered_by_user.first_name AS enteredByFirstName,
                entered_by_user.last_name AS enteredByLastName,
                calendar_event_type.short_description AS type,
                calendar_event_type.icon_image AS typeImage
            FROM
                calendar_event
            LEFT JOIN user AS entered_by_user
                ON calendar_event.entered_by = entered_by_user.user_id
            LEFT JOIN calendar_event_type
                ON calendar_event.type = calendar_event_type.calendar_event_type_id
            WHERE
                calendar_event.date >= %s
            AND
            (
                calendar_event.public = 1
                OR calendar_event.entered_by = %s
            )
            AND
                calendar_event.data_item_type = %s
            AND
                calendar_event.data_item_id = %s
            ORDER BY
                dateSort ASC",
            $this->_db->makeQueryString($currentDateForMySQL),
            $this->_userID,
            $this->_db->makeQueryInteger($dataItemType),
            $this->_db->makeQueryInteger($dataItemID)
        );

        return $this->_db->getAllAssoc($sql);
    }

    /**
     * Returns HTML for the 'my upcoming events' component of the dashboard /
     * calendar.
     *
     * @param integer Maximum number of events to return.
     * @param flag Type / format of upcoming events to return.
     * @param bool $includeHeading Whether to include the legacy heading.
     * @return string Upcoming events HTML.
     */
    public function getUpcomingEventsHTML($limit, $flag = UPCOMING_FOR_CALENDAR, $includeHeading = true)
    {
        $adminHiddenCriterion = $_SESSION['CATS']->getAccessLevel('candidates.hidden') < ACCESS_LEVEL_SA
            ? 'AND NOT EXISTS (
                SELECT 1 FROM candidate
                WHERE calendar_event.data_item_type = ' . DATA_ITEM_CANDIDATE . '
                  AND candidate.candidate_id = calendar_event.data_item_id
                  AND candidate.is_admin_hidden = 1
            )'
            : '';

        switch ($flag)
        {
            case UPCOMING_FOR_CALENDAR:
                $HTML = '<div class="noteUnsizedSpan">My Upcoming Events / Calls</div>';
                $style = '';
                $criteria = '';
                break;

            case UPCOMING_FOR_DASHBOARD:
                $HTML = '<div class="noteUnsizedSpan" style="width:100%;">My Upcoming Events</div>';
                $style = 'font-size:11px;';
                $criteria = 'AND NOT TYPE = 100';
                break;

            case UPCOMING_FOR_DASHBOARD_FUP:
                $HTML = '<div class="noteUnsizedSpan">My Upcoming Calls</div>';
                $style = 'font-size:11px;';
                $criteria = 'AND TYPE = 100';
                break;
        }

        if (!$includeHeading)
        {
            $HTML = '';
        }

        /* Get today's events. */
        $sql = sprintf(
            "SELECT
                calendar_event.calendar_event_id AS eventID,
                calendar_event.title AS title,
                calendar_event.description AS description,
                calendar_event.public AS public,
                calendar_event.all_day AS allDay,
                DATE_FORMAT(
                    calendar_event.date, '%%d'
                ) AS day,
                DATE_FORMAT(
                    calendar_event.date, '%%m'
                ) AS month,
                DATE_FORMAT(
                    calendar_event.date, '%%y'
                ) AS year,
                DATE_FORMAT(
                    calendar_event.date, '%%m-%%d-%%y'
                ) AS date,
                DATE_FORMAT(
                    calendar_event.date, '" . DateUtility::getMysqlTimeFormat() . "'
                ) AS time,
                calendar_event.date AS dateSort,
                entered_by_user.user_id AS userID,
                entered_by_user.first_name AS enteredByFirstName,
                entered_by_user.last_name AS enteredByLastName
            FROM
                calendar_event
            LEFT JOIN user AS entered_by_user
                ON calendar_event.entered_by = entered_by_user.user_id
            WHERE
                TO_DAYS(NOW()) = TO_DAYS(calendar_event.date)
            AND
            (
                %s
                OR calendar_event.entered_by = %s
            )
            %s
            %s
            ORDER BY
                dateSort ASC",
            ($flag == UPCOMING_FOR_CALENDAR ? 'calendar_event.public = 1' : 'false'),
            $this->_userID,
            $criteria,
            $adminHiddenCriterion
        );
        $todayRS = $this->_db->getAllAssoc($sql);

        /* Get events after today. */
        $sql = sprintf(
            "SELECT
                calendar_event.calendar_event_id AS eventID,
                calendar_event.title AS title,
                calendar_event.description AS description,
                calendar_event.public AS public,
                calendar_event.all_day AS allDay,
                DATE_FORMAT(
                    calendar_event.date, '%%d'
                ) AS day,
                DATE_FORMAT(
                    calendar_event.date, '%%m'
                ) AS month,
                DATE_FORMAT(
                    calendar_event.date, '%%y'
                ) AS year,
                DATE_FORMAT(
                    calendar_event.date, '%%m-%%d-%%y'
                ) AS date,
                DATE_FORMAT(
                    calendar_event.date, '" . DateUtility::getMysqlTimeFormat() . "'
                ) AS time,
                calendar_event.date AS dateSort,
                entered_by_user.user_id AS userID,
                entered_by_user.first_name AS enteredByFirstName,
                entered_by_user.last_name AS enteredByLastName
            FROM
                calendar_event
            LEFT JOIN user AS entered_by_user
                ON calendar_event.entered_by = entered_by_user.user_id
            WHERE
                DATE(calendar_event.date) > CURDATE()
            AND
                TO_DAYS(NOW()) != TO_DAYS(calendar_event.date)
            AND
            (
                calendar_event.public = 1
                OR calendar_event.entered_by = %s
            )
            %s
            %s
            ORDER BY
                dateSort ASC
            LIMIT
                0, %s",
            $this->_userID,
            $criteria,
            $adminHiddenCriterion,
            $limit
        );
        $futureRS = $this->_db->getAllAssoc($sql);

        $indexName = CATSUtility::getIndexName();

        foreach ($todayRS as $rowIndex => $row)
        {
            if ($row['allDay'] == '1')
            {
                $time = 'All Day';
            }
            else
            {
                $time = $row['time'];
            }

            $formatString = '<span title="%s" style="%s">%s %s: <a href="%s?m=calendar'
                . '&amp;view=DAYVIEW&amp;month=%s&amp;year=20%s&amp;day=%s'
                . '&amp;showEvent=%s" style="%s">%s</a></span><br />';

            $HTML .= sprintf(
                $formatString,
                htmlspecialchars($row['description']),
                $style,
                $row['date'],
                $time,
                $indexName,
                $row['month'],
                $row['year'],
                $row['day'],
                $row['eventID'],
                $style,
                htmlspecialchars($row['title'])
            );
        }

        foreach ($futureRS as $rowIndex => $row)
        {
            if ($row['allDay'] == '1')
            {
                $time = 'All Day';
            }
            else
            {
                $time = $row['time'];
            }

            $formatString = ''
                . '<span title="%s" style="%s">%s %s: <a href="%s?m=calendar'
                . '&amp;view=DAYVIEW&amp;month=%s&amp;year=20%s&amp;day=%s'
                . '&amp;showEvent=%s" style="%s">%s</a></span><br />';

            $HTML .= sprintf(
                $formatString,
                htmlspecialchars($row['description']),
                $style,
                $row['date'],
                $time,
                $indexName,
                $row['month'],
                $row['year'],
                $row['day'],
                $row['eventID'],
                $style,
                htmlspecialchars($row['title'])
            );
        }

        return $HTML;
    }

    /**
     * Returns link HTML for a data item.
     *
     * @param flag Data Item type flag.
     * @param integer Data Item ID.
     * @param boolean Show name / data item title?
     * @return string Link HTML (<a href="...">...</a>).
     */
    private function getHTMLOfLink($dataItemID, $dataItemType, $showTitle = true)
    {
        $string = '<a href="' . CATSUtility::getIndexName();

        switch ($dataItemType)
        {
            case DATA_ITEM_CANDIDATE:
                $candidates = new Candidates();
                $string .= '?m=candidates&amp;a=show&amp;candidateID=' . $dataItemID . '">';
                $string .= '<img src="images/mru/candidate.gif" alt="" style="border: none;" title="Candidate" />';
                if ($showTitle)
                {
                    $data = $candidates->get($dataItemID);
                    if (!isset($data['firstName']))
                    {
                        $string = '<img src="images/mru/company.gif" alt="" style="border: none;" /> (Candidate Deleted)<a>';
                    }
                    else
                    {
                        $string .= '&nbsp;' . Template::escapeHtml($data['firstName']) . ' ' . Template::escapeHtml($data['lastName']);
                    }
                }
                $image = 'images/mru/candidate.gif';
                break;

            case DATA_ITEM_COMPANY:
                $companies = new Companies();
                $string .= '?m=companies&amp;a=show&amp;companyID=' . $dataItemID . '">';
                $string .= '<img src="images/mru/company.gif" alt="" style="border: none;" title="Company" />';
                if ($showTitle)
                {
                    $data = $companies->get($dataItemID);
                    if (!isset($data['name']))
                    {
                        $string = '<img src="images/mru/company.gif" alt="" style="border: none;" /> (Company Deleted)<a>';
                    }
                    else
                    {
                        $string .= '&nbsp;' . Template::escapeHtml($data['name']);
                    }
                }
                break;

            case DATA_ITEM_CONTACT:
                $contacts = new Contacts();
                $string .= '?m=contacts&amp;a=show&amp;contactID=' . $dataItemID . '">';
                $string .= '<img src="images/mru/contact.gif" alt="" style="border: none;" title="Contact" />';
                if ($showTitle)
                {
                    $data = $contacts->get($dataItemID);
                    if (!isset($data['firstName']))
                    {
                        $string = '<img src="images/mru/contact.gif" alt="" style="border: none;" /> (Contact Deleted)<a>';
                    }
                    else
                    {
                        $string .= '&nbsp;' . Template::escapeHtml($data['firstName']) . ' ' . Template::escapeHtml($data['lastName']);
                    }
                }
                break;

            case DATA_ITEM_JOBORDER:
                $jobOrders = new JobOrders();
                $string .= '?m=joborders&amp;a=show&amp;jobOrderID=' . $dataItemID . '">';
                $string .= '<img src="images/mru/job_order.gif" alt="" style="border: none;" title="Job Order" />';
                if ($showTitle)
                {
                    $data = $jobOrders->get($dataItemID);
                    if (!isset($data['title']))
                    {
                        $string = '<img src="images/mru/job_order.gif" alt="" style="border: none;" /> (Job Order Deleted)<a>';
                    }
                    else
                    {
                        $string .= '&nbsp;' . Template::escapeHtml($data['title']);
                    }
                }
                break;
        }

        $string .= '</a>';

        return $string;
    }

    /**
     * Sends an e-mail using Mailer.
     *
     * FIXME: Having to specify a site ID here doesn't fit with our design, but
     * it's required for reminder processing.
     *
     * @param integer Site ID as which to send the e-mail (for history logging
     *                purposes, etc.).
     * @param integer User ID as which to send the e-mail (for history logging
     *                purposes, etc.).
     * @param string Destination e-mail address(es), separated by ',' or ';'.
     * @param string E-mail subject.
     * @param string E-mail body.
     * @return void
     */
    public function sendEmail($userID, $destination, $subject, $body)
    {
        if (empty($destination))
        {
            return;
        }

        /* Send e-mail notification. */
        $mailer = new Mailer($userID);

        $destination = str_replace(',', ';', $destination);
        $destinations = explode(';', $destination);

        foreach ($destinations as $address)
        {
            $mailerStatus = $mailer->sendToOne(
                array($address, ''),
                $subject,
                $body,
                true
            );
        }
    }
}

/**
 *	Calendar Settings Library
 *	@package    CATS
 *	@subpackage Library
 */
class CalendarSettings
{
    private $_db;
    private $_userID;


    public function __construct()
    {
        // FIXME: Factor out Session dependency.
        $this->_userID = $_SESSION['CATS']->getUserID();
        $this->_db = DatabaseConnection::getInstance();
    }


    /**
     * Returns all calendar settings for a site.
     *
     * @return array (setting => value)
     */
    public function getAll()
    {
        /* Default values. */
        $settings = array(
            'noAjax' => '0',
            'defaultPublic' => '0',
            'dayStart' => '8',
            'dayStop' => '18',
            'firstDayMonday' => '1',
            'calendarView' => 'MONTHVIEW'
        );

        $sql = sprintf(
            "SELECT
                settings.setting AS setting,
                settings.value AS value
            FROM
                settings
            WHERE
                settings.settings_type = %s",
            SETTINGS_CALENDAR
        );
        $rs = $this->_db->getAllAssoc($sql);

        /* Override default settings with settings from the database. */
        foreach ($rs as $rowIndex => $row)
        {
            foreach ($settings as $setting => $value)
            {
                if ($row['setting'] == $setting)
                {
                    $settings[$setting] = $row['value'];
                }
            }
        }

        return $settings;
    }

    /**
     * Sets a calendar setting for a site.
     *
     * @param string setting name
     * @param string setting value
     * @return void
     */
    public function set($setting, $value)
    {
        $sql = sprintf(
            "DELETE FROM
                settings
            WHERE
                settings.setting = %s
            AND
                settings_type = %s",
            $this->_db->makeQueryStringOrNULL($setting),
            SETTINGS_CALENDAR
        );
        $this->_db->query($sql);

        $sql = sprintf(
            "INSERT INTO settings (
                setting,
                value,
                settings_type
            )
            VALUES (
                %s,
                %s,
                %s
            )",
            $this->_db->makeQueryStringOrNULL($setting),
            $this->_db->makeQueryStringOrNULL($value),
            SETTINGS_CALENDAR
         );
         $this->_db->query($sql);
    }
}

?>
