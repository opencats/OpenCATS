<?php
use PHPUnit\Framework\TestCase;

require_once './constants.php';
require_once './lib/DatabaseConnection.php';
require_once './lib/Session.php';
require_once './lib/Pipelines.php';

class PipelineTransactionTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SESSION['CATS']);
        (new ReflectionProperty(DatabaseConnection::class, '_instance'))->setValue(null, null);
    }

    public function testTransactionHelpersReportBeginAndCommitFailure(): void
    {
        $db = $this->getMockBuilder(DatabaseConnection::class)->disableOriginalConstructor()->onlyMethods(array('query'))->getMock();
        $fail = 'BEGIN';
        $db->expects(self::once())->method('query')->willReturnCallback(fn($sql) => $sql !== $fail);
        self::assertFalse($db->beginTransaction());
        self::assertFalse($db->commitTransaction());
        // A second fixture exercises real helper state after a failed COMMIT.
        $db = $this->getMockBuilder(DatabaseConnection::class)->disableOriginalConstructor()->onlyMethods(array('query'))->getMock();
        $db->expects(self::exactly(4))->method('query')->willReturnCallback(fn($sql) => $sql !== 'COMMIT');
        self::assertTrue($db->beginTransaction());
        self::assertFalse($db->commitTransaction());
        self::assertTrue($db->rollbackTransaction());
        self::assertTrue($db->beginTransaction());
        self::assertFalse($db->beginTransaction());
    }

    public function testDisabledNotificationDoesNotClaimSendingAfterCommit(): void
    {
        // Isolated process with disabled mail, fixture DB and no application configuration.
        $code = <<<'CODE'
define('LEGACY_ROOT', '.');
define('MAIL_MAILER', 0);
require 'constants.php';
require 'lib/DatabaseConnection.php';
require 'lib/Pipelines.php';
$db = new class extends DatabaseConnection {
    public $queries = array();
    public function __construct() {}
    public function query($sql, $ignoreErrors = false) { $this->queries[] = $sql; return true; }
    public function getAssoc($query = null) { return array('candidateJobOrderID' => 1, 'oldStatusID' => 100); }
    public function makeQueryInteger($value) { return (string) $value; }
    public function makeQueryStringOrNULL($value) { return "'" . $value . "'"; }
    public function getLastInsertID() { return 2; }
};
(new ReflectionProperty(DatabaseConnection::class, '_instance'))->setValue(null, $db);
$_SESSION['CATS'] = new class {
    public function getUserID() { return 1; }
    public function isLoggedIn() { return true; }
    public function getTimeZoneOffset() { return 0; }
    public function getDateFormat() { return DATE_FORMAT_MMDDYY; }
};
$result = (new Pipelines())->setStatus(1, 1, 400, 'unused@example.invalid', 'Must not be sent');
echo json_encode(array($result['changed'], $result['notification'], end($db->queries)));
CODE;
        $pipes = array();
        $process = proc_open(array(PHP_BINARY, '-r', $code),
            array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $result = json_decode(stream_get_contents($pipes[1]), true);
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        self::assertSame(array(true, 'skipped', 'COMMIT'), $result);
    }

    public function testPipelineCommitFailureRollsBackBeforeNotification(): void
    {
        $db = $this->getMockBuilder(DatabaseConnection::class)->disableOriginalConstructor()
            ->onlyMethods(array('query', 'getAssoc', 'makeQueryInteger', 'makeQueryStringOrNULL', 'getLastInsertID'))->getMock();
        $queries = array();
        $db->expects(self::exactly(6))->method('query')->willReturnCallback(function ($sql) use (&$queries) {
            $queries[] = $sql;
            return $sql !== 'COMMIT';
        });
        $db->method('getAssoc')->willReturnCallback(function ($sql) {
            self::assertStringContainsString('FOR UPDATE', $sql);
            return array('candidateJobOrderID' => 1, 'oldStatusID' => 100);
        });
        $db->method('makeQueryInteger')->willReturnCallback(fn($id) => (string) $id);
        $db->method('makeQueryStringOrNULL')->willReturnCallback(fn($value) => "'" . $value . "'");
        $db->method('getLastInsertID')->willReturn(2);
        (new ReflectionProperty(DatabaseConnection::class, '_instance'))->setValue(null, $db);
        $session = $this->createStub(CATSSession::class);
        $session->method('getUserID')->willReturn(1);
        $_SESSION['CATS'] = $session;
        try
        {
            (new Pipelines())->setStatus(1, 1, 400, 'unused@example.invalid', 'Must not be sent');
            self::fail('Commit failure must propagate');
        }
        catch (RuntimeException $e) { self::assertSame('Unable to commit pipeline status.', $e->getMessage()); }
        self::assertSame(array('COMMIT', 'ROLLBACK'), array_slice($queries, -2));
    }
}
