<?php
namespace OpenCATS\Tests\IntegrationTests;

use CommonErrors;
use DatabaseConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

class CommonErrorsLogTest extends DatabaseTestCase
{
    public static function exceptionsTables(): array
    {
        return array(
            'required legacy column' => array('`1` VARCHAR(22) NOT NULL, backtrace TEXT NOT NULL', false),
            'short legacy backtrace' => array('backtrace VARCHAR(5) NOT NULL', false),
            'compatible schema' => array('backtrace TEXT NOT NULL', true)
        );
    }

    #[DataProvider('exceptionsTables')]
    public function testLoggingFailureDoesNotThrow($columns, $isLogged): void
    {
        include_once(LEGACY_ROOT . '/lib/CommonErrors.php');

        $server = $_SERVER;
        $errorLog = ini_set('error_log', '/dev/null');
        $db = DatabaseConnection::getInstance();
        $db->query(
            'CREATE TABLE exceptions (user_id INT, title VARCHAR(255), message VARCHAR(255),
             access_level INT, script VARCHAR(255), domain VARCHAR(255), request VARCHAR(255),
             date DATE, ' . $columns . ')'
        );
        try
        {
            $_SERVER['SERVER_NAME'] = 'localhost';
            $_SERVER['QUERY_STRING'] = 'm=companies';

            $saveLog = new ReflectionMethod(CommonErrors::class, 'saveLog');
            $this->assertSame($isLogged, $saveLog->invoke(null, 1, ACCESS_LEVEL_SA, 'File Error', 'Bad extension'));
            $this->assertCount($isLogged ? 1 : 0, $db->getAllAssoc('SELECT title FROM exceptions'));
        }
        finally
        {
            $_SERVER = $server;
            ini_set('error_log', $errorLog);
        }
    }

    public function testFallbackDiagnosticOmitsRequestValues(): void
    {
        include_once(LEGACY_ROOT . '/lib/CommonErrors.php');

        $server = $_SERVER;
        $logFile = tempnam(sys_get_temp_dir(), 'log');
        $errorLog = ini_set('error_log', $logFile);
        DatabaseConnection::getInstance()->query(
            'CREATE TABLE exceptions (user_id INT, title VARCHAR(255), message VARCHAR(255),
             access_level INT, script VARCHAR(255), domain VARCHAR(255), request INT,
             date DATE, backtrace TEXT)'
        );
        try
        {
            $_SERVER['SERVER_NAME'] = 'localhost';
            $_SERVER['QUERY_STRING'] = 'email=private@example.com';

            $saveLog = new ReflectionMethod(CommonErrors::class, 'saveLog');
            $this->assertFalse($saveLog->invoke(null, 1, ACCESS_LEVEL_SA, 'File Error', 'Bad extension'));
            /* 1366: incorrect value for column; its message repeats the value. */
            $this->assertStringEndsWith(
                "Unable to log exception: database error 1366\n",
                file_get_contents($logFile)
            );
            $this->assertStringNotContainsString('private@example.com', file_get_contents($logFile));
        }
        finally
        {
            $_SERVER = $server;
            ini_set('error_log', $errorLog);
            unlink($logFile);
        }
    }
}
