<?php
namespace OpenCATS\Tests\IntegrationTests;

class PipelineStatusPersistenceTest extends DatabaseTestCase
{
    private $db;
    protected function setUp(): void
    {
        parent::setUp();
        require_once LEGACY_ROOT . '/lib/CATSUtility.php';
        require_once LEGACY_ROOT . '/lib/Session.php';
        require_once LEGACY_ROOT . '/lib/Hooks.php';
        require_once LEGACY_ROOT . '/lib/ExtraFields.php';
        require_once LEGACY_ROOT . '/lib/DataGrid.php';
        require_once LEGACY_ROOT . '/lib/Pipelines.php';
        $session = $this->createStub(\CATSSession::class);
        $session->method('getUserID')->willReturn(1);
        $session->method('isLoggedIn')->willReturn(true);
        $session->method('getAccessLevel')->willReturn(ACCESS_LEVEL_SA);
        $session->method('getDateFormat')->willReturn(DATE_FORMAT_MMDDYY);
        $session->method('getTimeZoneOffset')->willReturn(0);
        $session->method('isTimeFormat24')->willReturn(false);
        $_SESSION['CATS'] = $session;
        $this->db = \DatabaseConnection::getInstance();
        $this->db->query("INSERT INTO joborder (joborder_id,title,status,openings,openings_available) VALUES (1,'Pipeline fixture','Active',1,1)");
        self::assertTrue((new \Pipelines())->add(1, 1, 1));
    }
    protected function tearDown(): void
    {
        unset($_SESSION['CATS']);
        (new \ReflectionProperty(\DatabaseConnection::class, '_instance'))->setValue(null, null);
        parent::tearDown();
    }
    public function testStatusAndHistoryCommitAndSequentialDuplicate(): void
    {
        $pipeline = new \Pipelines();
        foreach (array(400, 400, 100, 400) as $status) $pipeline->setStatus(1, 1, $status, '', '');
        self::assertEquals(400, $this->db->getAssoc('SELECT status FROM candidate_joborder')['status']);
        $rows = $this->db->getAllAssoc('SELECT status_from, status_to FROM candidate_joborder_status_history ORDER BY candidate_joborder_status_history_id');
        self::assertCount(3, $rows);
        self::assertEquals(array(100, 400, 100), array_column($rows, 'status_from'));
        self::assertCount(3, $this->db->getAllAssoc("SELECT entered_by FROM history WHERE the_field = 'PIPELINE'"));
    }
    public function testUnpreparedNativeStatusFormCannotSaveFromEitherOrigin(): void
    {
        self::assertSame(PHP_SESSION_NONE, session_status(),
            'This fixture exercises status form preparation without an active session.');
        require_once LEGACY_ROOT . '/lib/TemplateUtility.php';
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/lib/ModuleUtility.php';
        $this->db->query("INSERT INTO candidate (candidate_id,first_name,last_name) VALUES (1,'Follow-up','Fixture')");
        $pipelines = new \Pipelines();
        $row = $pipelines->get(1, 1);
        $_SERVER['PHP_SELF'] = '/index.php';
        foreach (array(false, true) as $jobMode)
        {
            $template = new \Template();
            foreach (array('candidateID' => 1, 'pipelineRS' => array($row), 'pipelineData' => $row,
                'statusRS' => $pipelines->getStatusesForPicking(), 'selectedJobOrderID' => 1, 'selectedStatusID' => 100,
                'statusChangeTemplate' => '', 'emailDisabled' => 1, 'isFinishedMode' => false, 'isJobOrdersMode' => $jobMode) as $key => $value)
                $template->assign($key, $value);
            ob_start();
            try { $template->display('./modules/candidates/ChangeStatusModal.tpl'); $html = ob_get_contents(); }
            finally { ob_end_clean(); }
            self::assertStringContainsString('name="submissionForm" id="submissionForm" value=""', $html);
            self::assertStringContainsString('id="submit" value="Save" disabled', $html);
            self::assertStringContainsString('Reopen it before saving.', $html);
        }
        self::assertCount(0, $this->db->getAllAssoc('SELECT * FROM candidate_joborder_status_history'));
    }

