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

$interface = new SecureAJAXInterface();

if ($_SESSION['CATS']->getAccessLevel('candidates.show') < ACCESS_LEVEL_READ)
{
    $interface->outputXMLErrorPage(-1, ERROR_NO_PERMISSION);
    die();
}

include_once(LEGACY_ROOT . '/lib/CandidateAuthorization.php');

    if (!isset($_REQUEST['phone']))
    {
        die ('Invalid E-Mail address.');
    }
    
    $phone = $_REQUEST['phone'];

    $candidates = new Candidates();
    
    $output = "<data>\n";
    
    $candidateID = $candidates->getIDByPhone($phone);
    
    if ($candidateID == -1 || !CandidateAuthorization::canAccessCandidate($candidateID, $candidateRS))
    {
        $output .=
            "    <candidate>\n" .
            "        <id>-1</id>\n" .
            "    </candidate>\n";        
    }
    else
    {
        $output .=
            "    <candidate>\n" .
            "        <id>"         . $candidateID . "</id>\n" .
            "        <name>"         . htmlspecialchars((string) $candidateRS['candidateFullName'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, AJAX_ENCODING) . "</name>\n" .
            "    </candidate>\n";
    }
    $output .=
        "</data>\n";
    
    /* Send back the XML data. */
    $interface->outputXMLPage($output);
  
?>


