<?php
// CLI only. Dispatch terminating controllers against DatabaseTestCase's disposable database.
if (PHP_SAPI !== 'cli') exit(1);
$request = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
define('DATABASE_HOST', 'integrationtestdb');
define('DATABASE_NAME', 'cats_integrationtest');
@include_once './config.php';
require_once './constants.php';
require_once './lib/DatabaseConnection.php';
require_once './lib/Session.php';

class ACL_SETUP
{
    public static $ACCESS_LEVEL_MAP = array();
}
ACL_SETUP::$ACCESS_LEVEL_MAP = array('' => $request['acl']);
$_SERVER += array('HTTP_HOST' => 'example.test', 'SERVER_NAME' => 'example.test',
    'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'PHPUnit', 'QUERY_STRING' => '',
    'REQUEST_URI' => '/index.php', 'SERVER_PORT' => 80);
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = '/index.php';
session_name(CATS_SESSION_NAME);
session_start();
$session = new CATSSession();
foreach (array('_isLoggedIn' => $request['loggedIn'], '_userID' => 9100, '_siteCompanyID' => 9101,
    '_timeZoneOffset' => $request['timeZoneOffset'] ?? 0,
    '_accessLevel' => ACCESS_LEVEL_DELETE, '_realAccessLevel' => ACCESS_LEVEL_DELETE) as $name => $value)
{
    (new ReflectionProperty(CATSSession::class, $name))->setValue($session, $value);
}
$_SESSION['CATS'] = $session;
register_shutdown_function(function () {
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
});
if ($request['stage'] !== null)
{
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = $_REQUEST = ['m' => 'candidates', 'a' => 'add', 'attachmentID' => $request['stage']];
    ob_start();
    require './index.php';
    $form = ob_get_clean();
    if (!preg_match('/name="attachmentToken" value="([a-f0-9]+)"/', $form, $matches))
    {
        throw new RuntimeException('Missing attachment token');
    }
    $request['post']['attachmentToken'] = $matches[1];
}
$_GET = $request['get'];
$_POST = $request['post'];
if (isset($_POST['fixtureBatch']))
{
    $_POST['candidateIDArrayStored'] = (string) $session->storeData($_POST['fixtureBatch']);
    unset($_POST['fixtureBatch']);
}
if ($_POST)
{
    $_POST += array('postback' => 'postback', 'csrfToken' => $session->getCSRFToken());
}
$_REQUEST = $_POST + $_GET;
$_SERVER['REQUEST_METHOD'] = $_POST ? 'POST' : 'GET';
// Let the real dispatcher/endpoint reopen the existing session as on a new request.
session_write_close();
unset($_SESSION);
if (isset($_GET['f']) && !$request['router'])
{
    if (!in_array($_GET['f'], array('getCompanyNames', 'getCompanyLocation', 'getCompanyLocationAndDepartments',
        'getCompanyContacts', 'getCandidateIdByPhone', 'getCandidateIdByEmail', 'editActivity', 'deleteActivity'), true))
    {
        throw new InvalidArgumentException();
    }
    require './ajax/' . $_GET['f'] . '.php';
}
else
{
    require isset($_GET['f']) ? './ajax.php' : './index.php';
}
