<?php
namespace OpenCATS\Tests\IntegrationTests;

class RecruitmentRequirementTest extends DatabaseTestCase
{
    private $db;
    private $requirements;
    private $levels = array();
    private $administrator;

    protected function setUp(): void
    {
        parent::setUp();
        require_once LEGACY_ROOT . '/lib/CATSUtility.php';
        require_once LEGACY_ROOT . '/lib/Session.php';
        require_once LEGACY_ROOT . '/lib/MRU.php';
        require_once LEGACY_ROOT . '/lib/RecruitmentRequirements.php';
        $session = $this->createStub(\CATSSession::class);
        $session->method('getUserID')->willReturn(1);
        $session->method('getMRU')->willReturn($this->createStub(\MRU::class));
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getTimeZoneOffset')->willReturn(0);
        $session->method('getAccessLevel')->willReturnCallback(fn($action) => $this->levels[$action] ?? ACCESS_LEVEL_SA);
        $session->method('getRealAccessLevel')->willReturnCallback(fn() => $this->administrator ?? ACCESS_LEVEL_SA);
        $session->method('getCSRFToken')->willReturn('fixture');
        $session->method('isCSRFTokenValid')->willReturnCallback(fn($token) => $token === 'fixture');
        $_SESSION['CATS'] = $session;
        $this->db = \DatabaseConnection::getInstance();
        $this->requirements = new \RecruitmentRequirements();
        $this->db->query("INSERT INTO company (company_id,name) VALUES (901,'Northbridge'), (902,'Southbridge')");
        $this->db->query("INSERT INTO contact (contact_id,company_id,company_department_id,first_name,last_name,left_company)
            VALUES (901,901,-1,'Nora','Smith',0)");
        $this->db->query("INSERT INTO user (user_id,user_name,first_name,last_name,access_level)
            VALUES (901,'acquisition-fixture','Alex','Morgan',500)");
    }

    protected function tearDown(): void
    {
        unset($_SESSION['CATS'], $_POST['extraField0'], $_POST['extraFieldCB0']);
        parent::tearDown();
    }

    private function create(array $input = array())
    {
        return $this->requirements->save($input + array(
            'operation'=>'identify', 'companyID'=>901, 'brief'=>'CNC machinist next month',
            'originator'=>901, 'createKey'=>bin2hex(random_bytes(32)), 'csrfToken'=>'fixture'));
    }

    private function input($row, $operation, $extra = array())
    {
        return $extra + array('operation'=>$operation, 'csrfToken'=>'fixture', 'companyID'=>901,
            'requirementID'=>$row['requirement_id'], 'revision'=>$row['revision'],
            'instructionDate'=>date('Y-m-d'), 'acquirer'=>901);
    }

    private function addJob($speculative = 0)
    {
        return (new \JobOrders())->add('CNC machinist', 901, -1, '', '', '', '', 'H', false, false, 1, '', '', 'Stroud',
            '', '', 1, 1, 1, '', false, '', null, null, $speculative, true);
    }

    private function countRows($table, $scope)
    {
        $row = $this->db->getAssoc('SELECT COUNT(*) AS total FROM ' . $table . ' WHERE ' . $scope);
        self::assertArrayHasKey('total', $row);
        return (int)$row['total'];
    }

    private function rejected(callable $operation): void
    {
        try { $operation(); }
        catch (\RuntimeException|\InvalidArgumentException|\mysqli_sql_exception $e)
        {
            self::assertNotSame('', $e->getMessage());
            return;
        }
        self::fail('Expected the requirement change to be rejected.');
    }

    private function qualifyForFollowUp($extra = array())
    {
        require_once LEGACY_ROOT . '/lib/RequirementFollowUp.php';
        $lead = $this->create($extra);
        $qualified = $this->requirements->save($this->input($lead, 'qualify'));
        return array($qualified, \RequirementFollowUp::event($qualified, $extra));
    }

    private function followUpValues($assignee = 901)
    {
        return array('title'=>'Follow up with the client', 'description'=>'', 'priority'=>'normal',
            'assignedTo'=>$assignee, 'dueDate'=>'2027-01-06');
    }

    public function testQualifiedRequirementCreatesAndAuditsOnlyItsOwnFollowUp(): void
    {
        [$qualified, $event] = $this->qualifyForFollowUp(array('contactID'=>'901'));
        self::assertTrue($event['contactOrigin']);
        self::assertSame(array(), $this->requirements->followUpContext($event)['matches']);
        self::assertNull($qualified['task_id']);
        $result = $this->requirements->confirmFollowUp($event, $this->followUpValues());
        self::assertTrue($result['saved']);
        $task = (new \Tasks())->get($result['taskIDs'][0]);
        self::assertEquals(DATA_ITEM_CONTACT, $task['dataItemType']);
        self::assertEquals(901, $task['dataItemID']);
        self::assertEquals(901, $task['assignedTo']);
        self::assertSame('Follow up with the client', $task['title']);
        self::assertSame('', $task['description']);
        self::assertSame('2027-01-06', $task['dueDate']);
        self::assertSame('relationship_follow_up', $task['purpose']);
        $after = $this->requirements->get($qualified['requirement_id']);
        self::assertEquals($task['taskID'], $after['task_id']);
        self::assertEquals($qualified['revision'] + 1, $after['revision']);
        self::assertSame($qualified['qualified_at'], $after['qualified_at']);
        self::assertSame(array('edit','qualify','identify'), array_column($this->requirements->getHistory($after['requirement_id']), 'theField'));
        self::assertSame(array('review'=>true), $this->requirements->confirmFollowUp($event, $this->followUpValues()));
        [$second, $secondEvent] = $this->qualifyForFollowUp(array('contactID'=>'901'));
        $matches = $this->requirements->followUpContext($secondEvent)['matches'];
        self::assertEquals(array($task['taskID']), array_column($matches, 'taskID'));
        $distinct = $this->requirements->confirmFollowUp($secondEvent, $this->followUpValues(), null, array($task['taskID']));
        self::assertTrue($distinct['saved']);
        self::assertNotEquals($task['taskID'], $distinct['taskIDs'][0]);
        self::assertEquals($task['taskID'], $this->requirements->get($qualified['requirement_id'])['task_id']);
    }

    public function testQualifiedCompanyRequirementLinksExistingColleagueTask(): void
    {
        $tasks = new \Tasks();
        $taskID = $tasks->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
            'dataItemType'=>DATA_ITEM_COMPANY, 'dataItemID'=>901));
        $other = $tasks->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
            'dataItemType'=>DATA_ITEM_CONTACT, 'dataItemID'=>901));
        [$qualified, $event] = $this->qualifyForFollowUp();
        $context = $this->requirements->followUpContext($event);
        self::assertSame(array($taskID), array_map('intval', array_column($context['matches'], 'taskID')));
        $this->levels['tasks.add'] = ACCESS_LEVEL_READ;
        self::assertFalse($this->requirements->followUpContext($event)['canCreate']);
        $result = $this->requirements->confirmFollowUp($event, array(), $taskID);
        self::assertTrue($result['linked']);
        self::assertEquals($taskID, $this->requirements->get($qualified['requirement_id'])['task_id']);
        self::assertNotEmpty($tasks->get($other));
        self::assertSame(2, $this->countRows('task', '1=1'));
    }

    public function testQualificationFollowUpRollbackPreservesQualificationAndPermitsRetry(): void
    {
        [$qualified, $event] = $this->qualifyForFollowUp();
        $invalid = $this->requirements->confirmFollowUp($event, array_replace($this->followUpValues(), array('dueDate'=>'')));
        self::assertTrue($invalid['retry']);
        $failures = array('BEFORE INSERT ON task FOR EACH ROW',
            'BEFORE INSERT ON history FOR EACH ROW', 'BEFORE UPDATE ON recruitment_requirement FOR EACH ROW',
            'BEFORE INSERT ON history FOR EACH ROW BEGIN IF NEW.data_item_type=' . DATA_ITEM_REQUIREMENT . ' THEN');
        foreach ($failures as $index => $trigger)
        {
            $this->db->query('CREATE TRIGGER requirement_followup_test_failure ' . $trigger .
                " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture follow-up failure';" .
                ($index === 3 ? ' END IF; END' : ''));
            try
            {
                $result = $this->requirements->confirmFollowUp($event, $this->followUpValues());
                self::assertTrue($result['retry']);
                self::assertSame(0, $this->countRows('task', '1=1'));
                self::assertSame(0, $this->countRows('history', 'data_item_type=' . DATA_ITEM_TASK));
                self::assertEquals($qualified, $this->requirements->get($qualified['requirement_id']) + array('created_job'=>false));
            }
            finally { $this->db->query('DROP TRIGGER requirement_followup_test_failure'); }
        }
        self::assertTrue($this->requirements->confirmFollowUp($event, $this->followUpValues())['saved']);
    }

    public function testLostFollowUpCommitAcknowledgementRequiresReview(): void
    {
        [$qualified, $event] = $this->qualifyForFollowUp();
        $db = $this->db;
        $proxy = $this->createStub(\DatabaseConnection::class);
        $proxy->method('beginTransaction')->willReturnCallback(fn() => $db->beginTransaction());
        $proxy->method('getAssoc')->willReturnCallback(fn($sql = null) => $db->getAssoc($sql));
        $proxy->method('makeQueryString')->willReturnCallback(fn($value) => $db->makeQueryString($value));
        $proxy->method('query')->willReturnCallback(fn($sql,$ignore = false) => $db->query($sql,$ignore));
        $proxy->method('commitTransaction')->willReturnCallback(function () use ($db) {
            self::assertTrue($db->commitTransaction());
            return false; // The server committed, but the caller did not receive confirmation.
        });
        $proxy->method('rollbackTransaction')->willReturnCallback(fn() => $db->rollbackTransaction());
        $model = new \RecruitmentRequirements();
        (new \ReflectionProperty(\RecruitmentRequirements::class, 'db'))->setValue($model, $proxy);
        try
        {
            $model->confirmFollowUp($event, $this->followUpValues());
            self::fail('An uncertain commit must not be reported as a confirmed save or retry.');
        }
        catch (\RuntimeException $error) { self::assertSame('Unable to confirm follow-up.', $error->getMessage()); }
        $actual = $this->requirements->get($qualified['requirement_id']);
        self::assertNotEmpty($actual['task_id']);
        self::assertEquals($qualified['revision'] + 1, $actual['revision']);
        self::assertSame(array('review'=>true), $this->requirements->confirmFollowUp($event, $this->followUpValues()));
        self::assertSame(1, $this->countRows('task','1=1'));
    }

    private function createFollowUpRunner()
    {
        $runner = tempnam(sys_get_temp_dir(), 'requirement-race-');
        file_put_contents($runner, <<<'RUNNER'
<?php
require 'vendor/autoload.php';
define('LEGACY_ROOT', '.');
define('DATABASE_NAME', 'cats_integrationtest');
define('DATABASE_HOST', 'integrationtestdb');
require 'config.php';
require 'constants.php';
require 'lib/DatabaseConnection.php';
require 'lib/CATSUtility.php';
require 'lib/RecruitmentRequirements.php';
$_SESSION['CATS'] = new class {
    public function getUserID() { return 1; }
    public function isLoggedIn() { return true; }
    public function getAccessLevel($key) { return ACCESS_LEVEL_SA; }
    public function getRealAccessLevel() { return ACCESS_LEVEL_SA; }
    public function getTimeZoneOffset() { return 0; }
    public function getDateFormat() { return DATE_FORMAT_MMDDYY; }
    public function isTimeFormat24() { return false; }
};
$input = json_decode(trim(fgets(STDIN)), true);
echo "ready\n";
fflush(STDOUT);
fgets(STDIN);
echo json_encode((new RecruitmentRequirements())->confirmFollowUp($input['event'], $input['values'],
    $input['selected'], $input['reviewed']));
RUNNER
        );
        return $runner;
    }

    public function testAssigneeDisabledWhileConfirmationWaitsForCompany(): void
    {
        foreach (array(array(), array('contactID'=>'901')) as $origin)
        {
            [$qualified, $event] = $this->qualifyForFollowUp($origin);
            $runner = $this->createFollowUpRunner();
            $pipes = array();
            $worker = null;
            $taskCount = $this->countRows('task', '1=1');
            $taskHistory = $this->countRows('history', 'data_item_type=' . DATA_ITEM_TASK);
            try
            {
                self::assertTrue($this->db->beginTransaction());
                $this->db->getAssoc('SELECT company_id FROM company WHERE company_id=901 FOR UPDATE');
                $worker = proc_open(array(PHP_BINARY, $runner),
                    array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')), $pipes);
                self::assertIsResource($worker);
                $matches = array_column($this->requirements->followUpContext($event)['matches'], 'taskID');
                fwrite($pipes[0], json_encode(array('event'=>$event,'values'=>$this->followUpValues(),
                    'selected'=>null,'reviewed'=>$matches)) . "\n");
                self::assertSame("ready\n", fgets($pipes[1]));
                fwrite($pipes[0], "go\n");
                fclose($pipes[0]);
                $deadline = microtime(true) + 5;
                do
                {
                    $waiting = array_filter($this->db->getAllAssoc('SHOW PROCESSLIST'),
                        fn($row) => strpos($row['Info'] ?? '', 'SELECT company_id FROM company WHERE company_id=901 FOR UPDATE') === 0);
                    if ($waiting) break;
                    usleep(10000);
                } while (microtime(true) < $deadline);
                self::assertCount(1, $waiting);
                self::assertTrue($this->db->query('UPDATE user SET access_level=' . ACCESS_LEVEL_DISABLED . ' WHERE user_id=901'));
                self::assertTrue($this->db->commitTransaction());
                $result = json_decode(stream_get_contents($pipes[1]), true);
                self::assertTrue($result['retry'], json_encode($result));
                self::assertStringContainsString('selected recruiter', $result['message']);
                self::assertSame($taskCount, $this->countRows('task', '1=1'));
                self::assertSame($taskHistory, $this->countRows('history', 'data_item_type=' . DATA_ITEM_TASK));
                self::assertNull($this->requirements->get($qualified['requirement_id'])['task_id']);
                self::assertSame(array('qualify','identify'), array_column($this->requirements->getHistory($qualified['requirement_id']), 'theField'));
                $replacement = $origin ? null : 1;
                $saved = $this->requirements->confirmFollowUp($event, $this->followUpValues($replacement), null, $matches);
                self::assertTrue($saved['saved']);
                self::assertEquals($replacement, (new \Tasks())->get($saved['taskIDs'][0])['assignedTo']);
                $this->db->query('UPDATE user SET access_level=500 WHERE user_id=901');
            }
            finally
            {
                $this->db->rollbackTransaction();
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                if (is_resource($worker)) proc_close($worker);
                unlink($runner);
            }
        }
    }

    public function testNewCommitmentsRequireReviewOnBothOrigins(): void
    {
        $tasks = new \Tasks();
        foreach (array(array(), array('contactID'=>'901')) as $origin)
        {
            [$qualified, $event] = $this->qualifyForFollowUp($origin);
            $previous = array_column($this->requirements->followUpContext($event)['matches'], 'taskID');
            $new = $tasks->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
                'dataItemType'=>$origin ? DATA_ITEM_CONTACT : DATA_ITEM_COMPANY, 'dataItemID'=>901));
            $count = $this->countRows('task','1=1');
            $history = $this->countRows('history', 'data_item_type=' . DATA_ITEM_TASK);
            self::assertTrue($this->requirements->confirmFollowUp($event, $this->followUpValues(), null, $previous)['retry']);
            self::assertSame($count, $this->countRows('task','1=1'));
            self::assertSame($history, $this->countRows('history', 'data_item_type=' . DATA_ITEM_TASK));
            self::assertNull($this->requirements->get($qualified['requirement_id'])['task_id']);
            self::assertSame(array('qualify','identify'), array_column($this->requirements->getHistory($qualified['requirement_id']), 'theField'));
            self::assertTrue($this->requirements->confirmFollowUp($event, $this->followUpValues(), null, array_merge($previous, array($new)))['saved']);
            self::assertSame(array('review'=>true), $this->requirements->confirmFollowUp($event, $this->followUpValues(), null, array_merge($previous, array($new))));
            self::assertSame($count + 1, $this->countRows('task','1=1'));
            self::assertSame($history + 1, $this->countRows('history', 'data_item_type=' . DATA_ITEM_TASK));
        }
    }

    public function testCancelledFollowUpReplacementAndReopenedTaskPrecedence(): void
    {
        $tasks = new \Tasks();
        $old = $tasks->add($this->followUpValues() + array('purpose'=>'general',
            'dataItemType'=>DATA_ITEM_COMPANY, 'dataItemID'=>901));
        $tasks->update($old, array('status'=>'cancelled'));
        [$qualified, $event] = $this->qualifyForFollowUp(array('taskID'=>$old));
        self::assertEquals($old, $this->requirements->followUpContext($event)['replacement']['taskID']);
        $tasks->update($old, array('status'=>'open'));
        self::assertTrue($this->requirements->followUpContext($event)['linked']);
        self::assertEquals(array($old), $this->requirements->confirmFollowUp($event, $this->followUpValues())['taskIDs']);
        self::assertSame(1, $this->countRows('task','1=1'));
        $tasks->update($old, array('status'=>'cancelled'));
        $former = $tasks->get($old);
        $history = $tasks->getHistory($old);
        $result = $this->requirements->confirmFollowUp($event, $this->followUpValues());
        self::assertTrue($result['saved']);
        $new = $result['taskIDs'][0];
        self::assertNotEquals($old, $new);
        self::assertEquals($former, $tasks->get($old));
        self::assertEquals($history, $tasks->getHistory($old));
        $edit = $this->requirements->getHistory($qualified['requirement_id'])[0];
        self::assertSame('edit', $edit['theField']);
        self::assertEquals($old, json_decode($edit['previousValue'], true)['task_id']);
        self::assertEquals($new, json_decode($edit['newValue'], true)['task_id']);
    }

    public function testFollowUpChoiceReadsDoNotGrowPerTaskOnSameParent(): void
    {
        [$qualified, $event] = $this->qualifyForFollowUp(array('contactID'=>'901'));
        $tasks = new \Tasks();
        $measure = function () use ($event) {
            $before = (int)$this->db->getAssoc("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
            $matches = $this->requirements->followUpContext($event)['matches'];
            $after = (int)$this->db->getAssoc("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
            return array($after-$before, array_map('intval', array_column($matches, 'taskID')));
        };
        [$zero, $empty] = $measure();
        self::assertSame(array(), $empty);
        $ids = array();
        for ($i = 0; $i < 11; $i++)
        {
            $ids[] = $tasks->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
                'dataItemType'=>DATA_ITEM_COMPANY, 'dataItemID'=>901));
            if ($i === 0) [$one, $single] = $measure();
        }
        [$many, $multiple] = $measure();
        self::assertSame(array((int)$ids[0]), $single);
        self::assertEquals($ids, $multiple);
        self::assertSame($one, $many);
        self::assertLessThanOrEqual($zero + 1, $many);
    }

    public function testSupersededQualificationCannotConfirm(): void
    {
        foreach (array(array(), array('contactID'=>'901')) as $origin)
        {
            [$qualified, $event] = $this->qualifyForFollowUp($origin);
            $cleared = $this->requirements->save($this->input($qualified, 'unqualify', array('reason'=>'Changed requirement')));
            self::assertSame(array('review'=>true), $this->requirements->confirmFollowUp($event, $this->followUpValues()));
            $again = $this->requirements->save($this->input($cleared, 'qualify'));
            self::assertSame(array('review'=>true), $this->requirements->confirmFollowUp($event, $this->followUpValues()));
            self::assertNull($this->requirements->get($again['requirement_id'])['task_id']);
            self::assertSame(0, $this->countRows('task', '1=1'));
        }
    }

    public function testCompetingRequirementFollowUpLinkAndCreate(): void
    {
        [$qualified, $event] = $this->qualifyForFollowUp();
        $existing = (new \Tasks())->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
            'dataItemType'=>DATA_ITEM_COMPANY, 'dataItemID'=>901));
        $runner = $this->createFollowUpRunner();
        $workers = array();
        try
        {
            self::assertTrue($this->db->beginTransaction());
            $this->db->getAssoc('SELECT company_id FROM company WHERE company_id=901 FOR UPDATE');
            foreach (array($existing, null) as $selection)
            {
                $pipes = array();
                $worker = proc_open(array(PHP_BINARY, $runner), array(0=>array('pipe','r'),1=>array('pipe','w'),2=>array('pipe','w')), $pipes);
                self::assertIsResource($worker);
                $workers[] = array($worker,$pipes);
                fwrite($pipes[0], json_encode(array('event'=>$event,'values'=>$this->followUpValues(),
                    'selected'=>$selection,'reviewed'=>array($existing))) . "\n");
                self::assertSame("ready\n", fgets($pipes[1]));
            }
            foreach ($workers as [$worker,$pipes]) { fwrite($pipes[0], "go\n"); fclose($pipes[0]); }
            $deadline = microtime(true) + 5;
            do
            {
                $waiting = array_filter($this->db->getAllAssoc('SHOW PROCESSLIST'),
                    fn($row) => strpos($row['Info'] ?? '', 'SELECT company_id FROM company WHERE company_id=901 FOR UPDATE') === 0);
                if (count($waiting) === 2) break;
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertCount(2, $waiting);
            self::assertTrue($this->db->commitTransaction());
            $results = array();
            foreach ($workers as [$worker,$pipes])
            {
                $results[] = json_decode(stream_get_contents($pipes[1]), true);
                fclose($pipes[1]);
                $errors = stream_get_contents($pipes[2]);
                fclose($pipes[2]);
                self::assertSame(0, proc_close($worker), $errors);
            }
            $workers = array();
            $winners = array_values(array_filter($results, fn($result) => isset($result['taskIDs'])));
            self::assertCount(1, $winners);
            self::assertCount(1, array_filter($results, fn($result) => !empty($result['review'])));
            $winner = $winners[0];
            $after = $this->requirements->get($qualified['requirement_id']);
            self::assertEquals($winner['taskIDs'][0], $after['task_id']);
            self::assertEquals($qualified['revision'] + 1, $after['revision']);
            self::assertSame($qualified['qualified_at'], $after['qualified_at']);
            self::assertSame(array('edit','qualify','identify'), array_column($this->requirements->getHistory($after['requirement_id']), 'theField'));
            self::assertSame($winner['saved'] ? 2 : 1, $this->countRows('task', '1=1'));
            self::assertSame($winner['saved'] ? 2 : 1, $this->countRows('history', 'data_item_type=' . DATA_ITEM_TASK));
        }
        finally
        {
            $this->db->rollbackTransaction();
            foreach ($workers as [$worker,$pipes])
            {
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                if (is_resource($worker)) proc_close($worker);
            }
            unlink($runner);
        }
    }

    public function testOutstandingExplicitLinkAndDepartedContact(): void
    {
        $task = (new \Tasks())->add($this->followUpValues() + array('purpose'=>'general',
            'dataItemType'=>DATA_ITEM_CONTACT, 'dataItemID'=>901));
        [$qualified, $event] = $this->qualifyForFollowUp(array('contactID'=>'901','taskID'=>$task));
        $this->levels['tasks.list'] = ACCESS_LEVEL_DISABLED;
        $context = $this->requirements->followUpContext($event);
        self::assertTrue($context['linked']);
        self::assertEquals($task, $context['matches'][0]['taskID']);
        self::assertFalse($this->requirements->confirmFollowUp($event, $this->followUpValues())['saved']);
        $this->db->query('UPDATE contact SET left_company=1 WHERE contact_id=901');
        self::assertSame(array('review'=>true), $this->requirements->confirmFollowUp($event, $this->followUpValues()));
        self::assertEquals($task, $this->requirements->get($qualified['requirement_id'])['task_id']);
    }

    public function testContactRequirementChoicesAcrossParentsAndAuthorisedExactRow(): void
    {
        $tasks = new \Tasks();
        $this->db->query("INSERT INTO contact (contact_id,company_id,company_department_id,first_name,last_name,left_company)
            VALUES (902,901,-1,'Other','Contact',0)");
        $companyTask = $tasks->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
            'dataItemType'=>DATA_ITEM_COMPANY, 'dataItemID'=>901));
        $contactTask = $tasks->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
            'dataItemType'=>DATA_ITEM_CONTACT, 'dataItemID'=>901));
        $tasks->add($this->followUpValues() + array('purpose'=>'relationship_follow_up',
            'dataItemType'=>DATA_ITEM_CONTACT, 'dataItemID'=>902));
        $old = $tasks->add($this->followUpValues() + array('purpose'=>'general',
            'dataItemType'=>DATA_ITEM_CONTACT, 'dataItemID'=>901));
        $tasks->update($old, array('status'=>'completed'));
        [$qualified, $event] = $this->qualifyForFollowUp(array('contactID'=>'901','taskID'=>$old));
        $companyOrigin = \RequirementFollowUp::event($qualified, array('beforeRequirement'=>'100'));
        self::assertFalse($companyOrigin['contactOrigin']);
        self::assertSame(100, $companyOrigin['cursor']);
        $context = $this->requirements->followUpContext($companyOrigin);
        self::assertFalse($context['linked']);
        self::assertEquals(array($companyTask, $contactTask), array_column($context['matches'],'taskID'));
        self::assertEquals(DATA_ITEM_CONTACT, $context['parent']['type']);
        $new = $this->requirements->confirmFollowUp($companyOrigin, $this->followUpValues());
        self::assertTrue($new['retry']); // New work requires deliberate review of the existing choices.
        self::assertEquals($old, $context['replacement']['taskID']);
        $oldRecord = $tasks->get($old);
        $oldHistory = (new \History())->getAll(DATA_ITEM_TASK, $old);
        $companyRecord = $tasks->get($companyTask);
        $companyHistory = (new \History())->getAll(DATA_ITEM_TASK, $companyTask);
        $result = $this->requirements->confirmFollowUp($event, array(), $companyTask);
        self::assertTrue($result['linked']);
        self::assertEquals($oldRecord, $tasks->get($old));
        self::assertEquals($oldHistory, (new \History())->getAll(DATA_ITEM_TASK, $old));
        self::assertEquals($companyRecord, $tasks->get($companyTask));
        self::assertEquals($companyHistory, (new \History())->getAll(DATA_ITEM_TASK, $companyTask));
        self::assertEquals($companyTask, $this->requirements->get($qualified['requirement_id'])['task_id']);
        for ($i = 0; $i < 26; $i++) $this->create(array('contactID'=>'901'));
        self::assertNotContains($qualified['requirement_id'], array_column($this->requirements->forCompany(901,901),'requirement_id'));
        $exact = $this->requirements->forCompany(901,901,null,0,$qualified['requirement_id']);
        self::assertCount(1, $exact);
        self::assertEquals($qualified['requirement_id'], $exact[0]['requirement_id']);
        self::assertSame(array(), $this->requirements->forCompany(901,902,null,0,$qualified['requirement_id']));
    }

    public function testCaptureQualificationRetryAndVoidingPreserveAudit(): void
    {
        $key = str_repeat('a',64);
        $initialJobs = $this->countRows('joborder','1=1');
        $lead = $this->create(array('createKey'=>$key));
        self::assertEquals($lead['requirement_id'],$this->create(array('createKey'=>$key))['requirement_id']);
        self::assertNull($lead['qualified_at']);
        self::assertSame($initialJobs,$this->countRows('joborder','1=1'));
        $qualified = $this->requirements->save($this->input($lead,'qualify'));
        self::assertNotNull($qualified['qualified_at']);
        $this->rejected(fn() => $this->requirements->save($this->input($lead,'qualify')));
        $cleared = $this->requirements->save($this->input($qualified,'unqualify',array('reason'=>'Wrong conversation')));
        self::assertNull($cleared['qualified_at']);
        $closed = $this->requirements->save($this->input($cleared,'close'));
        self::assertSame('closed',$closed['disposition']);
        $open = $this->requirements->save($this->input($closed,'reopen'));
        self::assertSame('open',$open['disposition']);
        $history = (new \History())->getAll(DATA_ITEM_REQUIREMENT, $lead['requirement_id']);
        self::assertSame(array('reopen','close','unqualify','qualify','identify'),array_column($history,'theField'));
        self::assertEquals(1,$history[2]['enteredByID']);
        self::assertSame('Wrong conversation',$history[2]['description']);
    }

    public function testAtomicJobCreationAndIdempotentReplay(): void
    {
        $lead = $this->create();
        $input = $this->input($lead,'instruct');
        $saved = $this->requirements->save($input,fn() => $this->addJob());
        $retry = $this->requirements->save($input,static function () { self::fail('Repeated conversion created a second Job.'); });
        self::assertNotEmpty($saved['joborder_id']);
        self::assertTrue($saved['created_job']);
        self::assertFalse($retry['created_job']);
        self::assertEquals($saved['joborder_id'],$retry['joborder_id']);
        self::assertEquals(901,$saved['originator']);
        self::assertEquals(901,$saved['acquirer']);
        self::assertSame(1,$this->countRows('joborder','company_id=901'));
        self::assertSame(2,$this->countRows('history','data_item_type='.DATA_ITEM_REQUIREMENT.' AND data_item_id='.(int)$lead['requirement_id']));
        $other = $this->create();
        $this->rejected(fn() => $this->requirements->save($input + array('title' => 'Different request'), fn() => $this->addJob()));
        $this->rejected(fn() => $this->requirements->save($this->input($other,'instruct',array('jobOrderID'=>$saved['joborder_id']))));
        self::assertSame('open',$this->requirements->get($other['requirement_id'])['disposition']);
    }

    public function testJobAndLinkRollbackAfterRequiredAuditFailure(): void
    {
        $lead = $this->create();
        $this->db->query("INSERT INTO extra_field_settings (field_name,data_item_type,extra_field_type,position)
            VALUES ('Client reference',".DATA_ITEM_JOBORDER.",1,0)");
        $_POST['extraField0'] = 'Requirement fixture reference';
        $createWithField = function () {
            $id = $this->addJob();
            (new \ExtraFields(DATA_ITEM_JOBORDER))->setValuesOnEdit($id, true);
            return $id;
        };
        $this->db->query("CREATE TRIGGER requirement_test_audit BEFORE INSERT ON history FOR EACH ROW
            BEGIN IF NEW.data_item_type = ".DATA_ITEM_REQUIREMENT." THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture audit failure'; END IF; END");
        try
        {
            $this->rejected(fn() => $this->requirements->save($this->input($lead,'instruct'), $createWithField));
            self::assertSame(0,$this->countRows('joborder','company_id=901'));
            self::assertSame(0,$this->countRows('extra_field','data_item_type='.DATA_ITEM_JOBORDER));
            self::assertSame('open',$this->requirements->get($lead['requirement_id'])['disposition']);
            self::assertSame(0,$this->countRows('history','data_item_type='.DATA_ITEM_JOBORDER));
        }
        finally { $this->db->query('DROP TRIGGER requirement_test_audit'); }
        $saved = $this->requirements->save($this->input($lead,'instruct'), $createWithField);
        self::assertSame('Requirement fixture reference', $this->db->getAssoc(
            'SELECT value FROM extra_field WHERE data_item_type='.DATA_ITEM_JOBORDER.' AND data_item_id='.(int)$saved['joborder_id'])['value'] ?? null);
    }

    public function testNativeActivityAndTaskLinksRemainScoped(): void
    {
        $this->db->query('INSERT INTO activity (data_item_id,data_item_type,type,date_occurred,entered_by)
            VALUES (901,'.DATA_ITEM_CONTACT.',100,NOW(),1)');
        $activityID = $this->db->getLastInsertID();
        $taskID = (new \Tasks())->add(array('title'=>'Call Nora next week', 'dataItemType'=>DATA_ITEM_CONTACT,
            'dataItemID'=>901, 'purpose'=>'relationship_follow_up', 'assignedTo'=>1));
        $row = $this->create(array('contactID'=>901,'activityID'=>$activityID,'taskID'=>$taskID));
        self::assertEquals($activityID, $row['activity_id']);
        self::assertEquals($taskID, $row['task_id']);
        self::assertSame('Call Nora next week', $this->requirements->linkedTask($row)['title']);
        $this->levels['tasks.show'] = ACCESS_LEVEL_DISABLED;
        self::assertSame(array(), $this->requirements->linkedTask($row));
        $this->rejected(fn() => $this->create(array('activityID'=>$activityID)));
        $this->levels['contacts.show'] = ACCESS_LEVEL_DISABLED;
        self::assertSame(array(), $this->requirements->forCompany(901));
    }

    public function testDirectInstructionAndCorrectionKeepEffectiveCreditSeparate(): void
    {
        $job = $this->addJob();
        $row = $this->create(array('operation'=>'direct','jobOrderID'=>$job,'instructionDate'=>date('Y-m-d'),'acquirer'=>901));
        self::assertNull($row['identified_at']);
        self::assertNull($row['originator']);
        $this->db->query('UPDATE user SET access_level=0 WHERE user_id=901');
        $this->db->query('UPDATE joborder SET recruiter=1 WHERE joborder_id=' . $job);
        self::assertEquals(901,$this->requirements->get($row['requirement_id'])['acquirer']);
        $this->administrator = ACCESS_LEVEL_EDIT;
        $void = $this->input($row,'void',array('reason'=>'Recorded against the wrong order'));
        $this->rejected(fn() => $this->requirements->save($void));
        $this->administrator = ACCESS_LEVEL_SA;
        $corrected = $this->requirements->save($void);
        self::assertSame('void',$corrected['disposition']);
        self::assertNull($corrected['instruction_date']);
        self::assertNull($corrected['acquirer']);
        self::assertEquals($job,$corrected['joborder_id']);
        $restored = $this->requirements->save($this->input($corrected,'correct',array(
            'reason'=>'Confirmed with client', 'jobOrderID'=>$job, 'acquirer'=>'unknown')));
        self::assertSame('instructed',$restored['disposition']);
        self::assertNull($restored['acquirer']);
    }

    public function testJobAddControllerUsesNormalFieldsAndRunsPostHookAfterCommit(): void
    {
        require_once LEGACY_ROOT . '/lib/UserInterface.php';
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/lib/DataGrid.php';
        require_once LEGACY_ROOT . '/modules/joborders/JobOrdersUI.php';
        $lead = $this->create();
        $ui = (new \ReflectionClass(\JobOrdersUI::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\UserInterface::class, '_template'))->setValue($ui, $this->createStub(\Template::class));
        (new \ReflectionProperty(\UserInterface::class, '_userID'))->setValue($ui, 1);
        $this->db->query("INSERT INTO extra_field_settings (field_name,extra_field_type,data_item_type)
            VALUES ('Client reference',1,".DATA_ITEM_JOBORDER.")");
        $previousPost = $_POST;
        $previousGet = $_GET;
        $_GET = array('a'=>'add');
        $_POST = array('postback'=>'postback', 'csrfToken'=>'fixture', 'requirementID'=>(string)$lead['requirement_id'],
            'revision'=>(string)$lead['revision'], 'title'=>'Native Job from requirement', 'companyID'=>'901',
            'contactID'=>'-1', 'recruiter'=>'1', 'owner'=>'1', 'openings'=>'1', 'type'=>'H', 'city'=>'Stroud',
            'instructionDate'=>date('Y-m-d'), 'acquirer'=>'901', 'extraField0'=>'Controller custom field');
        $_SESSION['requirementHookCalls'] = 0;
        $_SESSION['hooks']['JO_ON_ADD_POST'] = array('
            $record = (new RecruitmentRequirements())->get($_POST["requirementID"]);
            if ($record["joborder_id"] != $jobOrderID || $record["disposition"] !== "instructed")
                throw new RuntimeException("Instruction missing at post-add hook.");
            ++$_SESSION["requirementHookCalls"];
            return false;
        ');
        try
        {
            $ui->handleRequest();
            self::assertSame(1,$_SESSION['requirementHookCalls']);
            $row = $this->requirements->get($lead['requirement_id']);
            self::assertEquals(901,$row['acquirer']);
            self::assertSame('Native Job from requirement',$this->db->getAssoc(
                'SELECT title FROM joborder WHERE joborder_id='.(int)$row['joborder_id'])['title'] ?? null);
            self::assertSame('Controller custom field',$this->db->getAssoc(
                'SELECT value FROM extra_field WHERE data_item_type='.DATA_ITEM_JOBORDER.' AND data_item_id='.(int)$row['joborder_id'])['value'] ?? null);
        }
        finally
        {
            unset($_SESSION['hooks']['JO_ON_ADD_POST'],$_SESSION['requirementHookCalls']);
            $_POST = $previousPost;
            $_GET = $previousGet;
        }
    }

    public function testSourceVisibilityAndMovedParents(): void
    {
        $job = $this->addJob();
        $lead = $this->create(array('contactID'=>901));
        $this->db->query('UPDATE contact SET company_id=902 WHERE contact_id=901');
        $this->levels['companies.edit'] = ACCESS_LEVEL_READ;
        $this->rejected(fn() => $this->requirements->save($this->input($lead,'qualify')));
        $this->levels['companies.edit'] = ACCESS_LEVEL_SA;
        $linked = $this->requirements->save($this->input($lead,'instruct',array('jobOrderID'=>$job)));
        self::assertEquals(901,$linked['company_id']);
        $this->db->query('UPDATE joborder SET is_admin_hidden=1 WHERE joborder_id=' . $job);
        $this->levels['joborders.hidden'] = ACCESS_LEVEL_EDIT;
        self::assertSame(array(),$this->requirements->forCompany(901));
        self::assertSame(array(),$this->requirements->jobChoices(901));
        $this->levels['joborders.hidden'] = ACCESS_LEVEL_SA;
        $this->db->query('UPDATE joborder SET is_speculative=1 WHERE joborder_id=' . $job);
        self::assertEquals(901,$this->requirements->get($linked['requirement_id'])['acquirer']);
        $this->db->query('UPDATE joborder SET company_id=902 WHERE joborder_id=' . $job);
        self::assertSame(array(),$this->requirements->forCompany(901));
        self::assertSame(array(),$this->requirements->forCompany(902));
        self::assertSame(1,$this->countRows('recruitment_requirement','joborder_id=' . $job));
        $this->db->query('DELETE FROM joborder WHERE joborder_id=' . $job);
        $this->rejected(fn() => $this->requirements->get($linked['requirement_id']));
    }

    public function testShapeCsrfAndSpeculativeJobsAreRejected(): void
    {
        $this->rejected(fn() => $this->create(array('csrfToken'=>array('fixture'))));
        $this->rejected(fn() => $this->create(array('contactID'=>array())));
        $this->rejected(fn() => $this->create(array('brief'=>array('role'))));
        $job = $this->addJob(1);
        $this->rejected(fn() => $this->create(array('operation'=>'direct','jobOrderID'=>$job,
            'instructionDate'=>date('Y-m-d'),'acquirer'=>'unknown')));
        self::assertSame(0,$this->countRows('recruitment_requirement','1=1'));
    }

    public function testNativePanelsRenderCaptureAndEscapeRequirementText(): void
    {
        require_once LEGACY_ROOT . '/lib/UserInterface.php';
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/modules/tasks/TasksUI.php';
        $lead = $this->create(array('contactID'=>901,'brief'=>'CNC <machinist>'));
        $job = $this->addJob();
        $render = function ($contact, $job)
        {
            $company = 901;
            include LEGACY_ROOT . '/modules/companies/Requirements.tpl';
        };
        $template = new \Template();
        $template->assign('data',array('leftCompany'=>0,'isSpeculative'=>0));
        foreach (array(array(null,null),array(901,null),array(null,$job)) as [$contact,$jobID])
        {
            ob_start();
            try { $render->call($template,$contact,$jobID); $html = ob_get_contents(); }
            finally { ob_end_clean(); }
            self::assertStringContainsString('name="csrfToken" value="fixture"',$html);
            if ($jobID)
            {
                self::assertStringContainsString('Record direct instruction',$html);
                self::assertStringContainsString('name="acquirer"',$html);
                continue;
            }
            self::assertStringContainsString('Record requirement',$html);
            self::assertStringContainsString('CNC &lt;machinist&gt;',$html);
            self::assertStringContainsString('Record instruction',$html);
            self::assertStringNotContainsString('name="jobOrderID"',$html);
            self::assertStringNotContainsString('name="taskID"',$html);
            self::assertStringNotContainsString('CNC <machinist>',$html);
        }
    }

    public function testVoidedClosedAcquisitionRequiresAdministratorAndCanRestoreDepartedContributor(): void
    {
        $lead = $this->requirements->save($this->input($this->create(),'qualify'));
        $lead = $this->requirements->save($this->input($lead,'close'));
        $job = $this->addJob();
        $saved = $this->requirements->save($this->input($lead,'instruct',array('jobOrderID'=>$job)));
        $this->levels['joborders.edit'] = ACCESS_LEVEL_READ;
        $this->rejected(fn() => $this->requirements->save($this->input($saved,'unqualify',array('reason'=>'Wrong call'))));
        $this->levels['joborders.edit'] = ACCESS_LEVEL_EDIT;
        $voided = $this->requirements->save($this->input($saved,'void',array('reason'=>'Date mistake')));
        self::assertSame('closed',$voided['disposition']);
        self::assertEquals($job,$voided['joborder_id']);
        $retry = $this->input($voided,'instruct',array('jobOrderID'=>$job));
        $this->administrator = ACCESS_LEVEL_EDIT;
        $this->rejected(fn() => $this->requirements->save($retry));
        $this->rejected(fn() => $this->requirements->save($this->input($voided,'correct',
            array('jobOrderID'=>$job,'reason'=>'Date confirmed'))));
        $this->administrator = ACCESS_LEVEL_SA;
        $this->db->query('UPDATE user SET access_level=0 WHERE user_id=901');
        $this->db->query('UPDATE joborder SET is_speculative=1 WHERE joborder_id=' . $job);
        self::assertEquals(901,$this->requirements->retainedCredit($voided)['userID']);
        $restored = $this->requirements->save($this->input($voided,'correct',array(
            'jobOrderID'=>$job,'reason'=>'Date confirmed','instructionDate'=>'2025-11-04')));
        self::assertEquals(901,$restored['acquirer']);
        self::assertSame('2025-11-04',$restored['instruction_date']);
        self::assertSame('closed',$this->requirements->save($this->input($restored,'void',
            array('reason'=>'Confirm before re-entry')))['disposition']);
    }

    public function testNativeVisibilityAndContributorHooksApplyToAllCapturePaths(): void
    {
        $visible = $this->addJob();
        $blocked = $this->addJob();
        $lead = $this->create();
        $linked = $this->requirements->save($this->input($lead,'instruct',array('jobOrderID'=>$blocked)));
        $next = $this->create();
        $_SESSION['hooks']['JO_GET_1_SQL'] = array('if ((int)$jobOrderID === '.(int)$blocked.') return false;');
        $_SESSION['hooks']['USERS_GET_SELECT_SQL'] = array('$sql = str_replace("ORDER BY", "AND user.user_id <> 901 ORDER BY", $sql);');
        try
        {
            self::assertSame(array($visible),array_map('intval',array_column($this->requirements->jobChoices(901),'joborder_id')));
            self::assertSame(array($next['requirement_id']),array_column($this->requirements->forCompany(901),'requirement_id'));
            $this->rejected(fn() => $this->requirements->get($linked['requirement_id']));
            $this->rejected(fn() => $this->create());
            $this->rejected(fn() => $this->requirements->save($this->input($next,'instruct',array('jobOrderID'=>$visible))));
            $this->rejected(fn() => $this->requirements->save($this->input($next,'instruct',array('jobOrderID'=>$blocked,'acquirer'=>'unknown'))));
        }
        finally { unset($_SESSION['hooks']); }
    }

    public function testDirectContactComesFromCurrentJobAndConversionUsesCurrentContacts(): void
    {
        $this->db->query("INSERT INTO contact (contact_id,company_id,company_department_id,first_name,last_name,left_company)
            VALUES (902,901,-1,'Departed','Contact',1),(903,902,-1,'Transferred','Contact',0)");
        $job = $this->addJob();
        $this->db->query('UPDATE joborder SET contact_id=901 WHERE joborder_id=' . $job);
        $row = $this->create(array('operation'=>'direct','jobOrderID'=>$job,'companyID'=>902,'contactID'=>903,
            'instructionDate'=>date('Y-m-d'),'acquirer'=>'unknown'));
        self::assertEquals(901,$row['company_id']);
        self::assertEquals(901,$row['contact_id']);
        self::assertCount(1,$this->requirements->forCompany(901,901));
        $companies = new \Companies();
        self::assertSame(array(901),array_map('intval',array_column($companies->getContactsArray(901,true),'contactID')));
        $this->levels['contacts.show'] = ACCESS_LEVEL_DISABLED;
        self::assertSame(array(),$companies->getContactsArray(901,true));
        $this->levels['contacts.show'] = ACCESS_LEVEL_READ;
        foreach (array(902,903) as $contact)
        {
            $job = $this->addJob();
            $this->db->query('UPDATE joborder SET contact_id=' . $contact . ' WHERE joborder_id=' . $job);
            $row = $this->create(array('operation'=>'direct','jobOrderID'=>$job,'instructionDate'=>date('Y-m-d'),'acquirer'=>'unknown'));
            self::assertNull($row['contact_id']);
        }
        $lead = $this->create();
        $this->rejected(fn() => $this->requirements->save($this->input($lead,'instruct',array('contactID'=>903)),
            static function () { self::fail('Transferred contact permitted on conversion.'); }));
        $this->levels['contacts.show'] = ACCESS_LEVEL_DISABLED;
        $this->rejected(fn() => $this->requirements->save($this->input($lead,'instruct',array('contactID'=>901)),
            static function () { self::fail('Contact Show permission was bypassed.'); }));
    }

    public function testNativeBackupRetainsAcquisitionAuditAndHidesPastRestrictedJob(): void
    {
        require_once LEGACY_ROOT . '/modules/install/backupDB.php';
        $job = $this->addJob();
        $other = $this->addJob();
        $lead = $this->requirements->save($this->input($this->create(),'qualify'));
        $lead = $this->requirements->save($this->input($lead,'instruct',array('jobOrderID'=>$job)));
        self::assertSame(array($other),array_map('intval',array_column($this->requirements->jobChoices(901),'joborder_id')));
        $lead = $this->requirements->save($this->input($lead,'correct',array('jobOrderID'=>$other,
            'reason'=>"Reassigned client's Job", 'instructionDate'=>'2025-11-04','acquirer'=>901)));
        $id = $lead['requirement_id'];
        $lead = $this->requirements->save($this->input($lead,'void',array('reason'=>'Duplicate paper instruction')));
        $before = $this->requirements->get($id);
        $history = $this->requirements->getHistory($id);
        self::assertCount(5,$history);
        self::assertSame('Duplicate paper instruction',$history[0]['description']);
        self::assertEquals($job,json_decode($history[1]['previousValue'],true)['joborder_id']);
        self::assertEquals($other,$before['joborder_id']);
        $file = tempnam(sys_get_temp_dir(),'requirement-backup-');
        try
        {
            \dumpDB($this->db,$file);
            $restore = glob($file . '.*');
            natsort($restore);
            foreach ($restore as $part)
                foreach (explode('((ENDOFQUERY))',file_get_contents($part)) as $sql)
                    if (preg_match('/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `(recruitment_requirement|history)`/',trim($sql)))
                        self::assertNotFalse($this->db->query(trim($sql)));
            self::assertSame($before,$this->requirements->get($id));
            self::assertSame($history,$this->requirements->getHistory($id));
        }
        finally { foreach (glob($file . '*') as $part) unlink($part); }
        $this->db->query('UPDATE joborder SET is_admin_hidden=1 WHERE joborder_id=' . $job);
        $this->levels['joborders.hidden'] = ACCESS_LEVEL_EDIT;
        self::assertNotEmpty($this->requirements->get($id));
        self::assertSame(array(),$this->requirements->getHistory($id));
    }

    public function testExtraFieldAndJobHistoryFailuresRollBackIndependently(): void
    {
        $this->db->query("INSERT INTO extra_field_settings (field_name,data_item_type,extra_field_type,position)
            VALUES ('Client reference',".DATA_ITEM_JOBORDER.",1,0)");
        $_POST['extraField0'] = 'Client reference';
        foreach (array('history','extra_field') as $table)
        {
            $lead = $this->create();
            $before = $this->requirements->get($lead['requirement_id']);
            $this->db->query("CREATE TRIGGER requirement_reject_write BEFORE INSERT ON " . $table .
                " FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rejects write'");
            try
            {
                $this->rejected(fn() => $this->requirements->save($this->input($lead,'instruct'),function () {
                    $job = $this->addJob();
                    (new \ExtraFields(DATA_ITEM_JOBORDER))->setValuesOnEdit($job,true);
                    return $job;
                }));
            }
            finally { $this->db->query('DROP TRIGGER requirement_reject_write'); }
            self::assertSame($before,$this->requirements->get($lead['requirement_id']));
            self::assertSame(0,$this->countRows('joborder','company_id=901'));
            self::assertSame(0,$this->countRows('extra_field','data_item_type='.DATA_ITEM_JOBORDER));
            self::assertSame(0,$this->countRows('history','data_item_type='.DATA_ITEM_JOBORDER));
        }
    }

    public function testNativeCheckboxSubmissionAndCustomPreAddFallback(): void
    {
        require_once LEGACY_ROOT . '/lib/UserInterface.php';
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/lib/DataGrid.php';
        require_once LEGACY_ROOT . '/modules/joborders/JobOrdersUI.php';
        $this->db->query("INSERT INTO extra_field_settings (field_name,extra_field_type,data_item_type)
            VALUES ('Safety briefing provided',".EXTRA_FIELD_CHECKBOX.",".DATA_ITEM_JOBORDER.")");
        $fields = new \ExtraFields(DATA_ITEM_JOBORDER);
        $dom = new \DOMDocument();
        $dom->loadHTML('<form>'.$fields->getValuesForAdd()[0]['addHTML'].'</form>');
        $checkbox = $dom->getElementById('extraFieldCB0');
        $hidden = $dom->getElementById('extraField0');
        self::assertSame('checkbox',$checkbox->getAttribute('type'));
        self::assertSame('hidden',$hidden->getAttribute('type'));
        $browserDefault = $hidden->getAttribute('value');
        $ui = (new \ReflectionClass(\JobOrdersUI::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\UserInterface::class,'_template'))->setValue($ui,$this->createStub(\Template::class));
        (new \ReflectionProperty(\UserInterface::class,'_userID'))->setValue($ui,1);
        $previousPost = $_POST;
        $previousGet = $_GET;
        $_GET = array('a'=>'add');
        $job = array('postback'=>'postback','title'=>'Checkbox fixture','companyID'=>'901','contactID'=>'-1',
            'recruiter'=>'1','owner'=>'1','openings'=>'1','type'=>'H','city'=>'Stroud');
        $_SESSION['hooks']['JO_ON_ADD_POST'] = array('return false;');
        try
        {
            foreach (array($browserDefault,'Yes','No') as $value)
            {
                $lead = $this->create();
                $_POST = $job + array('csrfToken'=>'fixture','requirementID'=>(string)$lead['requirement_id'],
                    'revision'=>(string)$lead['revision'],'instructionDate'=>date('Y-m-d'),'acquirer'=>'901',
                    $hidden->getAttribute('name')=>$value);
                if ($value === 'Yes') $_POST[$checkbox->getAttribute('name')] = 'on';
                $ui->handleRequest();
                $record = $this->requirements->get($lead['requirement_id']);
                self::assertSame('instructed',$record['disposition']);
                $field = $this->db->getAssoc('SELECT value FROM extra_field
                    WHERE data_item_type='.DATA_ITEM_JOBORDER.' AND data_item_id='.(int)$record['joborder_id']);
                self::assertSame($value === '' ? array() : array('value'=>$value), $field);
            }
            $lead = $this->create();
            $count = $this->countRows('joborder','company_id=901');
            $_POST = array($hidden->getAttribute('name')=>'malformed');
            $this->rejected(fn() => $this->requirements->save($this->input($lead,'instruct'),function () use ($fields) {
                $id = $this->addJob();
                $fields->setValuesOnEdit($id,true);
                return $id;
            }));
            self::assertSame($count,$this->countRows('joborder','company_id=901'));
            $_SESSION['hooks']['JO_ON_ADD'] = array('$title = "Pre-add hook fixture";');
            self::assertFalse($this->requirements->canCreateJob());
            $this->rejected(fn() => $this->requirements->save($this->input($lead,'instruct'),
                static function () { self::fail('Unsupported conversion ran the Job callback.'); }));
            $_POST = $job;
            $ui->handleRequest();
            $id = $this->db->getAssoc("SELECT joborder_id FROM joborder WHERE title='Pre-add hook fixture'")['joborder_id'] ?? null;
            self::assertNotEmpty($id);
            self::assertEquals($id,$this->requirements->save($this->input($lead,'instruct',array('jobOrderID'=>$id)))['joborder_id']);
        }
        finally
        {
            unset($_SESSION['hooks']);
            $_POST = $previousPost;
            $_GET = $previousGet;
        }
    }

    public function testPanelsShowScopedContextChronologyAndOnlyRequestedSelectors(): void
    {
        require_once LEGACY_ROOT . '/lib/UserInterface.php';
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/modules/tasks/TasksUI.php';
        $this->db->query("INSERT INTO activity (data_item_id,data_item_type,type,date_occurred,entered_by)
            VALUES (901,".DATA_ITEM_COMPANY.",100,NOW(),1)");
        $activity = $this->db->getLastInsertID();
        $task = (new \Tasks())->add(array('title'=>'Call after briefing','dataItemType'=>DATA_ITEM_COMPANY,'dataItemID'=>901));
        $lead = $this->create(array('activityID'=>$activity,'taskID'=>$task));
        $job = $this->addJob();
        $linked = $this->requirements->save($this->input($lead,'instruct',array(
            'instructionDate'=>'2025-11-04','jobOrderID'=>$job)));
        $open = $this->create();
        $secondOpen = $this->create();
        $available = $this->addJob();
        $render = function () {
            $company = 901;
            $contact = $job = null;
            include LEGACY_ROOT . '/modules/companies/Requirements.tpl';
        };
        $template = new \Template();
        $template->assign('data',array('leftCompany'=>0,'isSpeculative'=>0));
        $markup = function ($view,$id) use ($render,$template) {
            $previous = $_GET;
            $_GET = array('requirementView'=>$view,'selectedRequirement'=>(string)$id);
            ob_start();
            try { $render->call($template); return ob_get_contents(); }
            finally { ob_end_clean(); $_GET = $previous; }
        };
        $html = $markup('history',$linked['requirement_id']);
        foreach (array('predates recorded identification','Originating Activity','Call after briefing','Unassigned',
            'Requirement History','Operator','Linked instruction') as $text) self::assertStringContainsString($text,$html);
        self::assertStringNotContainsString('#activityDate'.$activity,$html);
        self::assertStringNotContainsString('name="jobOrderID"',$html);
        self::assertStringNotContainsString('name="taskID"',$html);

        $offered = $markup('instruct',$open['requirement_id']);
        $dom = new \DOMDocument();
        $dom->loadHTML($offered,LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        self::assertCount(1,$xpath->query('//select[@name="jobOrderID"]'));
        self::assertCount(1,$xpath->query('//select[@name="jobOrderID"]/option[@value="'.(int)$available.'"]'));
        self::assertCount(0,$xpath->query('//select[@name="jobOrderID"]/option[@value="'.(int)$job.'"]'));

        $edited = $markup('edit',$secondOpen['requirement_id']);
        $dom->loadHTML($edited,LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($dom);
        self::assertCount(1,$xpath->query('//select[@name="taskID"]'));
        self::assertCount(0,$xpath->query('//*[@id="requirement-'.(int)$secondOpen['requirement_id'].'"]//button[@value="qualify" or @value="close"]'));

        $this->levels['tasks.show'] = ACCESS_LEVEL_DISABLED;
        $this->levels['activity.listByViewDataGrid'] = ACCESS_LEVEL_DISABLED;
        $restricted = $markup('history',$linked['requirement_id']);
        self::assertStringNotContainsString('Originating Activity',$restricted);
        self::assertStringNotContainsString('Call after briefing',$restricted);
        self::assertStringContainsString('No history is available within your current access',$restricted);
    }

    private function requirementPanel($contact, $historyID = null)
    {
        require_once LEGACY_ROOT . '/lib/UserInterface.php';
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/modules/tasks/TasksUI.php';
        $template = new \Template();
        $template->assign('data', array('leftCompany'=>0,'isSpeculative'=>0));
        $render = function ($contact) {
            $company = 901;
            $job = null;
            include LEGACY_ROOT . '/modules/companies/Requirements.tpl';
        };
        $previous = $_GET;
        $_GET = $historyID ? array('requirementView'=>'history','selectedRequirement'=>(string)$historyID) : array();
        ob_start();
        try { $render->call($template, $contact); return ob_get_contents(); }
        finally { ob_end_clean(); $_GET = $previous; }
    }

    public function testDirectRelinkUsesReplacementAttributionAndRetainsScopedHistory(): void
    {
        $this->db->query("INSERT INTO contact (contact_id,company_id,company_department_id,first_name,last_name,left_company)
            VALUES (902,901,-1,'Maya','Recruiter',0),(903,901,-1,'Former','Contact',1)");
        $former = $this->addJob();
        $replacement = $this->addJob();
        $departed = $this->addJob();
        $this->db->query("UPDATE joborder SET title='Private former role', contact_id=901 WHERE joborder_id=".(int)$former);
        $this->db->query("UPDATE joborder SET title='Replacement role', contact_id=902 WHERE joborder_id=".(int)$replacement);
        $this->db->query("UPDATE joborder SET title='Role without a current contact', contact_id=903 WHERE joborder_id=".(int)$departed);
        $direct = $this->create(array('operation'=>'direct','jobOrderID'=>$former,'instructionDate'=>date('Y-m-d'),'acquirer'=>'unknown'));
        $id = $direct['requirement_id'];
        $fixed = $this->requirements->save($this->input($direct,'correct',array('jobOrderID'=>$replacement,'reason'=>'Corrected Job')));
        self::assertSame('Replacement role', $fixed['brief']);
        self::assertEquals(902, $fixed['contact_id']);
        $this->db->query("UPDATE joborder SET title='Edited after capture', contact_id=901 WHERE joborder_id=".(int)$replacement);
        $same = $this->requirements->save($this->input($fixed,'correct',array('jobOrderID'=>$replacement,'reason'=>'Corrected credit')));
        self::assertSame('Replacement role', $same['brief']);
        self::assertEquals(902, $same['contact_id']);

        $this->db->query('UPDATE joborder SET is_admin_hidden=1 WHERE joborder_id='.(int)$former);
        $this->levels['joborders.hidden'] = ACCESS_LEVEL_EDIT;
        $company = $this->requirementPanel(null, $id);
        $formerContact = $this->requirementPanel(901);
        $currentContact = $this->requirementPanel(902, $id);
        foreach (array($company,$formerContact,$currentContact) as $panel)
            self::assertStringNotContainsString('Private former role', $panel);
        self::assertStringContainsString('Replacement role', $company);
        self::assertStringContainsString('Replacement role', $currentContact);
        self::assertStringNotContainsString('Replacement role', $formerContact);
        self::assertStringContainsString('No history is available within your current access', $currentContact);
        self::assertSame(array(), $this->requirements->getHistory($id));

        $this->levels['joborders.hidden'] = ACCESS_LEVEL_SA;
        $history = $this->requirements->getHistory($id);
        $previous = json_decode($history[1]['previousValue'], true);
        self::assertEquals($former, $previous['joborder_id']);
        self::assertSame('Private former role', $previous['brief']);
        self::assertEquals(901, $previous['contact_id']);
        $noContact = $this->requirements->save($this->input($same,'correct',array('jobOrderID'=>$departed,'reason'=>'Corrected Job again')));
        self::assertNull($noContact['contact_id']);
        self::assertSame('Role without a current contact', $noContact['brief']);

        $lead = $this->create(array('contactID'=>901,'brief'=>'Original independently identified lead'));
        $lead = $this->requirements->save($this->input($lead,'instruct',array('jobOrderID'=>$former)));
        $lead = $this->requirements->save($this->input($lead,'correct',array('jobOrderID'=>$replacement,'reason'=>'Corrected lead Job')));
        self::assertEquals(901,$lead['contact_id']);
        self::assertSame('Original independently identified lead',$lead['brief']);
    }

    public function testLinkedTaskReadsMatchNativeShowAndRespectJobHooks(): void
    {
        $tasks = new \Tasks();
        $job = $this->addJob();
        $companyTask = $tasks->add(array('title'=>'Company follow-up','dataItemType'=>DATA_ITEM_COMPANY,'dataItemID'=>901));
        $jobTask = $tasks->add(array('title'=>'Job follow-up','dataItemType'=>DATA_ITEM_JOBORDER,'dataItemID'=>$job));
        $lead = $this->create(array('taskID'=>$companyTask));
        $ids = array($lead,array('task_id'=>$jobTask));
        self::assertCount(2,$this->requirements->linkedTasks($ids));
        $this->levels['tasks.list'] = ACCESS_LEVEL_DISABLED;
        self::assertSame(array(),$tasks->getAll(array('taskIDs'=>array($companyTask))));
        $linked = $this->requirements->linkedTasks($ids);
        self::assertSame($tasks->get($companyTask),$linked[$companyTask]);
        self::assertSame($tasks->get($jobTask),$linked[$jobTask]);
        self::assertSame($tasks->get($companyTask),$this->requirements->linkedTask($lead,$linked));
        self::assertSame(array(),$this->requirements->linkedTask(array('task_id'=>$jobTask) + $lead,$linked));
        $_SESSION['hooks']['JO_GET_1_SQL'] = array('if ((int)$jobOrderID === '.(int)$job.') return false;');
        try
        {
            $linked = $this->requirements->linkedTasks($ids);
            self::assertSame(array(),$tasks->get($jobTask));
            self::assertArrayNotHasKey($jobTask,$linked);
            self::assertSame($tasks->get($companyTask),$linked[$companyTask]);
        }
        finally { unset($_SESSION['hooks']); }
        $this->levels['tasks.show'] = ACCESS_LEVEL_DISABLED;
        self::assertSame(array(),$tasks->get($companyTask));
        self::assertSame(array(),$this->requirements->linkedTasks($ids));
    }

    public function testOriginatingActivityScopesAndPermissionsApplyBeforeLimit(): void
    {
        $add = function ($type,$id,$date,$job = null) {
            $this->db->query('INSERT INTO activity (data_item_id,data_item_type,type,date_occurred,entered_by,joborder_id)
                VALUES ('.(int)$id.','.(int)$type.',100,'.$this->db->makeQueryString($date).',1,'.($job ? (int)$job : 'NULL').')');
            return (int)$this->db->getLastInsertID();
        };
        $first = $add(DATA_ITEM_COMPANY, 901, '2025-11-01 09:00:00');
        $contactIDs = array();
        for ($i=0;$i<10;++$i) $contactIDs[] = $add(DATA_ITEM_CONTACT, 901, '2025-11-02 09:00:00');
        $activities = new \ActivityEntries();
        self::assertSame(array_reverse($contactIDs),array_map('intval',array_column(
            $activities->getRecentForSource(DATA_ITEM_COMPANY,901,10),'activityID')));
        $this->levels['tasks.show'] = ACCESS_LEVEL_DISABLED;
        self::assertNull($activities->getRecentForSource(DATA_ITEM_COMPANY,901,10));
        $ids = fn($contact) => array_map('intval',array_column($this->requirements->originatingActivities(901,$contact),'activityID'));
        self::assertSame(array($first),$ids(null));
        self::assertSame(array_reverse($contactIDs),$ids(901));
        $hidden = $this->addJob();
        $hooked = $this->addJob();
        $this->db->query('UPDATE joborder SET is_admin_hidden=1 WHERE joborder_id='.(int)$hidden);
        $this->levels['joborders.hidden'] = ACCESS_LEVEL_EDIT;
        $add(DATA_ITEM_COMPANY,901,'2025-11-03 09:00:00',$hidden);
        for ($i=0;$i<11;++$i)
        {
            $add(DATA_ITEM_COMPANY,901,'2025-11-04 09:00:00',$hooked);
            $add(DATA_ITEM_CONTACT,901,'2025-11-04 09:00:00',$hooked);
        }
        $_SESSION['hooks']['JO_GET_1_SQL'] = array('if ((int)$jobOrderID === '.(int)$hooked.') return false;');
        try
        {
            self::assertSame(array($first),$ids(null));
            self::assertSame(array_reverse($contactIDs),$ids(901));
            $this->levels['contacts.show'] = ACCESS_LEVEL_DISABLED;
            self::assertSame(array(),$ids(901));
            $this->levels['companies.show'] = ACCESS_LEVEL_DISABLED;
            self::assertSame(array(),$ids(null));
        }
        finally { unset($_SESSION['hooks']); }
    }

    public function testContactActivityLinkResolvesOnNativeContactShow(): void
    {
        require_once LEGACY_ROOT . '/lib/ModuleUtility.php';
        require_once LEGACY_ROOT . '/lib/TemplateUtility.php';
        $this->db->query('INSERT INTO activity (data_item_id,data_item_type,type,date_occurred,entered_by)
            VALUES (901,'.DATA_ITEM_CONTACT.',100,NOW(),1)');
        $activityID = (int)$this->db->getLastInsertID();
        $this->create(array('contactID'=>901,'activityID'=>$activityID));
        $panel = $this->requirementPanel(901);
        $source = new \DOMDocument();
        $source->loadHTML($panel, LIBXML_NOERROR | LIBXML_NOWARNING);
        $links = (new \DOMXPath($source))->query('//a[contains(@href,"#activityDate")]');
        self::assertCount(1, $links);
        $destination = parse_url($links->item(0)->getAttribute('href'));
        parse_str($destination['query'], $query);
        self::assertSame(array('m'=>'contacts','a'=>'show','contactID'=>'901'),$query);

        $template = new \Template();
        $template->assign('data',(new \Contacts())->get(901) + array(
            'titleClassContact'=>'','titleClassCompany'=>'','cityAndState'=>'','ownerAbbrName'=>'','shortNotes'=>''));
        $activityRows = (new \ActivityEntries())->getAllByDataItem(901,DATA_ITEM_CONTACT);
        foreach ($activityRows as &$row)
            $row['enteredByAbbrName'] = \StringUtility::makeInitialName($row['enteredByFirstName'], $row['enteredByLastName']);
        unset($row);
        foreach (array('active'=>null,'contactID'=>901,'activityRS'=>$activityRows,
            'isShortNotes'=>true,'privledgedUser'=>false,'sessionCookie'=>'fixture',
            'extraFieldRS'=>array(),'calendarRS'=>array(),'jobOrdersRS'=>array()) as $key=>$value)
            $template->assign($key,$value);
        $modules = $_SESSION['modules'] ?? null;
        $_SESSION['modules'] = array('contacts'=>array(null,'Contacts'));
        ob_start();
        try { $template->display('./modules/contacts/Show.tpl'); $html = ob_get_contents(); }
        finally
        {
            ob_end_clean();
            if ($modules === null) unset($_SESSION['modules']);
            else $_SESSION['modules'] = $modules;
        }
        $page = new \DOMDocument();
        $page->loadHTML($html,LIBXML_NOERROR | LIBXML_NOWARNING);
        $element = $page->getElementById($destination['fragment']);
        self::assertInstanceOf(\DOMElement::class,$element);
        self::assertSame('activityDate'.$activityID,$element->getAttribute('id'));
        self::assertNotSame('',trim($element->textContent));
    }

    public function testRevision403CanResumeAndMatchesFreshInstall(): void
    {
        require_once LEGACY_ROOT . '/modules/install/Schema.php';
        $db = $this->db;
        $cols = $db->getAllAssoc('SHOW COLUMNS FROM recruitment_requirement');
        $db->query('DROP TABLE recruitment_requirement');
        eval(substr(\CATSSchema::get()[403],4));
        $row = $this->create();
        eval(substr(\CATSSchema::get()[403],4));
        self::assertSame($row['brief'],$this->requirements->get($row['requirement_id'])['brief']);
        self::assertSame($cols,$db->getAllAssoc('SHOW COLUMNS FROM recruitment_requirement'));
        self::assertSame(1,$this->countRows('recruitment_requirement','1=1'));
        self::assertSame(2,$this->countRows('company','company_id IN (901,902)'));
        require_once LEGACY_ROOT . '/lib/ModuleUtility.php';
        $migrate = new \ReflectionMethod(\ModuleUtility::class, 'processModuleSchema');
        foreach (array(
            'MODIFY revision INT NOT NULL DEFAULT 2' => 'MODIFY revision INT NOT NULL DEFAULT 1',
            'MODIFY requirement_id INT NOT NULL' => 'MODIFY requirement_id INT NOT NULL AUTO_INCREMENT',
            'DROP KEY requirement_company, ADD KEY requirement_company (requirement_id,company_id)' =>
                'DROP KEY requirement_company, ADD KEY requirement_company (company_id,requirement_id)',
            'ADD UNIQUE KEY one_requirement_per_company (company_id)' => 'DROP KEY one_requirement_per_company',
            'MODIFY brief VARCHAR(255) CHARACTER SET latin1 NOT NULL' =>
                'MODIFY brief VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL'
        ) as $break => $restore)
        {
            $db->query('ALTER TABLE recruitment_requirement ' . $break);
            $db->query("UPDATE module_schema SET version=402 WHERE name='install'");
            $GLOBALS['maintPage'] = true;
            try { $this->rejected(fn() => $migrate->invoke(null,'install',array(403 => \CATSSchema::get()[403]))); }
            finally { unset($GLOBALS['maintPage']); }
            self::assertEquals(402,$db->getAssoc("SELECT version FROM module_schema WHERE name='install'")['version'] ?? null);
            self::assertSame(1,$this->countRows('recruitment_requirement','1=1'));
            self::assertSame($row['brief'],$this->requirements->get($row['requirement_id'])['brief']);
            $db->query('ALTER TABLE recruitment_requirement ' . $restore);
        }
        $db->query('ALTER TABLE recruitment_requirement ADD KEY extra_lookup (company_id)');
        $GLOBALS['maintPage'] = true;
        try { $migrate->invoke(null,'install',array(403 => \CATSSchema::get()[403])); }
        finally { unset($GLOBALS['maintPage']); }
        self::assertEquals(403,$db->getAssoc("SELECT version FROM module_schema WHERE name='install'")['version'] ?? null);
        self::assertSame($row['brief'],$this->requirements->get($row['requirement_id'])['brief']);
        $this->create(array('brief'=>'Another requirement for the same Company'));
        self::assertSame(2,$this->countRows('recruitment_requirement','company_id=901'));
    }
}
