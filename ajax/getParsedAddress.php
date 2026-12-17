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

include_once(LEGACY_ROOT . '/lib/StringUtility.php');
include_once(LEGACY_ROOT . '/lib/AddressParser.php');
include_once(LEGACY_ROOT . '/lib/ResultSetUtility.php');


$interface = new AJAXInterface();

if (!is_string($_REQUEST['mode'] ?? null))
{
    $interface->outputXMLErrorPage(-1, 'Invalid parsing mode.');
    die();
}

if (!is_string($_REQUEST['addressBlock'] ?? null))
{
    $interface->outputXMLErrorPage(-1, 'Invalid address block.');
    die();
}

/* Figure out what phone number type we are supposed to recognize a solitary
 * phone number as.
 */
switch ($_REQUEST['mode'])
{
    case 'contact':
        $mode = ADDRESSPARSER_MODE_CONTACT;
        break;

    case 'company':
        $mode = ADDRESSPARSER_MODE_COMPANY;
        break;

    default:
    case 'person':
        $mode = ADDRESSPARSER_MODE_PERSON;
        break;
}

/* Instantiate a new AddressParser */
$addressParser = new AddressParser();

/* Feed the AddressParser a the address block from POST data and parse
 * the address.
 */
$addressBlock = $_REQUEST['addressBlock'];
$addressParser->parse($addressBlock, $mode);

/* Get the parsed address as an associative array. */
$parsedAddressArray = $addressParser->getAddressArray();
$phoneNumbers = $parsedAddressArray['phoneNumbers'];

/* Fetch individual phone numbers. */
$homePhoneRow = ResultSetUtility::findRowByColumnValue(
    $phoneNumbers, 'type', 'home'
);
$workPhoneRow = ResultSetUtility::findRowByColumnValue(
    $phoneNumbers, 'type', 'work'
);
$cellPhoneRow = ResultSetUtility::findRowByColumnValue(
    $phoneNumbers, 'type', 'cell'
);
$faxRow = ResultSetUtility::findRowByColumnValue(
    $phoneNumbers, 'type', 'fax'
);

if ($homePhoneRow !== false)
{
    $homePhone = $phoneNumbers[$homePhoneRow]['number'];
}
else
{
    $homePhone = '';
}

if ($cellPhoneRow !== false)
{
    $cellPhone = $phoneNumbers[$cellPhoneRow]['number'];
}
else
{
    $cellPhone = '';
}

if ($workPhoneRow !== false)
{
    $workPhone = $phoneNumbers[$workPhoneRow]['number'];
}
else
{
    $workPhone = '';
}

if ($faxRow !== false)
{
    $fax = $phoneNumbers[$faxRow]['number'];
}
else
{
    $fax = '';
}

/* Send back the XML data. */
$interface->outputXMLPage(
    "<data>\n" .
    "    <errorcode>0</errorcode>\n" .
    "    <errormessage></errormessage>\n" .
    "    <company>". htmlspecialchars((string) $parsedAddressArray['company'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) ."</company>\n" .
    "    <name>\n" .
    "        <first>"  . htmlspecialchars((string) $parsedAddressArray['firstName'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING)  . "</first>\n" .
    "        <middle>" . htmlspecialchars((string) $parsedAddressArray['middleName'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</middle>\n" .
    "        <last>"   . htmlspecialchars((string) $parsedAddressArray['lastName'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING)   . "</last>\n" .
    "    </name>\n" .
    "    <address>\n" .
    "        <line>" . htmlspecialchars((string) $parsedAddressArray['addressLineOne'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</line>\n" .
    "        <line>" . htmlspecialchars((string) $parsedAddressArray['addressLineTwo'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</line>\n" .
    "    </address>\n" .
    "    <city>"   . htmlspecialchars((string) $parsedAddressArray['city'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING)  . "</city>\n" .
    "    <state>"  . htmlspecialchars((string) $parsedAddressArray['state'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</state>\n" .
    "    <zip>"    . htmlspecialchars((string) $parsedAddressArray['zip'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING)   . "</zip>\n" .
    "    <email>"  . htmlspecialchars((string) $parsedAddressArray['email'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</email>\n" .
    "    <phonenumbers>\n" .
    "        <home>" . htmlspecialchars((string) $homePhone, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</home>\n" .
    "        <cell>" . htmlspecialchars((string) $cellPhone, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</cell>\n" .
    "        <work>" . htmlspecialchars((string) $workPhone, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</work>\n" .
    "        <fax>"  . htmlspecialchars((string) $fax, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING)       . "</fax>\n" .
    "    </phonenumbers>\n" .
    "</data>\n"
);

?>
