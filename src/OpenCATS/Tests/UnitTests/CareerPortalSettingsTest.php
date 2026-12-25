<?php

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class CareerPortalSettingsTest extends TestCase
{
    public function testSetDeletesThePreviousValueOfTheSetting()
    {
        require_once './constants.php';
        // DatabaseConnection::getInstance() reads this from config.php.
        define('OFFSET_GMT', 0);
        require_once './lib/DatabaseConnection.php';
        require_once './lib/CareerPortal.php';

        $queries = array();
        $db = $this->createStub(DatabaseConnection::class);
        $db->method('makeQueryString')->willReturnCallback(fn($value) => "'" . $value . "'");
        $db->method('query')->willReturnCallback(function ($sql) use (&$queries) {
            $queries[] = preg_replace('/\s+/', ' ', trim($sql));
            return true;
        });
        (new ReflectionProperty(DatabaseConnection::class, '_instance'))->setValue(null, $db);

        (new CareerPortalSettings())->set('enabled', '1');

        $this->assertSame(
            "DELETE FROM settings WHERE settings.setting = 'enabled' AND settings.settings_type = " . SETTINGS_CAREER_PORTAL,
            $queries[0]
        );
    }
}
