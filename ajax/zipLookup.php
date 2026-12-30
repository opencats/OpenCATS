<?php
/*
 * OpenCATS
 * AJAX Street/City/State lookup via Zip Interface
 */
include_once(__DIR__ . '/bootstrap.php');

include_once(LEGACY_ROOT . '/lib/ZipLookup.php');
include_once(LEGACY_ROOT . '/lib/StringUtility.php');

$interface = new AJAXInterface();

if (!isset($_REQUEST['zip']))
{
    $interface->outputXMLErrorPage(-1, 'Invalid zip code.');
    die();
}

$zip = $_REQUEST['zip'];
$country = isset($_REQUEST['country']) ? $_REQUEST['country'] : '';

$zipLookup = new ZipLookup();

$searchableZip = $zipLookup->makeSearchableUSZip($zip);

$data = $zipLookup->getCityStateByZip($searchableZip, $country);

$street = htmlspecialchars($data[1], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING);
$city = htmlspecialchars($data[2], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING);
$state = htmlspecialchars($data[3], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING);

/* Send back the XML data. */
$interface->outputXMLPage(
    "<data>\n" .
    "    <errorcode>0</errorcode>\n" .
    "    <errormessage></errormessage>\n" .
    "    <address>" . $street. "</address>\n" .
    "    <city>"    . $city  . "</city>\n" .
    "    <state>"   . $state . "</state>\n" .
    "</data>\n"
);
?>
