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

include_once(LEGACY_ROOT . '/lib/Companies.php');


$interface = new SecureAJAXInterface();

if ($_SESSION['CATS']->getAccessLevel('companies.show') < ACCESS_LEVEL_READ ||
    $_SESSION['CATS']->getAccessLevel('contacts.show') < ACCESS_LEVEL_READ)
{
    $interface->outputXMLErrorPage(-1, ERROR_NO_PERMISSION);
    die();
}

if (!$interface->isRequiredIDValid('companyID', false))
{
    $interface->outputXMLErrorPage(-1, 'Invalid company ID.');
    die();
}

$companyID = $_REQUEST['companyID'];

/* Get an array of the company's contacts data. */
$companies = new Companies();
$contactsArray = $companies->getContactsArray($companyID);

if (empty($contactsArray))
{
    $interface->outputXMLErrorPage(-2, 'No contacts data.');
    die();
}

$output =
    "<data>\n" .
    "    <errorcode>0</errorcode>\n" .
    "    <errormessage></errormessage>\n";

foreach ($contactsArray as $rowIndex => $row)
{
    $output .=
        "    <contact>\n" .
        "        <id>"        . $contactsArray[$rowIndex]['contactID'] . "</id>\n" .
        "        <firstname>" . htmlspecialchars((string) $contactsArray[$rowIndex]['firstName'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</firstname>\n" .
        "        <lastname>"  . htmlspecialchars((string) $contactsArray[$rowIndex]['lastName'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING)  . "</lastname>\n" .
        "    </contact>\n";
}

$output .=
    "</data>\n";

/* Send back the XML data. */
$interface->outputXMLPage($output);

?>
