<?php

trait MaintenanceAccessSteps
{
    private $maintenanceUserID = null;
    private $maintenanceSchemaVersion = null;

    /** @Given maintenance is attempted by :account */
    public function setUpMaintenanceAccount(string $account): void
    {
        if ($account === 'anonymous')
        {
            $this->visitPath('/index.php?m=login');
            return;
        }

        $db = DatabaseConnection::getInstance();
        $username = 'maintenance-' . bin2hex(random_bytes(6));
        $password = 'opencats-test-security-903';
        $accessLevel = $account === 'non-administrator' ? ACCESS_LEVEL_EDIT : ACCESS_LEVEL_SA;
        $db->query(sprintf(
            'INSERT INTO user (user_name, email, password, access_level) VALUES (%s, %s, %s, %d)',
            $db->makeQueryString($username),
            $db->makeQueryString($username . '@example.test'),
            $db->makeQueryString(password_hash($password, PASSWORD_DEFAULT)),
            $accessLevel
        ));
        $this->maintenanceUserID = (int) $db->getLastInsertID();
        $this->loginSecurityUser($username, $password);
        if ($this->csrfToken === '')
        {
            throw new RuntimeException('The maintenance test account could not establish a CRM session.');
        }

        // Apply changes after login to exercise revocation of an existing session.
        $changes = [
            'downgraded' => 'access_level = ' . ACCESS_LEVEL_EDIT,
            'disabled' => 'access_level = ' . ACCESS_LEVEL_DISABLED,
            'deleted' => 'access_level = ' . ACCESS_LEVEL_DELETED,
            'forced-out' => 'force_logout = 1',
        ];
        if (isset($changes[$account]))
        {
            $db->query('UPDATE user SET ' . $changes[$account] . ' WHERE user_id = ' . $this->maintenanceUserID);
        }
        elseif ($account === 'missing')
        {
            $db->query('DELETE FROM user WHERE user_id = ' . $this->maintenanceUserID);
        }
    }

    /** @Given the locked installation has an unresolved snapshot schema version */
    public function useUnresolvedMaintenanceSchema(): void
    {
        require_once LEGACY_ROOT . '/lib/SchemaMigrationStatus.php';
        if (!file_exists(LEGACY_ROOT . '/INSTALL_BLOCK'))
        {
            throw new RuntimeException('The maintenance test requires a locked installation.');
        }

        $db = DatabaseConnection::getInstance();
        $schema = $db->getAssoc("SELECT version FROM module_schema WHERE name = 'install'");
        if (!isset($schema['version']) || (int) $schema['version'] !== SchemaMigrationStatus::getLatestInstallSchemaVersion())
        {
            throw new RuntimeException('The maintenance test requires a current test schema.');
        }

        $this->maintenanceSchemaVersion = (int) $schema['version'];
        // NULL represents a current schema imported from a snapshot. Maintenance finalises its
        // version without replaying historical migrations.
        $db->query("UPDATE module_schema SET version = NULL WHERE name = 'install'");
    }

    /** @When I submit maintenance at :url with :token CSRF protection */
    public function submitMaintenance(string $url, string $token): void
    {
        $post = ['performMaintenence' => 'yes'];
        if ($token === 'missing')
        {
            $post['csrfToken'] = '';
        }
        $this->iDoPOSTRequest($url, $post);
    }

    /** @When I run maintenance from the local CLI without a session */
    public function runUnauthenticatedCliMaintenance(): void
    {
        $code = <<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['performMaintenence'] = 'yes';
require './modules/install/ajax/maint.php';
PHP;
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($code) . ' 2>&1',
            $output, $status);
        if ($status !== 0)
        {
            throw new RuntimeException('CLI maintenance exited with status ' . $status . ': ' . implode("\n", $output));
        }
        $this->result = implode("\n", $output);
    }

    /** @Then maintenance should report :result */
    public function assertMaintenanceResult(string $result): void
    {
        $schema = DatabaseConnection::getInstance()->getAssoc("SELECT version FROM module_schema WHERE name = 'install'");
        $expectedVersion = $result === 'completed' ? $this->maintenanceSchemaVersion : null;
        $actualVersion = isset($schema['version']) ? (int) $schema['version'] : null;
        if (!$schema || $actualVersion !== $expectedVersion)
        {
            throw new RuntimeException('Unexpected install schema version after maintenance: ' . var_export($actualVersion, true)
                . '. Response: ' . substr((string) $this->result, 0, 400));
        }

        if ($result === 'completed')
        {
            if ($this->result !== '')
            {
                throw new RuntimeException('Expected an empty maintenance response. Received: ' . substr((string) $this->result, 0, 400));
            }
        }
        else
        {
            $this->theResponseShouldContain($result);
        }
    }

    /** @AfterScenario @maintenance-access */
    public function restoreMaintenanceFixtures(): void
    {
        $db = DatabaseConnection::getInstance();
        if ($this->maintenanceSchemaVersion !== null)
        {
            $db->query("UPDATE module_schema SET version = {$this->maintenanceSchemaVersion} WHERE name = 'install'");
        }
        if ($this->maintenanceUserID !== null)
        {
            $db->query("DELETE FROM user_login WHERE user_id = {$this->maintenanceUserID}");
            $db->query("DELETE FROM user WHERE user_id = {$this->maintenanceUserID}");
        }
    }
}
