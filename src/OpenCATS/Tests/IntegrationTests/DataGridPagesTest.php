<?php
namespace OpenCATS\Tests\IntegrationTests;

use PHPUnit\Framework\Attributes\DataProvider;

class DataGridPagesTest extends DatabaseTestCase
{
    public static function dataGridPages(): array
    {
        return array(
            'home' => array(array('m' => 'home')),
            'activities' => array(array('m' => 'activity')),
            'candidates' => array(array('m' => 'candidates')),
            'companies' => array(array('m' => 'companies')),
            'contacts' => array(array('m' => 'contacts')),
            'job orders' => array(array('m' => 'joborders')),
            'lists' => array(array('m' => 'lists')),
            'candidate list' => array(array('m' => 'lists', 'a' => 'showList', 'savedListID' => '9101')),
            'company list' => array(array('m' => 'lists', 'a' => 'showList', 'savedListID' => '9102')),
            'contact list' => array(array('m' => 'lists', 'a' => 'showList', 'savedListID' => '9103')),
            'job order list' => array(array('m' => 'lists', 'a' => 'showList', 'savedListID' => '9104'))
        );
    }

    #[DataProvider('dataGridPages')]
    public function testPageRendersItsGridWithoutPHPMessages(array $get): void
    {
        global $mySQLConnection;
        require_once LEGACY_ROOT . '/lib/SchemaMigrationStatus.php';
        $mySQLConnection->query('UPDATE module_schema SET version = '
            . \SchemaMigrationStatus::getLatestInstallSchemaVersion() . " WHERE name = 'install'");
        $mySQLConnection->query("INSERT INTO user (user_id, user_name, access_level) VALUES (9100, 'synthetic', 300)");
        $mySQLConnection->query("INSERT INTO saved_list (saved_list_id, description, data_item_type, created_by)
            VALUES (9101, 'Candidates', 100, 9100), (9102, 'Companies', 200, 9100),
                   (9103, 'Contacts', 300, 9100), (9104, 'Job Orders', 400, 9100)");
        $mySQLConnection->query("INSERT INTO saved_list_entry (saved_list_id, data_item_type, data_item_id)
            VALUES (9101, 100, 9101), (9102, 200, 9101), (9103, 300, 9101), (9104, 400, 9101)");
        $mySQLConnection->query("INSERT INTO candidate (candidate_id, first_name, last_name) VALUES (9101, 'Ann', 'Able')");
        $mySQLConnection->query("INSERT INTO company (company_id, name) VALUES (9101, 'Acme')");
        $mySQLConnection->query("INSERT INTO contact (contact_id, first_name, last_name, company_id, company_department_id)
            VALUES (9101, 'Cat', 'Cole', 9101, 0)");
        $mySQLConnection->query("INSERT INTO joborder (joborder_id, title, company_id, status) VALUES (9101, 'Welder', 9101, 'Active')");
        $mySQLConnection->query("INSERT INTO activity (data_item_type, data_item_id, type, date_occurred, entered_by)
            VALUES (100, 9101, 100, NOW(), 9100)");

        $process = proc_open(
            array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting=-1',
                __DIR__ . '/../Support/runSecurityRequest.php'),
            array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')),
            $pipes
        );
        fwrite($pipes[0], json_encode(array('get' => $get, 'post' => array(), 'acl' => array(),
            'loggedIn' => true, 'router' => false, 'stage' => null), JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $errors);
        self::assertSame('', $errors);
        self::assertStringContainsString('id="OverflowDiv', $body, substr(strip_tags($body), -600));
    }
}
