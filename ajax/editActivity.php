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

include_once(__DIR__ . '/bootstrap.php');


include_once(LEGACY_ROOT . '/lib/ActivityEntries.php');


$interface = new SecureAJAXInterface();

if ($_SERVER['REQUEST_METHOD'] !== 'POST')
{
    $interface->outputXMLErrorPage(-1, 'Invalid request.');
    die();
}

if (!$interface->isRequiredIDValid('activityID'))
{
    $interface->outputXMLErrorPage(-1, 'Invalid activity ID.');
    die();
}

if (!$interface->isRequiredIDValid('type'))
{
    $interface->outputXMLErrorPage(-1, 'Invalid activity entry type.');
    die();
}

if (!is_string($_POST['jobOrderID'] ?? null) ||
    ($_POST['jobOrderID'] !== 'NULL' && (!ctype_digit($_POST['jobOrderID']) || (int) $_POST['jobOrderID'] <= 0)))
{
    $interface->outputXMLErrorPage(-1, 'Invalid job order ID.');
    die();
}

if (!isset($_POST['notes']))
{
    $interface->outputXMLErrorPage(-1, 'Invalid notes.');
    die();
}

$activityID = $_POST['activityID'];
$activityEntries = new ActivityEntries();
$activityEntry = $activityEntries->get($activityID);
if (!$activityEntries->canModify($activityEntry, false))
{
    $interface->outputXMLErrorPage(-1, ERROR_NO_PERMISSION);
    die();
}

$type       = $_POST['type'];
$jobOrderID = (int) $_POST['jobOrderID'];
if ($jobOrderID <= 0)
{
    $jobOrderID = -1;
}
else if ($jobOrderID !== (int) $activityEntry['jobOrderID'] &&
    !ActivityEntries::canAssociateJobOrder($activityEntry['dataItemType'], $activityEntry['dataItemID'], $jobOrderID))
{
    $interface->outputXMLErrorPage(-1, ERROR_NO_PERMISSION);
    die();
}

/* Decode and trim the activity notes from the company. */
$activityNote = trim(urldecode($_POST['notes']));
$activityDate = trim(urldecode($_POST['date']));
$activityHour = trim(urldecode($_POST['hour']));
$activityMinute = trim(urldecode($_POST['minute']));

$dateFormatFlag = $_SESSION['CATS']->getDateFormat();

if (!DateUtility::validate('-', $activityDate, $dateFormatFlag))
{
    die('Invalid availability date.');
    return;
}

/* Convert time fields to a 'HH:MM:SS' string. */
$is24 = $_SESSION['CATS']->isTimeFormat24();
$activityAMPM = $is24 ? '' : trim(urldecode($_POST['ampm']));
$timeStr = DateUtility::normalizeActivityTime($activityHour, $activityMinute, $activityAMPM, $is24);
if ($timeStr === false)
{
    die('Invalid time.');
}

/* Create MySQL date string w/ 24hr time (YYYY-MM-DD HH:MM:SS). */
$date = DateUtility::convert('-', $activityDate, $dateFormatFlag, DATE_FORMAT_YYYYMMDD) . ' ' . $timeStr;

/* Save the new activity entry. */
$activityEntries->update($activityID, $type, $activityNote, $jobOrderID, $date, $_SESSION['CATS']->getTimeZoneOffset());

/* Grab the current activity entry. */
$activityEntry = $activityEntries->get($activityID);

/* Send back "(No Notes)" to be displayed if we don't have any. */
if (empty($activityEntry['notes']))
{
    $activityEntry['notes'] = '(No Notes)';
}

/* Send back the XML data. */
$interface->outputXMLPage(
    "<data>\n" .
    "    <errorcode>0</errorcode>\n" .
    "    <errormessage></errormessage>\n" .
    "    <type>"            . $activityEntry['type'] . "</type>\n" .
    "    <typedescription>" . htmlspecialchars((string) $activityEntry['typeDescription'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</typedescription>\n" .
    "    <notes>"           . htmlspecialchars((string) $activityEntry['notes'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</notes>\n" .
    "    <regarding>"       . htmlspecialchars((string) $activityEntry['regarding'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</regarding>\n" .
    "    <date>"            . htmlspecialchars((string) $activityEntry['dateCreated'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</date>\n" .
    "</data>\n"
);

?>
