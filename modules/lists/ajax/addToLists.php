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

include_once(dirname(__DIR__, 3) . '/ajax/bootstrap.php');

include_once(LEGACY_ROOT . '/lib/SavedLists.php');

$interface = new SecureAJAXInterface();

if ($_SERVER['REQUEST_METHOD'] !== 'POST')
{
    $interface->outputXMLErrorPage(-1, 'Invalid request.');
    die();
}

if ($_SESSION['CATS']->getAccessLevel('lists') < ACCESS_LEVEL_EDIT)
{
    $interface->outputXMLErrorPage(-1, ERROR_NO_PERMISSION);
    die();
}

if (!is_string($_POST['listsToAdd'] ?? null))
{
    $interface->outputXMLErrorPage(-1, 'Invalid listsToAdd.');
    die();
}

if (!is_string($_POST['itemsToAdd'] ?? null))
{
    $interface->outputXMLErrorPage(-1, 'Invalid itemsToAdd.');
    die();
}

if (!is_string($_POST['dataItemType'] ?? null) || !ctype_digit($_POST['dataItemType']))
{
    $interface->outputXMLErrorPage(-1, 'Invalid saved list type.');
    die();
}

$listsToAdd = explode(',', trim($_POST['listsToAdd'], ','));
$itemsToAdd = explode(',', trim($_POST['itemsToAdd'], ','));

$savedLists = new SavedLists();
if (!$savedLists->addEntryMany($listsToAdd, $_POST['dataItemType'], $itemsToAdd))
{
    $interface->outputXMLErrorPage(-1, 'Invalid or inaccessible saved list or record.');
    die();
}

$interface->outputXMLPage(
    "<data>\n" .
    "    <errorcode>0</errorcode>\n" .
    "    <errormessage></errormessage>\n" .
    "    <response>success</response>\n" .
    "</data>\n"
);

?>
