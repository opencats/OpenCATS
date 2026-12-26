<?php
namespace OpenCATS\Tests\IntegrationTests;

use DatabaseConnection;
use Export;

class ExportTest extends DatabaseTestCase
{
    public function testExportsEverySearchableDataItemType(): void
    {
        include_once(LEGACY_ROOT . '/lib/Export.php');

        $session = new class {
            public $accessLevel = ACCESS_LEVEL_SA;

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
            $db->query("INSERT INTO candidate (candidate_id, first_name, last_name)
                        VALUES (9101, 'Ann', 'Able'), (9102, 'Bob', 'Baker')");
            $db->query("INSERT INTO company (company_id, name, city)
                        VALUES (9101, 'Acme', 'Leeds'), (9102, 'Bolt', 'York')");
            $db->query("INSERT INTO contact (contact_id, first_name, last_name, company_id, company_department_id)
                        VALUES (9101, 'Cat', 'Cole', 9101, 0), (9102, 'Dan', 'Dale', 9102, 0)");
            $db->query("INSERT INTO joborder (joborder_id, title, company_id, is_admin_hidden)
                        VALUES (9101, 'Welder', 9101, 0), (9102, 'Baker', 9102, 0), (9103, 'Secret', 9101, 1)");

            $this->assertSame(
                array('candidateID,lastName,firstName,phoneHome,phoneCell,email1,keySkills', '"9101","Able","Ann","","","",""'),
                $this->export(DATA_ITEM_CANDIDATE, array(9101))
            );
            $this->assertSame(
                array('companyID,name,phone1,city,state,url,keyTechnologies', '"9101","Acme","","Leeds","","",""'),
                $this->export(DATA_ITEM_COMPANY, array(9101))
            );
            $this->assertSame(
                array('contactID,lastName,firstName,title,companyName,phoneWork,phoneCell,email1', '"9101","Cole","Cat","","Acme","","",""'),
                $this->export(DATA_ITEM_CONTACT, array(9101))
            );
            $this->assertSame(
                array('jobOrderID,jobID,title,companyName,type,status,city,state', '"9101","","Welder","Acme","C","Active","",""'),
                $this->export(DATA_ITEM_JOBORDER, array(9101))
            );

            /* The schema ships with one default company. */
            $this->assertCount(4, $this->export(DATA_ITEM_COMPANY, array()));
            $this->assertCount(3, $this->export(DATA_ITEM_CONTACT, array()));
            $this->assertCount(4, $this->export(DATA_ITEM_JOBORDER, array()));

            $session->accessLevel = ACCESS_LEVEL_EDIT;
            $this->assertCount(3, $this->export(DATA_ITEM_JOBORDER, array()));
            $this->assertCount(2, $this->export(DATA_ITEM_JOBORDER, array(9101, 9103)));
        }
        finally
        {
            $_SESSION['CATS'] = $previousSession;
        }
    }

    private function export($dataItemType, $IDs): array
    {
        $output = (new Export($dataItemType, $IDs, ','))->getFormattedOutput();

        return explode("\r\n", rtrim((string) $output));
    }
}