    public function testRecoveryNamesOnlyCurrentReadableUnambiguousStatus(): void
    {
        require_once LEGACY_ROOT . '/lib/SubmissionFollowUp.php';
        $this->db->query("INSERT INTO candidate (candidate_id,first_name,last_name) VALUES (1,'Follow-up','Fixture')");
        $pipeline = new \Pipelines();
        $pipeline->setStatus(1, 1, PIPELINE_STATUS_SUBMITTED, '', '');
        self::assertSame('Submitted', \SubmissionFollowUp::currentStatus(1, 1));
        $pipeline->setStatus(1, 1, PIPELINE_STATUS_INTERVIEWING, '', '');
        self::assertSame('Interviewing', \SubmissionFollowUp::currentStatus(1, 1));
        self::assertSame(' The candidate is now at Interviewing.', \SubmissionFollowUp::currentStatusAdvice('Interviewing'));
        $this->db->query("INSERT INTO candidate_joborder (candidate_id,joborder_id,status) VALUES (1,1,400)");
        self::assertNull(\SubmissionFollowUp::currentStatus(1, 1));
        self::assertSame(' Review the current status before continuing.', \SubmissionFollowUp::currentStatusAdvice(null));
        self::assertNull(\SubmissionFollowUp::currentStatus(1, 999999));
    }

    public function testRemovedPairReturnsKnownUnsavedOutcomeForNativeSubmission(): void
    {
        require_once LEGACY_ROOT . '/lib/TemplateUtility.php';
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/lib/UserInterface.php';
        require_once LEGACY_ROOT . '/modules/candidates/CandidatesUI.php';
        $this->db->query("INSERT INTO candidate (candidate_id,first_name,last_name) VALUES (1,'Follow-up','Fixture')");
        $observation = (new \Pipelines())->statusObservation(1, 1);
        $this->db->query('DELETE FROM candidate_joborder WHERE candidate_id=1 AND joborder_id=1');
        $_POST = array('candidateID' => '1', 'regardingID' => '1', 'statusID' => '400');
        ob_start();
        try
        {
            (new \CandidatesUI())->publicChangeStatus(false, 1, 'candidates',
                array('reference' => str_repeat('a', 64), 'expected' => $observation));
            $html = ob_get_contents();
        }
        finally { ob_end_clean(); $_POST = array(); }
        self::assertStringContainsString('Your change wasn’t saved. Review the current status before continuing.', $html);
        self::assertStringNotContainsString('Arrange follow-up', $html);
        self::assertCount(0, $this->db->getAllAssoc('SELECT * FROM candidate_joborder_status_history'));
    }

