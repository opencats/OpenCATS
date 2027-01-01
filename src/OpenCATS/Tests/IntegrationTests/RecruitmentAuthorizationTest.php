<?php
namespace OpenCATS\Tests\IntegrationTests;

class RecruitmentAuthorizationTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        global $mySQLConnection;
        $mySQLConnection->set_charset('utf8mb4');
        require_once LEGACY_ROOT . "/lib/SchemaMigrationStatus.php";
        $mySQLConnection->query("UPDATE module_schema SET version=" . \SchemaMigrationStatus::getLatestInstallSchemaVersion() . " WHERE name='install'");
        $mySQLConnection->query("INSERT INTO user (user_id, user_name, access_level) VALUES (9100,'synthetic',300)");
        $mySQLConnection->query("INSERT INTO company (company_id, name, city) VALUES (9101,'SampleFirm','SampleTown')");
        $mySQLConnection->query("INSERT INTO contact (contact_id, first_name, last_name, company_id, company_department_id)
            VALUES (9101,'SampleContact','Person',9101,0)");
        $mySQLConnection->query("INSERT INTO candidate (candidate_id, first_name, last_name, email1, phone_home, is_admin_hidden)
            VALUES (9101,'SamplePerson','Visible','test@example.test','5551234',0),
                   (9102,'HiddenPerson','Private','private@example.test','5554321',1),
                   (9103,'OtherPerson','Visible','','',0)");
        $mySQLConnection->query("INSERT INTO joborder (joborder_id, title, company_id, status, is_admin_hidden)
            VALUES (9101,'VisibleRole',9101,'Active',0),(9102,'HiddenRole',9101,'Active',1)");
        $mySQLConnection->query("INSERT INTO candidate_joborder (candidate_id, joborder_id, status)
            VALUES (9101,9101,100),(9101,9102,100),(9102,9101,100)");
        $mySQLConnection->query("INSERT INTO candidate_joborder_status_history (candidate_id, joborder_id, status_to)
            VALUES (9101,9101,100),(9101,9102,100),(9102,9101,100)");
    }

    private function request(array $get, array $post = [], array $acl = [], bool $loggedIn = true, bool $router = false, ?string $stage = null, int $timeZoneOffset = 0): string
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Support/runSecurityRequest.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], json_encode(compact('get', 'post', 'acl', 'loggedIn', 'router', 'stage', 'timeZoneOffset'), JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . substr(strip_tags($body), -600));
        // Report legacy grid deprecations to PHPUnit just as an in-process test would.
        foreach (explode("\n", rtrim($errors)) as $diagnostic)
        {
            if (str_starts_with($diagnostic, 'PHP Deprecated:  Creation of dynamic property ActivityDataGrid::$') ||
                str_starts_with($diagnostic, 'PHP Deprecated:  Creation of dynamic property candidatesListByViewDataGrid::$'))
            {
                trigger_error($diagnostic, E_USER_DEPRECATED);
                continue;
            }
            self::assertSame('', $diagnostic);
        }
        self::assertStringNotContainsString('MySQL Query', $body);
        return $body;
    }

    private function state(): array
    {
        global $mySQLConnection;
        $state = [];
        foreach (['candidate', 'joborder', 'candidate_joborder', 'candidate_joborder_status_history',
            'history', 'activity', 'attachment', 'calendar_event', 'saved_list_entry', 'candidate_duplicates', 'contact', 'company'] as $table)
        {
            $state[$table] = $mySQLConnection->query("SELECT * FROM $table")->fetch_all(MYSQLI_ASSOC);
        }
        return $state;
    }

    private function denied(string $body): void
    {
        self::assertStringNotContainsString('HiddenPerson', $body);
        self::assertStringNotContainsString('HiddenRole', $body);
        self::assertStringContainsString("don't have access", html_entity_decode($body), substr(strip_tags($body), -300));
    }

    public function testDirectLookupsRespectReadPermissions(): void
    {
        foreach ([
            ['getCandidateIdByEmail', 'candidates', 'SamplePerson'],
            ['getCandidateIdByPhone', 'candidates', 'SamplePerson'],
            ['getCompanyNames', 'companies', 'SampleFirm'],
            ['getCompanyLocation', 'companies', 'SampleTown'],
            ['getCompanyLocationAndDepartments', 'companies', 'SampleTown'],
            ['getCompanyContacts', 'companies', 'SampleContact'],
            ['getCompanyContacts', 'contacts', 'SampleContact']
        ] as [$endpoint, $module, $marker])
        {
            $get = ['f' => $endpoint, 'companyID' => '9101', 'dataName' => 'Sample', 'maxResults' => '5',
                'phone' => '5551234', 'email' => 'test@example.test'];
            self::assertStringContainsString($marker, $this->request($get), $endpoint);
            $denied = $this->request($get, [], [$module => 0]);
            self::assertStringNotContainsString($marker, $denied);
            self::assertStringNotContainsString('9101', $denied);
            self::assertStringContainsString('<errorcode>-1</errorcode>', $denied);
        }
        foreach (['getCandidateIdByPhone', 'getCandidateIdByEmail'] as $endpoint)
        {
            $get = ['f' => $endpoint, 'phone' => '5554321', 'email' => 'private@example.test'];
            self::assertStringContainsString('<id>-1</id>', $this->request($get));
            self::assertStringNotContainsString('HiddenPerson', $this->request($get, router: true));
            self::assertStringContainsString('HiddenPerson', $this->request($get, [], ['candidates.hidden' => 400]));
        }
    }

    public function testGridAjaxRejectsForeignModuleAndUnlistedClass(): void
    {
        $parameters = json_encode(array('rangeStart' => 0, 'maxResults' => 15,
            'filterVisible' => false), JSON_THROW_ON_ERROR);
        $grid = array('f' => 'getDataGridPager', 'i' => 'candidates:candidatesListByViewDataGrid',
            'p' => $parameters);
        foreach (array('GET', 'POST') as $method)
        {
            $get = $method === 'GET' ? $grid : array('f' => 'getDataGridPager');
            $post = $method === 'POST' ? $grid : array();
            $denied = $this->request($get, $post, array('candidates.list' => 0), router: true);
            self::assertStringContainsString('<errorcode>-1</errorcode>', $denied);
            self::assertStringNotContainsString('SamplePerson', $denied);
            $invalid = $grid;
            $invalid['i'] = 'candidates:SplFileObject';
            $invalidResponse = $this->request($method === 'GET' ? $invalid : array('f' => 'getDataGridPager'),
                $method === 'POST' ? $invalid : array(), router: true);
            self::assertStringContainsString('<errorcode>-1</errorcode>', $invalidResponse);
        }
        $malformed = $grid;
        $malformed['parameterscandidates:candidatesListByViewDataGrid'] = 'null';
        $response = $this->request($malformed, router: true);
        self::assertStringContainsString('<errorcode>-1</errorcode>', $response);
    }

    public function testSessionRevalidation(): void
    {
        global $mySQLConnection;
        $get = ['f' => 'getCandidateIdByEmail', 'email' => 'test@example.test'];
        $page = ['m' => 'candidates', 'a' => 'addActivity', 'candidateID' => '9101', 'jobOrderID' => '9101'];
        self::assertStringContainsString('VisibleRole', $this->request($page));
        self::assertStringContainsString('SamplePerson', $this->request($get));
        self::assertStringContainsString('not logged in', $this->request($get, [], [], false));
        $post = ['activityID' => '9101', 'type' => '400', 'jobOrderID' => 'NULL', 'notes' => 'Revised',
            'date' => '10-02-26', 'hour' => '01', 'minute' => '00', 'ampm' => 'PM'];
        $mySQLConnection->query("INSERT INTO activity (activity_id,data_item_type,data_item_id,type) VALUES (9101,100,9101,400)");
        $before = $this->state();
        $mySQLConnection->query('UPDATE user SET access_level=100 WHERE user_id=9100');
        self::assertStringContainsString('<errorcode>-1</errorcode>', $this->request(['f' => 'editActivity'], $post));
        self::assertSame($before, $this->state());
        foreach (['access_level=0', 'access_level=-100', 'access_level=300,force_logout=1'] as $change)
        {
            $mySQLConnection->query("UPDATE user SET $change WHERE user_id=9100");
            self::assertStringNotContainsString('VisibleRole', $this->request($page));
            foreach ([true, false] as $router)
            {
                self::assertStringContainsString('not logged in', $this->request($get, [], [], true, $router));
                self::assertStringContainsString('not logged in', $this->request(['f' => 'editActivity'], $post, [], true, $router));
                self::assertSame($before, $this->state());
            }
        }
        $mySQLConnection->query('DELETE FROM user WHERE user_id=9100');
        self::assertStringContainsString('not logged in', $this->request($get));
        self::assertStringNotContainsString('VisibleRole', $this->request($page));
    }

    public function testPipelineChangesCheckBothParentsBeforeAnyWrites(): void
    {
        $before = $this->state();
        $this->denied($this->request(['m' => 'candidates', 'a' => 'addToPipeline'],
            ['fixtureBatch' => ['9103', '9102'], 'jobOrderID' => '9101']));
        self::assertSame($before, $this->state());
        foreach (['candidates', 'joborders'] as $module)
        {
            foreach (['addToPipeline', 'removeFromPipeline', 'addActivity', 'changeStatus'] as $action)
            {
                $get = ['m' => $module, 'a' => $action];
                foreach ([['9101', '9102', []], ['9102', '9101', []], ['9101', '9101', ['candidates.show' => 0]],
                    ['9101', '9101', ['joborders.show' => 0]], ['9103', '9102', []], ['9103', '9999', []]] as [$candidate, $job, $acl])
                {
                    $post = ['candidateID' => $candidate, 'jobOrderID' => $job, 'regardingID' => $job,
                        'addActivity' => '1', 'activityTypeID' => '400', 'activityNote' => 'New activity', 'statusID' => '200'];
                    $body = $this->request($get, $post, $acl);
                    self::assertSame($before, $this->state(), "$module $action");
                    $this->denied($body);
                }
                if ($action !== 'addToPipeline')
                {
                    $this->denied($this->request($get, ['candidateID' => '9103', 'jobOrderID' => '9101',
                        'regardingID' => '9101', 'statusID' => '200', 'addActivity' => '1', 'activityTypeID' => '400']));
                }
            }
        }
        self::assertSame($before, $this->state());
    }

    public function testPipelineModalsAndPermittedChanges(): void
    {
        global $mySQLConnection;
        foreach (['candidates', 'joborders'] as $module)
        {
            foreach (['addActivity', 'changeStatus'] as $action)
            {
                $get = ['m' => $module, 'a' => $action];
                $this->denied($this->request($get + ['candidateID' => '9102', 'jobOrderID' => '9101']));
                $this->denied($this->request($get + ['candidateID' => '9101', 'jobOrderID' => '9102']));
                $body = $this->request($get + ['candidateID' => '9101', 'jobOrderID' => '9101']);
                self::assertStringContainsString('VisibleRole', $body);
                self::assertStringNotContainsString('HiddenRole', $body);
            }
            $pair = ['candidateID' => '9103', 'jobOrderID' => '9101', 'regardingID' => '9101'];
            $this->request(['m' => $module, 'a' => 'addToPipeline'], $pair);
            $this->request(['m' => $module, 'a' => 'changeStatus'], $pair + ['statusID' => '200']);
            self::assertSame('200', $mySQLConnection->query("SELECT status FROM candidate_joborder WHERE candidate_id=9103")->fetch_row()[0]);
            $this->request(['m' => $module, 'a' => 'addActivity'], $pair + ['addActivity' => '1', 'activityTypeID' => '400', 'activityNote' => $module]);
            self::assertSame('1', $mySQLConnection->query("SELECT COUNT(*) FROM activity WHERE data_item_id=9103 AND joborder_id=9101 AND notes='$module'")->fetch_row()[0]);
            $this->request(['m' => $module, 'a' => 'removeFromPipeline'], $pair);
            self::assertSame('0', $mySQLConnection->query("SELECT COUNT(*) FROM candidate_joborder WHERE candidate_id=9103")->fetch_row()[0]);
        }
    }

    public function testRestrictedActivityAssociationsArePreserved(): void
    {
        global $mySQLConnection;
        $mySQLConnection->query("INSERT INTO activity (activity_id,data_item_type,data_item_id,joborder_id,type,notes)
            VALUES (9101,100,9101,NULL,400,'Original'),(9102,100,9101,9102,400,'Private')");
        $get = ['f' => 'editActivity'];
        $post = ['notes' => 'Revised', 'type' => '400', 'date' => '10-02-26', 'hour' => '01', 'minute' => '00', 'ampm' => 'PM'];
        $before = $this->state();
        foreach ([['9101', '9102', []], ['9101', '9999', []], ['9101', '9101', ['joborders' => 0]],
            ['9102', 'NULL', []], ['9102', '9101', []], ['9102', '9102', []]] as [$id, $job, $acl])
        {
            $body = $this->request($get, $post + ['activityID' => $id, 'jobOrderID' => $job], $acl);
            self::assertStringNotContainsString('HiddenRole', $body);
            self::assertStringNotContainsString('SampleFirm', $body);
            self::assertStringContainsString('<errorcode>-1</errorcode>', $body);
            self::assertSame($before, $this->state());
        }
        self::assertStringContainsString('<errorcode>-1</errorcode>', $this->request(['f' => 'deleteActivity'], ['activityID' => '9102']));
        self::assertSame($before, $this->state());
        foreach (['9101' => 'VisibleRole', 'NULL' => 'General'] as $job => $label)
        {
            $body = $this->request($get, $post + ['activityID' => '9101', 'jobOrderID' => (string) $job]);
            self::assertStringContainsString('<errorcode>0</errorcode>', $body);
            self::assertStringContainsString($label, $body);
        }
        self::assertNull($mySQLConnection->query('SELECT joborder_id FROM activity WHERE activity_id=9101')->fetch_row()[0]);
    }

    public function testReadableHistoricalJobCanBeKeptAfterPipelineRemoval(): void
    {
        global $mySQLConnection;
        $mySQLConnection->query("INSERT INTO activity (activity_id,data_item_type,data_item_id,joborder_id,type,notes)
            VALUES (9101,100,9103,9101,400,'Historical'),(9102,100,9103,NULL,400,'General')");
        $get = ['f' => 'editActivity'];
        $post = ['notes' => 'Updated', 'type' => '400', 'date' => '10-02-26', 'hour' => '01', 'minute' => '00', 'ampm' => 'PM'];
        $before = $this->state();
        foreach (['', '0', 'invalid'] as $invalid)
        {
            self::assertStringContainsString('<errorcode>-1</errorcode>',
                $this->request($get, $post + ['activityID' => '9101', 'jobOrderID' => $invalid]));
        }
        self::assertStringContainsString('<errorcode>-1</errorcode>',
            $this->request($get, $post + ['activityID' => '9102', 'jobOrderID' => '9101']));
        self::assertSame($before, $this->state());
        self::assertStringContainsString('VisibleRole',
            $this->request($get, $post + ['activityID' => '9101', 'jobOrderID' => '9101']));
        self::assertSame(['Updated', '9101'], $mySQLConnection->query(
            'SELECT notes,joborder_id FROM activity WHERE activity_id=9101')->fetch_row());
    }

    public function testOnlySelectedUnclaimedBulkResumeCanBeAssociated(): void
    {
        global $mySQLConnection;
        $mySQLConnection->query("INSERT INTO attachment
            (attachment_id,data_item_type,data_item_id,original_filename,content_type,resume,directory_name)
            VALUES (1,100,9101,'candidate.txt','text/plain',1,'a'),
                   (2,200,9101,'company.txt','text/plain',0,'b'),
                   (3,400,9102,'job.txt','text/plain',0,'c'),
                   (4,500,0,'bulk.txt','text/plain',1,'d'),
                   (5,500,0,'other.txt','text/plain',1,'e'),
                   (6,200,9101,'backup.bak','catsbackup',0,'f'),
                   (7,500,9101,'assigned.txt','text/plain',1,'g'),
                   (8,500,0,'backup.bak','catsbackup',1,'h')");
        $this->denied($this->request(['m' => 'joborders', 'a' => 'deleteAttachment'], ['jobOrderID' => '9102', 'attachmentID' => '3']));
        $this->denied($this->request(['m' => 'joborders', 'a' => 'deleteAttachment'], ['jobOrderID' => '9102', 'attachmentID' => '1']));
        $this->denied($this->request(['m' => 'companies', 'a' => 'deleteAttachment'], ['companyID' => '9101', 'attachmentID' => '2'], ['companies.show' => 0]));
        $this->denied($this->request(['m' => 'candidates', 'a' => 'deleteAttachment'], ['candidateID' => '9101', 'attachmentID' => '1'], ['candidates.show' => 0]));
        self::assertCount(8, $this->state()['attachment']);
        $get = ['m' => 'candidates', 'a' => 'add'];
        $post = ['firstName' => 'Test', 'lastName' => 'Created'];
        $before = $this->state();
        foreach (['1', '2', '3', '6', '7', '8'] as $id)
        {
            $this->denied($this->request($get + ['attachmentID' => $id]));
            $this->denied($this->request($get, $post + ['associatedAttachment' => $id]));
        }
        $this->denied($this->request($get, $post + ['documentTempFile' => 'unclaimed.txt']));
        $this->denied($this->request($get, $post + ['documentTempFile' => str_repeat('a', 64)]));
        $this->denied($this->request($get + ['attachmentID' => '4'], [], ['candidates.search' => 0]));
        $this->denied($this->request($get, $post + ['associatedAttachment' => '4']));
        $this->denied($this->request($get, $post + ['associatedAttachment' => '5'], stage: '4'));
        self::assertSame($before, $this->state());
        $this->request($get, $post + ['associatedAttachment' => '4'], stage: '4');
        self::assertSame('1', $mySQLConnection->query("SELECT COUNT(*) FROM attachment a JOIN candidate c
            ON a.data_item_id=c.candidate_id WHERE a.attachment_id=4 AND a.data_item_type=100
            AND c.last_name='Created'")->fetch_row()[0]);
        $this->denied($this->request($get + ['attachmentID' => '4']));
        require_once LEGACY_ROOT . '/lib/Attachments.php';
        $attachments = new \Attachments();
        $claimed = $this->state();
        foreach ([1, 2, 3, 4, 6, 7, 8] as $id)
        {
            self::assertFalse($attachments->setDataItemID($id, 9103, DATA_ITEM_CANDIDATE));
        }
        self::assertSame($claimed, $this->state());
        $this->request($get, ['firstName' => 'Plain', 'lastName' => 'WithoutResume']);
        self::assertSame('1', $mySQLConnection->query("SELECT COUNT(*) FROM candidate WHERE last_name='WithoutResume'")->fetch_row()[0]);
    }

    public function testDownloadsRequireReadableParentsEvenWithCorrectHash(): void
    {
        global $mySQLConnection;
        $dir = 'synthetic-' . bin2hex(random_bytes(8));
        $path = 'attachments/' . $dir;
        mkdir($path, 0700);
        try
        {
            file_put_contents($path . '/doc.txt', 'Private document');
            $mySQLConnection->query("INSERT INTO attachment
                (attachment_id,data_item_type,data_item_id,stored_filename,content_type,directory_name)
                VALUES (1,100,9101,'doc.txt','text/plain','$dir')");
            $get = ['m' => 'attachments', 'a' => 'getAttachment', 'id' => '1', 'directoryNameHash' => md5($dir)];
            self::assertStringNotContainsString('Private document', $this->request($get, loggedIn: false));
            foreach ([100 => 'candidates', 200 => 'companies', 300 => 'contacts', 400 => 'joborders'] as $type => $module)
            {
                $mySQLConnection->query("UPDATE attachment SET data_item_type=$type,data_item_id=9101");
                self::assertSame('Private document', $this->request($get));
                $this->denied($this->request($get, [], [$module => 0]));
                $mySQLConnection->query('UPDATE attachment SET data_item_id=9999');
                $this->denied($this->request($get));
                if ($type == 100 || $type == 400)
                {
                    $mySQLConnection->query('UPDATE attachment SET data_item_id=9102');
                    $this->denied($this->request($get));
                    self::assertSame('Private document', $this->request($get, [], [$module.'.hidden' => 400]));
                }
            }
            $mySQLConnection->query('UPDATE attachment SET data_item_id=0,data_item_type=500,resume=1');
            self::assertSame('Private document', $this->request($get));
            $this->denied($this->request($get, [], ['candidates.search' => 0]));
            self::assertStringNotContainsString('Private document', $this->request(['directoryNameHash' => 'bad'] + $get));
            $mySQLConnection->query("UPDATE attachment SET data_item_type=200,data_item_id=9101,content_type='catsbackup'");
            $this->denied($this->request($get));
            self::assertSame('Private document', $this->request($get, [], ['settings.createBackup' => 400]));
            $mySQLConnection->query('UPDATE attachment SET data_item_id=9102');
            $this->denied($this->request($get, [], ['settings.createBackup' => 400]));
            $mySQLConnection->query("UPDATE attachment SET data_item_type=999,content_type='text/plain'");
            $this->denied($this->request($get));
        }
        finally
        {
            unlink($path . '/doc.txt');
            rmdir($path);
        }
    }

    public function testMergeEncodesBothCandidatesAndPreservesOtherRecordTypes(): void
    {
        global $mySQLConnection;
        $value = "É & O'Neil \"<mark>test</mark>";
        $quoted = "'" . $mySQLConnection->real_escape_string($value) . "'";
        $mySQLConnection->query("UPDATE candidate SET first_name=$quoted, email1=$quoted,
            address=$quoted, address2=$quoted, city=$quoted, web_site=$quoted WHERE candidate_id IN (9101,9103)");
        $mySQLConnection->query("INSERT INTO attachment (data_item_type,data_item_id) VALUES (100,9103),(200,9103)");
        $mySQLConnection->query("INSERT INTO activity (data_item_type,data_item_id) VALUES (100,9103),(300,9103)");
        $mySQLConnection->query("INSERT INTO calendar_event (data_item_type,data_item_id) VALUES (100,9103),(300,9103)");
        $mySQLConnection->query("INSERT INTO saved_list_entry (saved_list_id,data_item_type,data_item_id) VALUES (1,100,9103),(2,300,9103),(3,100,9101),(3,100,9103)");
        $get = ['m' => 'candidates', 'a' => 'merge'];
        $ids = ['oldCandidateID' => '9101', 'newCandidateID' => '9103'];
        $acl = ['candidates.duplicates' => 400];
        $this->denied($this->request($get + ['oldCandidateID' => '9102', 'newCandidateID' => '9101'], [], $acl));
        $body = $this->request($get + $ids, [], $acl);
        self::assertStringNotContainsString('<mark>', $body);
        self::assertSame(14, substr_count($body, htmlspecialchars($value, ENT_QUOTES, 'UTF-8')));
        self::assertSame(2, substr_count($body, 'value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"'));
        $get['a'] = 'mergeInfo';
        $post = $ids + ['firstName' => '1', 'middleName' => '0', 'lastName' => '1', 'email' => [$value],
            'phoneCell' => '0', 'phoneWork' => '0', 'phoneHome' => '0', 'address' => '1', 'website' => '1'];
        $before = $this->state();
        $this->denied($this->request($get, ['newCandidateID' => '9102'] + $post, $acl));
        $this->denied($this->request($get, $post, $acl + ['candidates.show' => 0]));
        $this->denied($this->request($get, ['newCandidateID' => '9101'] + $post, $acl));
        $this->denied($this->request(['m' => 'candidates', 'a' => 'addDuplicates'],
            ['candidateID' => '9101', 'duplicateCandidateID' => '9102'], $acl));
        $this->denied($this->request(['m' => 'candidates', 'a' => 'removeDuplicity'],
            ['oldCandidateID' => '9102', 'newCandidateID' => '9101'], $acl));
        self::assertSame($before, $this->state());
        $this->request($get, $post, $acl);
        self::assertSame([$value, 'Visible'], $mySQLConnection->query('SELECT email1,last_name FROM candidate WHERE candidate_id=9101')->fetch_row());
        self::assertSame(0, $mySQLConnection->query('SELECT * FROM candidate WHERE candidate_id=9103')->num_rows);
        self::assertSame([['1', '9101'], ['2', '9103'], ['3', '9101']], $mySQLConnection->query(
            "SELECT saved_list_id,data_item_id FROM saved_list_entry ORDER BY saved_list_id")->fetch_all());
        foreach (['attachment', 'activity', 'calendar_event'] as $table)
        {
            self::assertSame([['9101'], ['9103']], $mySQLConnection->query(
                "SELECT data_item_id FROM $table ORDER BY data_item_type")->fetch_all(), $table);
        }
    }

    public function testContactActivitiesAndGeneralCandidateActivities(): void
    {
        global $mySQLConnection;
        $get = ['m' => 'contacts', 'a' => 'addActivityScheduleEvent', 'contactID' => '9101'];
        $body = $this->request($get);
        self::assertStringContainsString('VisibleRole', $body);
        self::assertStringNotContainsString('HiddenRole', $body);
        self::assertStringNotContainsString('VisibleRole', $this->request($get, [], ['joborders' => 0]));
        $mySQLConnection->query("INSERT INTO joborder (joborder_id,title,company_id,status) VALUES (9103,'OtherRole',9103,'Active')");
        $post = ['addActivity' => '1', 'activityTypeID' => '400', 'activityNote' => 'New contact note', 'contactID' => '9101'];
        $before = $this->state();
        foreach (['9102', '9103'] as $id)
        {
            $this->denied($this->request($get, $post + ['regardingID' => $id]));
        }
        self::assertSame($before, $this->state());
        $this->request($get, $post + ['regardingID' => '9101']);
        $activity = $mySQLConnection->query("SELECT activity_id,joborder_id FROM activity WHERE notes='New contact note'")->fetch_row();
        self::assertSame('9101', $activity[1]);
        $edit = ['f' => 'editActivity'];
        $change = ['activityID' => $activity[0], 'type' => '400', 'notes' => 'Revised', 'date' => '10-02-26',
            'hour' => '01', 'minute' => '00', 'ampm' => 'PM'];
        $before = $this->state();
        foreach (['9102', '9103'] as $id)
        {
            self::assertStringContainsString('<errorcode>-1</errorcode>', $this->request($edit, $change + ['jobOrderID' => $id]));
        }
        self::assertSame($before, $this->state());
        self::assertStringContainsString('HiddenRole', $this->request($edit, $change + ['jobOrderID' => '9102'], ['joborders.hidden' => 400]));
        $general = ['m' => 'candidates', 'a' => 'addActivity', 'candidateID' => '9101', 'jobOrderID' => '-1'];
        self::assertStringNotContainsString('VisibleRole', $this->request($general, [], ['joborders' => 0]));
        $this->request($general, ['regardingID' => '-1', 'candidateID' => '9101', 'activityNote' => 'General note'] + $post, ['joborders' => 0]);
        self::assertSame('1', $mySQLConnection->query("SELECT COUNT(*) FROM activity WHERE notes='General note' AND joborder_id IS NULL")->fetch_row()[0]);
    }

    public function testRelatedModalsValidateAccessAndFilterSelections(): void
    {
        foreach (['addEditImage', 'createAttachment', 'show_questionnaire'] as $action)
        {
            $this->denied($this->request(['m' => 'candidates', 'a' => $action, 'candidateID' => '9101'], [], ['candidates.show' => 0]));
        }
        $this->denied($this->request(['m' => 'companies', 'a' => 'createAttachment', 'companyID' => '9101'], [], ['companies.show' => 0]));
        $duplicate = ['m' => 'candidates', 'a' => 'linkDuplicate'];
        $acl = ['candidates.duplicates' => 400];
        $this->denied($this->request($duplicate + ['candidateID' => '9102'], [], $acl));
        $this->denied($this->request($duplicate + ['candidateID' => 'invalid " data-attr'], [], $acl));
        $body = $this->request($duplicate + ['candidateID' => '9101'], [], $acl);
        self::assertStringContainsString('OtherPerson', $body);
        self::assertStringNotContainsString('HiddenPerson', $body);
        self::assertStringContainsString('HiddenPerson', $this->request($duplicate + ['candidateID' => '9101'], [], $acl + ['candidates.hidden' => 400]));
        foreach (['considerCandidateSearch', 'addCandidateModal', 'createAttachment'] as $action)
        {
            $get = ['m' => 'joborders', 'a' => $action];
            $this->denied($this->request($get + ['jobOrderID' => '9102']));
            $this->denied($this->request($get, ['jobOrderID' => '9102', 'wildCardString' => 'Sample']));
        }
        $this->denied($this->request(['m' => 'candidates', 'a' => 'considerForJobSearch', 'candidateID' => '9101'], [], ['joborders' => 0]));
        $this->denied($this->request(['m' => 'joborders', 'a' => 'considerCandidateSearch', 'jobOrderID' => '9101'], [], ['candidates' => 0]));
    }

    public function testActivitiesGridDoesNotExposeRestrictedJobOrParent(): void
    {
        global $mySQLConnection;
        // A contact tooltip legitimately names its own company. Keep that distinct from the job's company.
        $mySQLConnection->query("INSERT INTO company (company_id, name) VALUES (9102, 'ContactEmployer')");
        $mySQLConnection->query("UPDATE contact SET company_id=9102 WHERE contact_id=9101");
        $mySQLConnection->query("INSERT INTO activity (data_item_type,data_item_id,joborder_id,type,notes,date_occurred,entered_by)
            VALUES (100,9101,9102,400,'CandidateNote',NOW(),9100),
                   (300,9101,9102,400,'ContactNote',NOW(),9100),
                   (100,9102,9101,400,'HiddenNote',NOW(),9100)");
        $get = ['m' => 'activity'];
        $body = $this->request($get);
        self::assertStringContainsString('CandidateNote', $body);
        self::assertStringContainsString('ContactNote', $body);
        self::assertStringNotContainsString('HiddenNote', $body);
        self::assertStringNotContainsString('HiddenRole', $body);
        self::assertStringNotContainsString('SampleFirm', $body);
        self::assertStringContainsString('HiddenRole', $this->request($get, [], ['joborders.hidden' => 400]));
        $body = $this->request($get, [], ['contacts.show' => 0, 'candidates.show' => 0]);
        self::assertStringNotContainsString('CandidateNote', $body);
        self::assertStringNotContainsString('ContactNote', $body);
    }

    public function testActivitiesCanBeBrowsedByDateInTheUsersTimeZone(): void
    {
        global $mySQLConnection;
        $get = ['m' => 'activity', 'a' => 'viewByDate', 'getback' => 'getback',
            'startMonth' => '1', 'startDay' => '31', 'startYear' => '2026',
            'endMonth' => '1', 'endDay' => '31', 'endYear' => '2026'];
        foreach ([-3, 0, 5] as $offset)
        {
            $mySQLConnection->query('DELETE FROM activity');
            foreach (['DayBeforeNote' => '2026-01-30 23:59:59', 'FirstSecondNote' => '2026-01-31 00:00:00',
                'LastSecondNote' => '2026-01-31 23:59:59', 'DayAfterNote' => '2026-02-01 00:00:00'] as $note => $userTime)
            {
                $mySQLConnection->query("INSERT INTO activity (data_item_type,data_item_id,type,notes,date_occurred,entered_by)
                    VALUES (100,9101,400,'$note',DATE_SUB('$userTime', INTERVAL $offset HOUR),9100)");
            }
            $body = $this->request($get, timeZoneOffset: $offset);
            self::assertStringContainsString('FirstSecondNote', $body, "Offset $offset");
            self::assertStringContainsString('LastSecondNote', $body, "Offset $offset");
            self::assertStringNotContainsString('DayBeforeNote', $body, "Offset $offset");
            self::assertStringNotContainsString('DayAfterNote', $body, "Offset $offset");
        }
    }

    public function testTodayAndYesterdayLinksUseTheUsersDate(): void
    {
        foreach ([-24, 0, 24] as $offset)
        {
            $body = $this->request(['m' => 'activity'], timeZoneOffset: $offset);
            foreach (['Today' => $offset, 'Yesterday' => $offset - 24] as $label => $hours)
            {
                [$month, $day] = explode('-', date('n-j', strtotime("$hours hours")));
                self::assertMatchesRegularExpression(
                    "/startMonth=$month&amp;startDay=$day&amp;[^>]*>$label</", $body, "Offset $offset"
                );
            }
        }
    }
}
