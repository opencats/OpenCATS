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

if ($_SESSION['CATS']->getAccessLevel('companies.show') < ACCESS_LEVEL_READ)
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

/* Get an array of the company's location data. */
$companies = new Companies();

$locationArray = $companies->getLocationArray($companyID);
if (empty($locationArray))
{
    $interface->outputXMLErrorPage(-2, 'No location data.');
    die();
}

/* Get departments. */
$departmentsRS = $companies->getDepartments($companyID);
$departmentsString = ListEditor::getStringFromList($departmentsRS, 'name');

/* Send back the XML data. */
$interface->outputXMLPage(
    "<data>\n" .
    "    <errorcode>0</errorcode>\n" .
    "    <errormessage></errormessage>\n" .
    "    <address>"     . htmlspecialchars((string) $locationArray['address'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</address>\n" .
    "    <city>"        . htmlspecialchars((string) $locationArray['city'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</city>\n" .
    "    <state>"       . htmlspecialchars((string) $locationArray['state'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</state>\n" .
    "    <zip>"         . htmlspecialchars((string) $locationArray['zip'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</zip>\n" .
    "    <country>"     . htmlspecialchars((string) $locationArray['country'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</country>\n" .
    "    <departments>" . htmlspecialchars((string) $departmentsString, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</departments>\n" .
    "</data>\n"
);

?>
