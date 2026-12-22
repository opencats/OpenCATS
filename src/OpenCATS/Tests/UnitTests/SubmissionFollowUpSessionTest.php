<?php

use PHPUnit\Framework\TestCase;

/** Native files-session persistence without application or database access. */
class SubmissionFollowUpSessionTest extends TestCase
{
    public function testClaimSurvivesInterruptionAndCompetingRequests(): void
    {
        $directory = sys_get_temp_dir() . '/cats-followup-session-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $id = bin2hex(random_bytes(16));
        $reference = bin2hex(random_bytes(32));
        $code = <<<'CODE'
define('LEGACY_ROOT', '.');
require 'constants.php';
require 'lib/Session.php';
require 'lib/DatabaseConnection.php';
require 'lib/SubmissionFollowUp.php';
// The replay recovery read has no database in this isolated session fixture.
$db = new class extends DatabaseConnection {
    public $available = false;
    public function __construct() {}
    public function query($query, $ignoreErrors = false) { return $this->available; }
    public function makeQueryInteger($value) { return (int) $value; }
    public function getAllAssoc($query = null) { return array(array('candidateJobOrderID' => 9, 'oldStatusID' => 100)); }
    public function getAssoc($query = null) { return array(); }
};
(new ReflectionProperty(DatabaseConnection::class, '_instance'))->setValue(null, $db);
session_save_path($argv[1]);
session_id($argv[2]);
session_start();
$ref = $argv[3];
if ($argv[4] === 'seed')
{
    $session = (new ReflectionClass(CATSSession::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(CATSSession::class, '_userID'))->setValue($session, 1);
    (new ReflectionProperty(CATSSession::class, '_isLoggedIn'))->setValue($session, true);
    (new ReflectionProperty(CATSSession::class, '_accessLevel'))->setValue($session, ACCESS_LEVEL_SA);
    (new ReflectionProperty(CATSSession::class, '_realAccessLevel'))->setValue($session, ACCESS_LEVEL_SA);
    $_SESSION['CATS'] = $session;
    $session->storeValueByName('csrfToken', 'fixture-token');
    $base = array('state' => 'ready', 'expires' => time() + 60, 'user' => 1);
    $session->storeValueByName('submissionFollowUpForms', array(
        $ref => $base + array('kind' => 'task'),
        str_repeat('a', 64) => $base + array('kind' => 'source', 'candidateID' => 7, 'jobMode' => false,
            'observations' => array(1 => array('rows' => array(1)), 2 => array('rows' => array(2)))),
        str_repeat('b', 64) => $base + array('kind' => 'source', 'candidateID' => 7, 'jobMode' => true,
            'observations' => array(2 => array('rows' => array(2)))),
        str_repeat('c', 64) => array_replace($base, array('kind' => 'task', 'state' => 'consumed',
            'event' => array('parentType' => DATA_ITEM_CANDIDATE, 'candidateID' => 7, 'jobOrderID' => 2),
            'result' => array('saved' => true, 'taskIDs' => array(42))))));
    session_write_close();
    echo 'seeded';
}
elseif ($argv[4] === 'requirement')
{
    $reference = SubmissionFollowUp::requirementOffer(array('requirementID'=>12, 'revision'=>2));
    $first = SubmissionFollowUp::presentRequirement($reference);
    $second = SubmissionFollowUp::presentRequirement($reference);
    $older = SubmissionFollowUp::reviewRequirementChoices($reference, array());
    $newer = SubmissionFollowUp::reviewRequirementChoices($reference, array(array('taskID'=>8)));
    $latest = SubmissionFollowUp::reviewRequirementChoices($reference, array());
    $entry = SubmissionFollowUp::get($reference, 'requirement');
    $reviewed = SubmissionFollowUp::reviewedRequirementChoices($entry, $older);
    $otherReviewed = SubmissionFollowUp::reviewedRequirementChoices($entry, $newer);
    $lastReviewed = SubmissionFollowUp::reviewedRequirementChoices($entry, $latest);
    $claim = SubmissionFollowUp::claim($reference, 'requirement', array('reviewedTasks'=>$reviewed));
    $replay = SubmissionFollowUp::claim($reference, 'requirement');
    SubmissionFollowUp::finish($reference, 'requirement', array('saved'=>true,'taskIDs'=>array(9)));
    $receipt = SubmissionFollowUp::presentRequirement($reference);
    echo json_encode(array($first['event']['requirementID'], $second, $claim['binding']['reviewedTasks'], $otherReviewed, $lastReviewed,
        !empty($claim['newClaim']), empty($replay['newClaim']), $receipt['result']));
    session_write_close();
}
elseif (in_array($argv[4], array('result', 'result-missing', 'result-wrong-parent'), true))
{
    require_once 'lib/Template.php';
    require_once 'lib/CATSUtility.php';
    $_GET['submissionResult'] = str_repeat($argv[4] === 'result-missing' ? 'd' : 'c', 64);
    $submissionParentType = DATA_ITEM_CANDIDATE;
    $submissionParentID = $argv[4] === 'result-wrong-parent' ? 8 : 7;
    include 'modules/tasks/SubmissionResult.tpl';
    session_write_close();
}
elseif (strpos($argv[4], 'failed-') === 0)
{
    $jobMode = str_ends_with($argv[4], '-job');
    if (strpos($argv[4], 'failed-issue-') === 0)
    {
        $db->available = true;
        $normalSession = $_SESSION['CATS'];
        $failingSession = new class extends CATSSession {
            public function __construct() {}
            public function storeValueByName($name, $value) { throw new RuntimeException('Fixture issuance failure'); }
        };
        (new ReflectionProperty(CATSSession::class, '_userID'))->setValue($failingSession, 1);
        (new ReflectionProperty(CATSSession::class, '_isLoggedIn'))->setValue($failingSession, true);
        $_SESSION['CATS'] = $failingSession;
    }
    echo SubmissionFollowUp::sourceForm(7, array(array('jobOrderID' => 2, 'statusID' => 100)), $jobMode) === '' ? 'unprepared;' : 'unexpected;';
    if (isset($normalSession)) $_SESSION['CATS'] = $normalSession;
    try
    {
        SubmissionFollowUp::claimSource(array('submissionForm' => '', 'candidateID' => '7', 'regardingID' => '2', 'statusID' => '400'), $jobMode);
        echo 'unexpected';
    }
    catch (RuntimeException $e) { echo $e->getMessage(); }
    // Old custom forms without the marker remain on the native legacy path.
    echo SubmissionFollowUp::claimSource(array(), $jobMode) === null ? ';legacy' : ';unexpected';
    session_write_close();
}
elseif ($argv[4] === 'candidate' || $argv[4] === 'job')
{
    $jobMode = $argv[4] === 'job';
    $form = str_repeat($jobMode ? 'b' : 'a', 64);
    try
    {
        $claim = SubmissionFollowUp::claimSource(array('submissionForm' => $form, 'csrfToken' => 'fixture-token',
            'candidateID' => '7', 'regardingID' => '2', 'statusID' => '400'), $jobMode);
        SubmissionFollowUp::finish($form, 'source', array('recorded' => false));
        echo json_encode($claim['expected']);
    }
    catch (RuntimeException $e) { echo $e->getMessage(); }
    session_write_close();
}
else
{
    $entry = SubmissionFollowUp::claim($ref, 'task');
    // Simulate interruption after the pre-write claim, without a result receipt.
    echo empty($entry['newClaim']) ? $entry['state'] : 'winner';
    session_write_close();
}
CODE;
        $start = static function ($mode) use ($directory, $id, $reference, $code) {
            $pipes = array();
            $process = proc_open(array(PHP_BINARY, '-d', 'session.save_handler=files', '-d', 'session.use_cookies=0',
                '-d', 'session.cache_limiter=', '-r', $code, $directory, $id, $reference, $mode),
                array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
            self::assertIsResource($process);
            fclose($pipes[0]);
            return array($process, $pipes);
        };
        $read = static function ($worker) {
            [$process, $pipes] = $worker;
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $errors);
            return $output;
        };
        try
        {
            self::assertSame('seeded', $read($start('seed')));
            $first = $start('claim');
            $second = $start('claim');
            $outcomes = array($read($first), $read($second));
            sort($outcomes);
            self::assertSame(array('claimed', 'winner'), $outcomes);
            self::assertSame('claimed', $read($start('claim')));
            foreach (array('failed-candidate', 'failed-job', 'failed-issue-candidate', 'failed-issue-job') as $origin)
                self::assertSame('unprepared;We could not prepare this status form. Reopen it before saving.;legacy', $read($start($origin)));
            foreach (array('candidate', 'job') as $origin)
            {
                self::assertSame('{"rows":[2]}', $read($start($origin)));
                self::assertStringContainsString('Review the current status', $read($start($origin)));
            }
            self::assertSame('[12,null,[],[8],[],true,true,{"saved":true,"taskIDs":[9]}]', $read($start('requirement')));
            $receipt = $read($start('result'));
            self::assertStringContainsString('Task saved.', $receipt);
            self::assertStringContainsString('All Accessible Tasks', $receipt);
            self::assertStringNotContainsString('taskID=42', $receipt);
            foreach (array('result-missing', 'result-wrong-parent') as $mode)
            {
                $neutral = $read($start($mode));
                self::assertStringNotContainsString('Task saved.', $neutral);
                self::assertStringContainsString('Check the Tasks', $neutral);
            }
        }
        finally
        {
            foreach (glob($directory . '/sess_*') as $file) unlink($file);
            rmdir($directory);
        }
    }
}
