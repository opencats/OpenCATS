<?php
namespace OpenCATS\Tests\IntegrationTests;

use CATSSession;
use DataGrid;
use PHPUnit\Framework\Attributes\DataProvider;

class DataGridFilterTest extends DatabaseTestCase
{
    private $previousSession;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (array('Session', 'CATSUtility', 'TemplateUtility', 'DataGrid', 'Hooks', 'Candidates',
            'Companies', 'Contacts', 'JobOrders', 'ActivityEntries') as $library)
        {
            include_once(LEGACY_ROOT . '/lib/' . $library . '.php');
        }

        $session = new CATSSession();
        foreach (array('_isLoggedIn' => true, '_userID' => 1, '_accessLevel' => ACCESS_LEVEL_SA) as $name => $value)
        {
            (new \ReflectionProperty(CATSSession::class, $name))->setValue($session, $value);
        }
        $this->previousSession = $_SESSION['CATS'] ?? null;
        $_SESSION['CATS'] = $session;

        set_error_handler(function ($severity, $message, $file, $line) {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING | E_NOTICE);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        $_SESSION['CATS'] = $this->previousSession;
        parent::tearDown();
    }

    public static function dataGrids(): array
    {
        return array(
            array('activity:ActivityDataGrid'),
            array('candidates:candidatesListByViewDataGrid'),
            array('candidates:candidatesSavedListByViewDataGrid', 1),
            array('companies:CompaniesListByViewDataGrid'),
            array('companies:companiesSavedListByViewDataGrid', 1),
            array('contacts:ContactsListByViewDataGrid'),
            array('contacts:contactSavedListByViewDataGrid', 1),
            array('joborders:JobOrdersListByViewDataGrid'),
            array('joborders:joborderSavedListByViewDataGrid', 1),
            array('lists:ListsDataGrid'),
            array('home:ImportantPipelineDashboard'),
            array('home:CallsDataGrid')
        );
    }

    #[DataProvider('dataGrids')]
    public function testEveryFilterAndSortOfferedByTheGridIsValidSQL(string $identifier, int $savedListID = 0): void
    {
        $grid = $this->grid($identifier, array(), $savedListID);
        $columns = (new \ReflectionProperty($grid, '_classColumns'))->getValue($grid);

        $requests = array();
        foreach ($columns as $name => $column)
        {
            if (isset($column['filterDescription']))
            {
                $requests[$name . ' =='] = array('filter' => urlencode($name) . '==1');
            }
            else if (!isset($column['filterable']) || $column['filterable'])
            {
                foreach (str_split($column['filterTypes'] ?? '===~', 2) as $operator)
                {
                    $requests[$name . ' ' . $operator] = array('filter' => urlencode($name) . $operator . '1');
                }
            }

            if (isset($column['sortableColumn']))
            {
                $requests[$name . ' sort'] = array('addColumn' => $name, 'sortBy' => $column['sortableColumn']);
            }
        }

        /* Show only one column, so that a filter can not rely on what another column selects or joins. */
        $_SESSION['CATS']->setColumnPreferences(
            $grid->getInstanceName(), array(array('name' => array_key_first($columns), 'width' => 50))
        );

        $failures = array();
        foreach ($requests as $description => $parameters)
        {
            try
            {
                $this->grid($identifier, $parameters, $savedListID);
            }
            catch (\Exception $error)
            {
                $failures[$description] = $error->getMessage();
            }
        }

        $this->assertNotEmpty($requests);
        $this->assertSame(array(), $failures);
    }

    public function testContactsCanBeFilteredByDepartmentAndWorkPhone(): void
    {
        global $mySQLConnection;
        $mySQLConnection->query("INSERT INTO company_department (company_department_id, name, company_id)
            VALUES (9101, 'Human Resources', 9101), (9102, 'Finance', 9101)");
        $mySQLConnection->query("INSERT INTO contact (contact_id, first_name, last_name, company_id, company_department_id, phone_work)
            VALUES (9101, 'Cat', 'Cole', 9101, 9101, '555-0101'), (9102, 'Dan', 'Dale', 9101, 9102, '555-0202')");

        foreach (array('Department==Human+Resources', 'Department=~Human', 'Work+Phone==555-0101', 'Work+Phone=~0101') as $filter)
        {
            $this->assertSame(array('9101'), $this->ids('contacts:ContactsListByViewDataGrid', array('filter' => $filter)), $filter);
        }
    }

    public function testListsCanBeSortedAndFilteredByTheirDatesAndType(): void
    {
        global $mySQLConnection;
        $mySQLConnection->query('DELETE FROM saved_list');
        $mySQLConnection->query("INSERT INTO saved_list (saved_list_id, description, data_item_type, is_dynamic, created_by, date_created, date_modified)
            VALUES (9101, 'B', 100, 0, 1, '2026-01-05 12:00:00', '2026-03-05 12:00:00'),
                   (9102, 'A', 100, 1, 1, '2026-02-10 12:00:00', '2026-02-10 12:00:00')");

        foreach (array(
            array(array('9101', '9102'), array('sortBy' => 'dateCreatedSort', 'sortDirection' => 'ASC')),
            array(array('9102', '9101'), array('sortBy' => 'dateModifiedSort', 'sortDirection' => 'ASC')),
            array(array('9101'), array('filter' => 'Created=~01-05')),
            array(array('9102'), array('filter' => 'Modified=~02-10')),
            array(array('9101'), array('filter' => 'List+Type==Static')),
            array(array('9102'), array('filter' => 'List+Type=~Dyn'))
        ) as list($expected, $parameters))
        {
            $this->assertSame($expected, $this->ids('lists:ListsDataGrid', $parameters), json_encode($parameters));
        }
    }

    private function grid(string $identifier, array $parameters, int $savedListID = 0): DataGrid
    {
        return DataGrid::get($identifier, $parameters + array('noSaveParameters' => true), $savedListID);
    }

    private function ids(string $identifier, array $parameters): array
    {
        $grid = $this->grid($identifier, $parameters);

        return array_map(
            fn($row) => (string) ($row['savedListID'] ?? $row['exportID']),
            (new \ReflectionProperty(DataGrid::class, '_rs'))->getValue($grid)
        );
    }
}
