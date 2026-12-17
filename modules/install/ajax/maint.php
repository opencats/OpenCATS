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

chdir(dirname(__DIR__, 3));

/* The locked HTTP endpoint is reserved for administrators. Local CLI
 * maintenance is run by a user with access to the OpenCATS checkout.
 */
if (PHP_SAPI !== 'cli' && file_exists(LEGACY_ROOT . '/INSTALL_BLOCK'))
{
    $interface = new SecureAJAXInterface();
    if ($_SESSION['CATS']->getAccessLevel(ACL::SECOBJ_ROOT) < ACCESS_LEVEL_SA)
    {
        die('No permission.');
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST')
{
    header('Content-Type: text/html; charset=UTF-8');

    $actionURL = htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8');

    echo '<!DOCTYPE html>',
         '<html><head><title>OpenCATS Maintenance</title></head><body>',
         '<p>This maintenance action must be triggered via POST.</p>',
         '<p>This page starts maintenance mode and related installer tasks.</p>',
         '<form method="post" action="', $actionURL, '">',
         '<input type="hidden" name="f" value="install:maint" />',
         '<input type="hidden" name="performMaintenence" value="yes" />',
         '<input type="hidden" name="csrfToken" value="',
         isset($interface) ? htmlspecialchars($_SESSION['CATS']->getCSRFToken(), ENT_QUOTES, 'UTF-8') : '',
         '" />',
         '<button type="submit">Run maintenance now</button>',
         '</form>',
         '</body></html>';
    die();
}

if (!isset($_POST['performMaintenence']))
{
    die('Invalid request.');
}

$maintPage = true;

include_once(LEGACY_ROOT . '/index.php');