    public function testVacancyAdjustmentFailureReportsIndependentActivityAndNotificationOutcomes(): void
    {
        require_once LEGACY_ROOT . '/lib/Template.php';
        require_once LEGACY_ROOT . '/lib/UserInterface.php';
        require_once LEGACY_ROOT . '/modules/candidates/CandidatesUI.php';
        $this->db->query("INSERT INTO candidate (candidate_id,first_name,last_name,email1) VALUES (1,'Follow-up','Fixture','')");
        $this->db->query('UPDATE candidate_joborder SET status = ' . PIPELINE_STATUS_PLACED);
        $this->db->query('UPDATE joborder SET openings_available = 0 WHERE joborder_id = 1');
        $this->db->query("CREATE TRIGGER reject_vacancies BEFORE UPDATE ON joborder FOR EACH ROW
            BEGIN IF NEW.openings_available <> OLD.openings_available THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rejection'; END IF; END");
        try
        {
            foreach (array(MYSQLI_REPORT_OFF, MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT) as $mode)
            {
                foreach (array(false, true) as $notification)
                {
                    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
                    $this->db->query('UPDATE candidate_joborder SET status = ' . PIPELINE_STATUS_PLACED);
                    $data = array();
                    $template = $this->createStub(\Template::class);
                    $template->method('assign')->willReturnCallback(function ($key, $value) use (&$data) { $data[$key] = $value; });
                    $template->method('display')->willReturnCallback(fn($path) => null);
                    $ui = new \CandidatesUI();
                    (new \ReflectionProperty(\UserInterface::class, '_template'))->setValue($ui, $template);
                    $_POST = array('candidateID' => '1', 'regardingID' => '1',
                        'statusID' => (string) PIPELINE_STATUS_SUBMITTED,
                        'addActivityProvided' => '1', 'addActivity' => 'on');
                    if ($notification) $_POST += array('triggerEmail' => 'on', 'customMessage' => 'Fixture only');
                    mysqli_report($mode);
                    $ui->publicChangeStatus(false, 1, 'candidates');
                    self::assertTrue($data['submissionRecorded']);
                    self::assertTrue($data['vacanciesUncertain']);
                    self::assertTrue($data['activityAdded']);
                    self::assertFalse($data['activityUncertain']);
                    self::assertSame('', $data['submissionOffer']);
                    self::assertEquals(PIPELINE_STATUS_SUBMITTED, $this->db->getAssoc('SELECT status FROM candidate_joborder')['status']);
                    self::assertEquals(0, $this->db->getAssoc('SELECT openings_available FROM joborder')['openings_available']);
                    if ($notification) self::assertStringContainsString('valid e-mail address', $data['notificationHTML']);
                }
            }
            // A saved Activity row can lack its required History after a failure.
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $this->db->query('UPDATE candidate_joborder SET status = ' . PIPELINE_STATUS_PLACED);
            $this->db->query("CREATE TRIGGER reject_activity_history BEFORE INSERT ON history FOR EACH ROW
                BEGIN IF NEW.the_field = 'ACTIVITY' THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture history failure'; END IF; END");
            try
            {
                $before = count($this->db->getAllAssoc('SELECT activity_id FROM activity'));
                $ui->publicChangeStatus(false, 1, 'candidates');
                self::assertTrue($data['submissionRecorded']);
                self::assertTrue($data['vacanciesUncertain']);
                self::assertTrue($data['activityUncertain']);
                self::assertFalse($data['activityAdded']);
                self::assertStringContainsString('valid e-mail address', $data['notificationHTML']);
                self::assertSame('', $data['submissionOffer']);
                self::assertCount($before + 1, $this->db->getAllAssoc('SELECT activity_id FROM activity'));
            }
            finally { $this->db->query('DROP TRIGGER reject_activity_history'); }
        }
        finally
        {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $this->db->query('DROP TRIGGER reject_vacancies');
            $_POST = array();
        }
        self::assertCount(5, $this->db->getAllAssoc('SELECT activity_id FROM activity'));
        $this->db->query('UPDATE candidate_joborder SET status = ' . PIPELINE_STATUS_PLACED);
        $_POST = array('candidateID' => '1', 'regardingID' => '1',
            'statusID' => (string) PIPELINE_STATUS_SUBMITTED, 'addActivityProvided' => '1');
        try
        {
            $ui->publicChangeStatus(false, 1, 'candidates');
            self::assertTrue($data['submissionRecorded']);
            self::assertFalse($data['vacanciesUncertain']);
            self::assertFalse($data['activityUncertain']);
            self::assertEquals(1, $this->db->getAssoc('SELECT openings_available FROM joborder')['openings_available']);
            $_POST['statusID'] = (string) PIPELINE_STATUS_PLACED;
            $ui->publicChangeStatus(false, 1, 'candidates');
            self::assertTrue($data['statusChanged']);
            self::assertFalse($data['vacanciesUncertain']);
            self::assertEquals(PIPELINE_STATUS_PLACED, $this->db->getAssoc('SELECT status FROM candidate_joborder')['status']);
            self::assertEquals(0, $this->db->getAssoc('SELECT openings_available FROM joborder')['openings_available']);
        }
        finally { $_POST = array(); }
    }

    public function testStatusHistoryAndAuditFailuresRollBack(): void
    {
        foreach (array('candidate_joborder', 'candidate_joborder_status_history', 'history') as $table)
        {
            $event = $table === 'candidate_joborder' ? 'UPDATE' : 'INSERT';
            $this->db->query("CREATE TRIGGER reject_write BEFORE $event ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture write failure'");
            try
            {
                (new \Pipelines())->setStatus(1, 1, 400, '', '');
                self::fail('Failure must propagate.');
            }
            catch (\Throwable $e) { self::assertStringContainsString('fixture write failure', $e->getMessage()); }
            finally { $this->db->query('DROP TRIGGER reject_write'); }
            self::assertEquals(100, $this->db->getAssoc('SELECT status FROM candidate_joborder')['status']);
            self::assertSame(array(), $this->db->getAllAssoc('SELECT * FROM candidate_joborder_status_history'));
            self::assertSame(array(), $this->db->getAllAssoc("SELECT * FROM history WHERE the_field = 'PIPELINE'"));
        }
        (new \Pipelines())->setStatus(1, 1, 400, '', ''); // Connection/transaction remains usable.
        self::assertEquals(400, $this->db->getAssoc('SELECT status FROM candidate_joborder')['status']);
    }
}
