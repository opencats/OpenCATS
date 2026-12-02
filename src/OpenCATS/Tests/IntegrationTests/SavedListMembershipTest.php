<?php
namespace OpenCATS\Tests\IntegrationTests;

use DatabaseConnection;
use SavedLists;

class SavedListMembershipTest extends DatabaseTestCase
{
    public function testValidMembershipsAndRejectedBatches(): void
    {
        include_once(LEGACY_ROOT . '/lib/SavedLists.php');

        $session = new class {
            public $accessLevel = ACCESS_LEVEL_EDIT;

            public function getAccessLevel($permission)
            {
                return $this->accessLevel;
            }

            public function isLoggedIn()
            {
                return false;
            }
        };

        $previousSession = $_SESSION['CATS'] ?? null;
        $_SESSION['CATS'] = $session;
        try
        {
            $db = DatabaseConnection::getInstance();
            $db->query("INSERT INTO candidate (candidate_id, first_name, last_name, is_admin_hidden)
                        VALUES (9101, 'Test', 'Candidate', 0), (9102, 'Hidden', 'Candidate', 1)");
            $db->query("INSERT INTO company (company_id, name) VALUES (9101, 'Test Company')");
            $db->query("INSERT INTO contact (contact_id, first_name, last_name, company_id, company_department_id)
                        VALUES (9101, 'Test', 'Contact', 9101, 0)");
            $db->query("INSERT INTO joborder (joborder_id, title, is_admin_hidden)
                        VALUES (9101, 'Test Job', 0), (9102, 'Hidden Job', 1)");
            $db->query("INSERT INTO saved_list (saved_list_id, data_item_type, is_dynamic)
                        VALUES (9301, 100, 0), (9302, 200, 0), (9303, 300, 0),
                               (9304, 400, 0), (9305, 100, 1), (9306, 100, 0)");

            $lists = new SavedLists();
            $this->assertFalse($lists->addEntryMany(array(9301, 9399), DATA_ITEM_CANDIDATE, array(9101)));
            $this->assertFalse($lists->addEntryMany(array(9301, 9305), DATA_ITEM_CANDIDATE, array(9101)));
            $this->assertFalse($lists->addEntryMany(array(9301, 9302), DATA_ITEM_CANDIDATE, array(9101)));
            $this->assertFalse($lists->addEntryMany(9301, DATA_ITEM_CANDIDATE, array(9101, 9199)));
            $this->assertFalse($lists->addEntryMany(9301, DATA_ITEM_CANDIDATE, array(9101, 'bad')));
            $this->assertFalse($lists->addEntryMany(9301, DATA_ITEM_CANDIDATE, array(9101, 9102)));
            $this->assertFalse($lists->addEntryMany(9304, DATA_ITEM_JOBORDER, array(9101, 9102)));
            $this->assertFalse($lists->addEntryMany(9301, DATA_ITEM_CANDIDATE, array(0)));
            $this->assertFalse($lists->addEntryMany(9301, DATA_ITEM_CANDIDATE, array('2147483648')));

            foreach (array(DATA_ITEM_COMPANY, DATA_ITEM_CONTACT, DATA_ITEM_JOBORDER) as $type)
            {
                $this->assertFalse($lists->addEntryMany(9301, $type, array(9101)));
            }

            $session->accessLevel = ACCESS_LEVEL_READ;
            $this->assertFalse($lists->addEntryMany(9301, DATA_ITEM_CANDIDATE, array(9101)));
            $this->assertSame(array(), $db->getAllAssoc('SELECT * FROM saved_list_entry'));
            $this->assertSame(array(), $db->getAllAssoc('SELECT * FROM saved_list WHERE number_entries <> 0 OR date_modified IS NOT NULL'));

            $session->accessLevel = ACCESS_LEVEL_EDIT;
            $this->assertTrue($lists->addEntryMany(array(9301, 9306), DATA_ITEM_CANDIDATE, array(9101)));
            $this->assertTrue($lists->addEntryMany(9302, DATA_ITEM_COMPANY, array(9101)));
            $this->assertTrue($lists->addEntryMany(9303, DATA_ITEM_CONTACT, array(9101)));
            $this->assertTrue($lists->addEntryMany(9304, DATA_ITEM_JOBORDER, array(9101)));
            $this->assertTrue($lists->addEntryMany(9301, DATA_ITEM_CANDIDATE, array(9101, '09101')));
            $this->assertCount(5, $db->getAllAssoc('SELECT * FROM saved_list_entry'));

            $lists->removeEntryMany(9301, DATA_ITEM_COMPANY, array(9101));
            $this->assertCount(5, $db->getAllAssoc('SELECT * FROM saved_list_entry'));
            $lists->removeEntryMany(9301, DATA_ITEM_CANDIDATE, array(9101));
            $this->assertCount(4, $db->getAllAssoc('SELECT * FROM saved_list_entry'));
            $this->assertSame(0, (int) $lists->get(9301)['numberEntries']);
            $this->assertSame(1, (int) $lists->get(9306)['numberEntries']);
        }
        finally
        {
            if ($previousSession === null)
            {
                unset($_SESSION['CATS']);
            }
            else
            {
                $_SESSION['CATS'] = $previousSession;
            }
        }
    }
}
