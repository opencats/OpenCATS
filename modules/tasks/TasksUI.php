<?php
/* Native Task screens; all record and action authority remains in Tasks. */
include_once(LEGACY_ROOT . '/lib/Tasks.php');
include_once(LEGACY_ROOT . '/lib/DataGrid.php');
include_once(LEGACY_ROOT . '/modules/tasks/dataGrids.php');

class TasksUI extends UserInterface
{
    private $_homeReturn = array();

    public function __construct()
    {
        parent::__construct();
        $this->_moduleDirectory = 'tasks';
        $this->_moduleName = 'tasks';
        $this->_moduleTabText = 'Tasks*al=' . ACCESS_LEVEL_READ . '@tasks.list';
        $this->_subTabs = array(
            'My Tasks' => CATSUtility::getIndexName() . '?m=tasks',
            'All Accessible Tasks' => CATSUtility::getIndexName() . '?m=tasks&assignedTo=all',
            'Add Task' => CATSUtility::getIndexName() . '?m=tasks&a=add*al=' . ACCESS_LEVEL_EDIT . '@tasks.add'
        );
    }

    public function handleRequest()
    {
        $this->_homeReturn = array();
        if ($this->getAction() === 'quickAdd')
        {
            $this->quickAdd();
            return;
        }
        if ($this->getAction() === 'submissionFollowUp')
        {
            $this->submissionFollowUp();
            return;
        }
        if ($this->getAction() === 'requirementFollowUp')
        {
            $this->requirementFollowUp();
            return;
        }
        $tasks = new Tasks();
        $action = $this->getAction();
        $record = array();
        $error = '';
        $view = 'List';
        $permissions = array();
        try
        {
            if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() ||
                $this->getUserAccessLevel('tasks.show') < ACCESS_LEVEL_READ)
                throw new RuntimeException('Task access denied.');
            if (!is_string($action) || !in_array($action, array('', 'list', 'show', 'add', 'edit', 'complete', 'cancel', 'reopen', 'completeLog'), true))
                throw new InvalidArgumentException('Invalid Task action.');
            $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
            $writeAction = in_array($action, array('complete', 'cancel', 'reopen', 'completeLog'), true);
            if ($writeAction && !$post) throw new InvalidArgumentException('Task changes require POST.');
            if ($post && !in_array($action, array('add', 'edit', 'complete', 'cancel', 'reopen', 'completeLog'), true))
                throw new InvalidArgumentException('Invalid Task request.');
            if ($post && !$_SESSION['CATS']->isCSRFTokenValid($_POST['csrfToken'] ?? null))
                throw new RuntimeException('Invalid request token. Please reload the form.');

            $input = $post ? $_POST : $_GET;
            if (array_key_exists('returnTo', $input) || array_intersect_key($input,
                array_flip(array('homeView', 'homeFilter', 'homePage', 'homeContext'))))
            {
                if (($input['returnTo'] ?? null) !== 'home') throw new InvalidArgumentException('Invalid Task return destination.');
                $this->_homeReturn = TaskPresentation::homeReturnFields($input);
            }

            if (in_array($action, array('show', 'edit', 'complete', 'cancel', 'reopen', 'completeLog'), true))
            {
                $input = $post ? $_POST : $_GET;
                $id = $input['taskID'] ?? null;
                // Guard scalar shape before the legacy request helper casts to string.
                if ((!is_string($id) && !is_int($id)) || !$this->isRequiredIDValid('taskID', $input))
                    throw new InvalidArgumentException('Invalid Task ID.');
                $record = $tasks->get($id);
                if (empty($record)) throw new RuntimeException('Task unavailable.');
                $permissions = $tasks->getActionPermissions($id);
                $view = 'Show';
            }
            if ($action === 'add' || $action === 'edit')
            {
                if ($action === 'add' && $this->getUserAccessLevel('tasks.add') < ACCESS_LEVEL_EDIT)
                    throw new RuntimeException('Task creation denied.');
                if ($action === 'edit' && !$permissions['edit']) throw new RuntimeException('Task update denied.');
                $view = 'Form';
                if ($action === 'edit') $record['dueDate'] = TaskPresentation::date($record['dueDate']);
                if ($action === 'add')
                {
                    $record = array('title' => '', 'description' => '', 'dueDate' => '', 'status' => 'open',
                        'priority' => 'normal', 'purpose' => 'general', 'assignedTo' => $this->_userID,
                        'dataItemType' => '', 'dataItemID' => '', 'candidateJobOrderID' => '');
                    foreach (array('dataItemType', 'dataItemID', 'candidateJobOrderID') as $field)
                    {
                        if (isset($_GET[$field]))
                        {
                            if (!is_string($_GET[$field])) throw new InvalidArgumentException('Invalid Task association.');
                            $record[$field] = $_GET[$field];
                        }
                    }
                    $permissions = array('manage' => true);
                }
                if ($post)
                {
                    $values = $this->getFormValues($_POST);
                    // Preserve scalar input for correction. Never trust it for permission decisions.
                    $record = array_replace($record, $values);
                    if (isset($values['dueDate'])) $values['dueDate'] = TaskPresentation::parseDate($values['dueDate']);
                    if ($action === 'add') $id = $tasks->add($values);
                    else $tasks->update($id, $values);
                    $this->redirectToTask($id, 'saved');
                    return;
                }
            }
            elseif ($writeAction)
            {
                if (array_diff_key($_POST, array_flip(array('taskID', 'csrfToken', 'postback', 'returnTo', 'homeView', 'homeFilter', 'homePage', 'homeContext'))))
                    throw new InvalidArgumentException('Unexpected Task action fields.');
                $status = array('complete' => 'completed', 'completeLog' => 'completed', 'cancel' => 'cancelled', 'reopen' => 'open')[$action];
                $tasks->update($id, array('status' => $status));
                $this->redirectToTask($id, $action === 'completeLog' ? 'activity' : 'saved');
                return;
            }
            elseif ($action === '' || $action === 'list')
            {
                if ($this->getUserAccessLevel('tasks.list') < ACCESS_LEVEL_READ) throw new RuntimeException('Task listing denied.');
                $this->_template->assign('dataGrid', new TasksDataGrid(array('rangeStart' => 0, 'maxResults' => 15), 0));
            }
            if ($view === 'Show') $this->_template->assign('history', $tasks->getHistory($record['taskID']));
        }
        catch (InvalidArgumentException $e)
        {
            $error = $e->getMessage();
        }
        catch (RuntimeException $e)
        {
            $error = $e->getMessage();
            // Permission failures must not render a partially populated record/form.
            $view = 'Error';
            $record = array();
        }
        catch (Throwable $e)
        {
            $error = 'Unable to process the Task. Please try again.';
            $view = 'Error';
            $record = array();
        }
        if ($error !== '' && $view !== 'Form') $view = 'Error';
        $pipelineChoices = array();
        if ($view === 'Form')
        {
            try { $pipelineChoices = $tasks->getPipelineChoices($record['dataItemType'], $record['dataItemID']); }
            catch (InvalidArgumentException $e) { /* Invalid submitted associations stay editable. */ }
        }
        if ($view === 'Show' && isset($_GET['submissionReturn']))
        {
            include_once(LEGACY_ROOT . '/lib/SubmissionFollowUp.php');
            try
            {
                $entry = SubmissionFollowUp::get($_GET['submissionReturn'], 'task');
                if (in_array((int) $record['taskID'], array_map('intval', $entry['result']['taskIDs'] ?? array()), true))
                    $this->_template->assign('submissionBack', SubmissionFollowUp::originURL($entry['event']));
            }
            catch (Throwable $error) { /* Native Task Show is still available. */ }
        }
        if ($view === 'Show' && isset($_GET['requirementReturn']))
        {
            include_once(LEGACY_ROOT . '/lib/RequirementFollowUp.php');
            try
            {
                $entry = SubmissionFollowUp::get($_GET['requirementReturn'], 'requirement');
                $ids = $entry['result']['taskIDs'] ?? array();
                foreach ($entry['renderings'] ?? array() as $reviewed)
                    $ids = array_merge($ids, $reviewed);
                if (in_array((int) $record['taskID'], array_map('intval', $ids), true))
                {
                    $back = RequirementFollowUp::originURL($entry['event']);
                    $this->_template->assign('submissionBack', $back);
                    $this->_template->assign('submissionBackLabel', str_contains($back, '&a=show') ? 'Back to record' :
                        (str_contains($back, '?m=companies') ? 'Companies' : 'Home'));
                    if ($entry['state'] === 'ready')
                    {
                        // The choice may have changed since it was shown. Reopen only a current
                        // authorised qualification; the resumed form reads its choices again.
                        (new RecruitmentRequirements())->followUpContext($entry['event']);
                        $this->_template->assign('requirementResume', RequirementFollowUp::formURL($_GET['requirementReturn']));
                    }
                }
            }
            catch (Throwable $error) { }
        }
        $this->_template->assign('homeReturnFields', $this->_homeReturn);
        $this->_template->assign('pipelineChoices', $pipelineChoices);
        $this->_template->assign('activityTarget', $view === 'Show' && $this->getAction() === 'show' ? $tasks->getActivityTarget($record['taskID']) : array());
        $this->_template->assign('active', $this);
        $this->_template->assign('error', $error);
        $this->_template->assign('task', $record);
        $this->_template->assign('permissions', $permissions);
        $this->_template->assign('action', $action);
        $this->_template->assign('notice', is_string($_GET['notice'] ?? null) ? $_GET['notice'] : '');
        $this->_template->assign('users', $view === 'Error' ? array() : self::getUserChoices($record['assignedTo'] ?? null));
        $this->_template->display('./modules/tasks/' . $view . '.tpl');
    }

    private function submissionFollowUp()
    {
        include_once(LEGACY_ROOT . '/lib/SubmissionFollowUp.php');
        $tasks = new Tasks();
        $reference = $_GET['reference'] ?? null;
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn() ||
            $this->getUserAccessLevel('tasks.show') < ACCESS_LEVEL_READ)
        {
            $this->_template->assign('active', $this);
            $this->_template->assign('error', 'Task access denied.');
            $this->_template->display('./modules/tasks/Error.tpl');
            return;
        }
        $error = '';
        $result = null;
        $knownSource = false;
        $attempted = false;
        $record = null;
        $back = CATSUtility::getIndexName() . '?m=tasks&assignedTo=all';
        try
        {
            $entry = SubmissionFollowUp::get($reference, 'task');
            $event = $entry['event'];
            $knownSource = true;
            $back = SubmissionFollowUp::originURL($event);
            if ($post)
            {
                if (!$_SESSION['CATS']->isCSRFTokenValid($_POST['csrfToken'] ?? null))
                    throw new RuntimeException('Please reopen the follow-up form.');
                if (isset($_POST['dismiss']))
                {
                    if ($_POST['dismiss'] !== '1') throw new InvalidArgumentException('Invalid Task request.');
                    if ($entry['state'] === 'ready')
                    {
                        $claim = SubmissionFollowUp::claim($reference, 'task');
                        if (!empty($claim['newClaim'])) SubmissionFollowUp::finish($reference, 'task', array());
                    }
                    CATSUtility::transferURL($back);
                    return;
                }
            }
            if ($entry['state'] !== 'ready')
            {
                $result = $entry['result'] ?? array();
                if ($entry['state'] === 'claimed')
                    $error = 'Submission recorded. We could not confirm the Task was saved. Check the Tasks on this record or All Accessible Tasks before trying again.';
            }
            else
            {
                $context = $tasks->submissionContext($event);
                $matches = $tasks->submissionMatches($event);
                if ($matches)
                {
                    $result = array('saved' => false, 'taskIDs' => array_column($matches, 'taskID'));
                    SubmissionFollowUp::finish($reference, 'task', $result);
                }
                else
                {
                    $next = SubmissionFollowUp::suggestedDueDate($event['eventDate']);
                    $record = array_replace(Tasks::getDefaults(), array('title' => 'Ask the client for feedback',
                        'description' => '', 'assignedTo' => (string) $_SESSION['CATS']->getUserID(),
                        'dueDate' => TaskPresentation::date($next), 'purpose' => 'submission_feedback'));
                    if ($post)
                    {
                        try
                        {
                            $fields = array('title', 'description', 'dueDate', 'priority', 'assignedTo');
                            if (array_diff_key($_POST, array_flip(array_merge($fields, array('csrfToken')))))
                                throw new InvalidArgumentException('Invalid Task details.');
                            $values = array();
                            foreach ($fields as $field)
                            {
                                if (!is_string($_POST[$field] ?? null)) throw new InvalidArgumentException('Invalid Task details.');
                                $values[$field] = $_POST[$field];
                            }
                            $record = array_replace($record, $values);
                            if ($values['assignedTo'] === 'unavailable')
                                throw new InvalidArgumentException('Choose another recruiter or Unassigned.');
                            $values['dueDate'] = TaskPresentation::parseDate($values['dueDate']);
                        }
                        catch (InvalidArgumentException $invalid)
                        {
                            $error = $invalid->getMessage();
                        }
                        if ($error === '')
                        {
                            $claim = SubmissionFollowUp::claim($reference, 'task');
                            if (empty($claim['newClaim'])) $result = $claim['result'] ?? array();
                            else
                            {
                                if (!$_SESSION['CATS']->isCSRFTokenValid($_POST['csrfToken'] ?? null))
                                    throw new RuntimeException('Please reopen the follow-up form.');
                                $attempted = true;
                                $result = $tasks->addSubmissionFollowUp($event, $values);
                                if (!empty($result['retry']))
                                {
                                    $error = 'Submission recorded. ' . $result['message'];
                                    $matches = $tasks->submissionMatches($event);
                                    if ($matches)
                                    {
                                        $result = array('saved' => false, 'taskIDs' => array_column($matches, 'taskID'));
                                        SubmissionFollowUp::finish($reference, 'task', $result);
                                    }
                                    else
                                    {
                                        $reference = SubmissionFollowUp::retry($reference, $claim);
                                        $result = null;
                                    }
                                }
                                else
                                {
                                    SubmissionFollowUp::finish($reference, 'task', $result);
                                    if (!empty($result['review']))
                                        $error = 'Submission recorded. Review the Tasks on this record before arranging another follow-up.';
                                    elseif (!empty($result['taskIDs']))
                                    {
                                        $destination = SubmissionFollowUp::originURL($event, $reference);
                                        if (str_contains($destination, 'submissionResult='))
                                        {
                                            CATSUtility::transferURL($destination);
                                            return;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        catch (Throwable $failure)
        {
            $record = null;
            if (is_array($result) && array_key_exists('saved', $result) && !empty($result['taskIDs']))
            {
                // A confirmed result survives an unavailable continuation or refresh.
                $error = '';
            }
            else
            {
                $error = ($knownSource ? 'Submission recorded. ' : '') .
                    (!empty($result['retry']) ? 'Follow-up Task could not be saved. ' :
                        ($attempted ? 'We could not confirm the Task was saved. ' : 'Follow-up is unavailable. ')) .
                    'Check the Tasks on this record or All Accessible Tasks before trying again.';
                $result = array();
            }
        }

        $this->_template->assign('active', $this);
        $this->_template->assign('error', $error);
        $this->_template->assign('submissionBack', $back);
        $this->_template->assign('submissionReference', is_string($reference) ? $reference : '');
        $this->_template->assign('users', self::getUserChoices());
        if ($result === null && $record !== null)
        {
            $this->_template->assign('action', 'add');
            $this->_template->assign('task', $record);
            $this->_template->assign('submissionContext', $context);
            $this->_template->assign('permissions', array('manage' => true));
            $this->_template->display('./modules/tasks/Form.tpl');
        }
        else
        {
            try { $readable = $tasks->getByIDs($result['taskIDs'] ?? array()); }
            catch (Throwable $failure) { $readable = array(); }
            $this->_template->assign('saved', !empty($result['saved']));
            $this->_template->assign('matches', $readable);
            $this->_template->display('./modules/tasks/SubmissionFollowUp.tpl');
        }
    }

    private function requirementFollowUp()
    {
        include_once(LEGACY_ROOT . '/lib/RequirementFollowUp.php');
        $reference = $_GET['reference'] ?? null;
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        $back = CATSUtility::getIndexName() . '?m=companies';
        $backLabel = 'Companies';
        $error = '';
        $result = null;
        $context = null;
        $record = null;
        $attempted = false;
        try
        {
            $entry = SubmissionFollowUp::get($reference, 'requirement');
            $event = $entry['event'];
            $back = RequirementFollowUp::originURL($event);
            $backLabel = str_contains($back, '&a=show') ? 'Back to record' : (str_contains($back, '?m=companies') ? 'Companies' : 'Home');
            if ($post && !$_SESSION['CATS']->isCSRFTokenValid($_POST['csrfToken'] ?? null))
                throw new RuntimeException('Please reopen the follow-up form.');
            if ($post && isset($_POST['dismiss']))
            {
                if ($_POST['dismiss'] !== '1') throw new InvalidArgumentException('Invalid Task request.');
                $claim = SubmissionFollowUp::claim($reference, 'requirement');
                if (!empty($claim['newClaim'])) SubmissionFollowUp::finish($reference, 'requirement', array('dismissed' => true));
                CATSUtility::transferURL($back);
                return;
            }
            if ($entry['state'] !== 'ready')
            {
                $result = $entry['result'] ?? array();
                if ($entry['state'] === 'claimed') $error = 'We could not confirm the Task was saved. Review the requirement before continuing.';
            }
            else
            {
                $requirements = new RecruitmentRequirements();
                $context = $requirements->followUpContext($event);
                $record = array_replace(Tasks::getDefaults(), array('title' => 'Follow up with the client',
                    'description' => '', 'assignedTo' => (string) $_SESSION['CATS']->getUserID(), 'dueDate' => '',
                    'purpose' => 'relationship_follow_up'));
                if ($context['linked'])
                {
                    $result = array('saved' => false, 'taskIDs' => array_column($context['matches'], 'taskID'));
                    SubmissionFollowUp::finish($reference, 'requirement', $result);
                }
                elseif ($post)
                {
                    $selected = null;
                    $values = array();
                    try
                    {
                        if (isset($_POST['linkTask']))
                        {
                            if (array_diff_key($_POST, array_flip(array('linkTask', 'csrfToken', 'rendering'))))
                                throw new InvalidArgumentException('Invalid Task request.');
                            $selected = RecruitmentRequirements::id($_POST['linkTask']);
                        }
                        else
                        {
                            $fields = array('title', 'description', 'dueDate', 'priority', 'assignedTo');
                            if (array_diff_key($_POST, array_flip(array_merge($fields, array('csrfToken', 'rendering')))))
                                throw new InvalidArgumentException('Invalid Task details.');
                            foreach ($fields as $field)
                            {
                                if (!is_string($_POST[$field] ?? null)) throw new InvalidArgumentException('Invalid Task details.');
                                $values[$field] = $_POST[$field];
                            }
                            $record = array_replace($record, $values);
                            if ($values['assignedTo'] === 'unavailable')
                                throw new InvalidArgumentException('Choose another recruiter or Unassigned.');
                            $values['dueDate'] = TaskPresentation::parseDate($values['dueDate']);
                            if (!$values['dueDate']) throw new InvalidArgumentException('Choose the agreed follow-up date.');
                        }
                        $reviewed = SubmissionFollowUp::reviewedRequirementChoices($entry, $_POST['rendering'] ?? null);
                        if ($selected !== null && !in_array($selected, $reviewed, true))
                            throw new InvalidArgumentException('Choose a current follow-up.');
                    }
                    catch (InvalidArgumentException $invalid) { $error = $invalid->getMessage(); }
                    if ($error === '')
                    {
                        $claim = SubmissionFollowUp::claim($reference, 'requirement', array('reviewedTasks' => $reviewed));
                        if (empty($claim['newClaim'])) $result = $claim['result'] ?? array();
                        else
                        {
                            if (!$_SESSION['CATS']->isCSRFTokenValid($_POST['csrfToken'] ?? null))
                                throw new RuntimeException('Please reopen the follow-up form.');
                            $attempted = true;
                            // The claim reacquires the session; create a fresh model for authorization.
                            $result = (new RecruitmentRequirements())->confirmFollowUp($event, $values, $selected, $claim['binding']['reviewedTasks']);
                            if (!empty($result['retry']))
                            {
                                $error = $result['message'];
                                $context = (new RecruitmentRequirements())->followUpContext($event);
                                $reference = SubmissionFollowUp::retryRequirement($reference, $claim);
                                $result = null;
                            }
                            else
                            {
                                SubmissionFollowUp::finish($reference, 'requirement', $result);
                                $destination = RequirementFollowUp::originURL($event, $reference);
                                if (!empty($result['taskIDs']) && str_contains($destination, 'requirementOffer='))
                                {
                                    CATSUtility::transferURL($destination);
                                    return;
                                }
                                if (!empty($result['review'])) $error = 'The requirement or its follow-up has changed. Review the current record.';
                            }
                        }
                    }
                }
            }
        }
        catch (Throwable $failure)
        {
            $context = null;
            $record = null;
            if (empty($result['taskIDs']))
            {
                if (!empty($result['retry']))
                    $error = 'Follow-up Task could not be saved. Review the current requirement.';
                else
                    $error = $attempted ? 'We could not confirm the Task was saved. Review the current requirement.' :
                        'Follow-up is unavailable. Review the current requirement.';
            }
        }
        $this->_template->assign('active', $this);
        $this->_template->assign('error', $error);
        $this->_template->assign('submissionBack', $back);
        $this->_template->assign('requirementReference', is_string($reference) ? $reference : '');
        $this->_template->assign('submissionBackLabel', $backLabel);
        $this->_template->assign('users', self::getUserChoices());
        if ($result === null && $context && $record && $context['canCreate'])
        {
            $this->_template->assign('action', 'add');
            $this->_template->assign('task', $record);
            $this->_template->assign('requirementRendering', SubmissionFollowUp::reviewRequirementChoices($reference, $context['matches']));
            $this->_template->assign('requirementContext', $context);
            $this->_template->assign('requirementChoiceUsers', (new RecruitmentRequirements())->taskAssignees($context['matches']));
            $this->_template->assign('permissions', array('manage' => true));
            $this->_template->display('./modules/tasks/Form.tpl');
        }
        else
        {
            if ($result === null && $context && !$context['linked'])
            {
                $this->_template->assign('requirementRendering', SubmissionFollowUp::reviewRequirementChoices($reference, $context['matches']));
                $this->_template->assign('requirementLinkContext', $context);
                $this->_template->assign('requirementChoiceUsers', (new RecruitmentRequirements())->taskAssignees($context['matches']));
            }
            $matches = array();
            try
            {
                if (isset($event)) (new RecruitmentRequirements())->get($event['requirementID']);
                $matches = (new Tasks())->getByIDs($result['taskIDs'] ?? array());
            }
            catch (Throwable $failure) { }
            $this->_template->assign('result', $result ?? array());
            $this->_template->assign('matches', $matches);
            $this->_template->display('./modules/tasks/RequirementResult.tpl');
        }
    }

    private function quickAdd()
    {
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        try
        {
            if (!isset($_SESSION['CATS']) || !$_SESSION['CATS']->isLoggedIn())
                throw new RuntimeException('Task access denied.');
            if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', array('GET', 'POST'), true))
                throw new InvalidArgumentException('Invalid Task request.');
            if ($post && !$_SESSION['CATS']->isCSRFTokenValid($_POST['csrfToken'] ?? null))
                throw new RuntimeException('Invalid request token. Please reload the page.');
            $input = $post ? $_POST : $_GET;
            $tasks = new Tasks();
            $context = $tasks->getParentContext($input['dataItemType'] ?? null, $input['dataItemID'] ?? null, true);
            if ($post)
            {
                $values = $this->getFormValues($_POST);
                if (isset($values['dueDate'])) $values['dueDate'] = TaskPresentation::parseDate($values['dueDate']);
                $id = $tasks->add($values);
                // Saving and refreshing are distinct: a refresh failure must never invite a second add.
                try { $html = self::renderParentRows($context['type'], $context['id']); }
                catch (Throwable $e) { $html = null; }
                $this->sendTaskJSON(array('success' => true, 'taskID' => $id, 'html' => $html));
                return;
            }
            $this->_template->assign('context', $context);
            $this->_template->assign('task', array_replace(Tasks::getDefaults(), array('assignedTo' => $this->_userID)));
            $this->_template->assign('users', self::getUserChoices());
            $this->_template->assign('pipelineChoices', $tasks->getPipelineChoices($context['type'], $context['id']));
            $this->_template->display('./modules/tasks/QuickAdd.tpl');
        }
        catch (InvalidArgumentException | RuntimeException $e)
        {
            $this->sendTaskJSON(array('success' => false, 'message' => $e->getMessage()));
        }
        catch (Throwable $e)
        {
            $this->sendTaskJSON(array('success' => false, 'message' => 'Unable to process the Task. Please check your session and try again.'));
        }
    }

    protected function sendTaskJSON($response)
    {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function renderParentRows($type, $id)
    {
        $template = new Template();
        $template->assign('tasks', (new Tasks())->getAll(array('dataItemType' => $type, 'dataItemID' => $id, 'openOnly' => true)));
        $template->assign('users', self::getUserChoices());
        ob_start();
        try
        {
            $template->display('./modules/tasks/ParentRows.tpl');
            return ob_get_contents();
        }
        finally { ob_end_clean(); }
    }

    private function getFormValues($input)
    {
        $fields = array('title', 'description', 'dueDate', 'priority', 'status', 'purpose',
            'assignedTo', 'dataItemType', 'dataItemID', 'candidateJobOrderID');
        $values = array();
        foreach ($fields as $field)
        {
            if (!array_key_exists($field, $input)) continue;
            if (!is_string($input[$field])) throw new InvalidArgumentException('Invalid Task field: ' . $field . '.');
            $values[$field] = $input[$field];
        }
        $metadata = array('taskID', 'csrfToken', 'postback');
        if ($this->_homeReturn) $metadata = array_merge($metadata, array('returnTo', 'homeView', 'homeFilter', 'homePage', 'homeContext'));
        foreach ($input as $field => $value)
            if (!in_array($field, array_merge($fields, $metadata), true))
                throw new InvalidArgumentException('Unknown Task field.');
        return $values;
    }

    protected function redirectToTask($id, $notice)
    {
        if ($this->_homeReturn && $notice !== 'activity')
        {
            $parts = explode('#', TaskPresentation::homeReturnURI($this->_homeReturn), 2);
            CATSUtility::transferRelativeURI($parts[0] . '&taskNotice=saved' . (isset($parts[1]) ? '#' . $parts[1] : ''));
            return;
        }
        CATSUtility::transferRelativeURI('m=tasks&a=show&taskID=' . (int) $id . '&notice=' . $notice .
            ($this->_homeReturn ? '&' . http_build_query(array_merge(array('returnTo' => 'home'), $this->_homeReturn)) : ''));
    }

    public static function getUserChoices($retained = null)
    {
        $choices = array('' => 'Unassigned');
        foreach ((new Users())->getSelectList() as $user)
            $choices[$user['userID']] = trim($user['firstName'] . ' ' . $user['lastName']);
        if ($retained !== null && $retained !== '' && !isset($choices[$retained]))
        {
            $user = (new Users())->get($retained);
            $choices[$retained] = ($user['fullName'] ?? ('User #' . $retained)) . ' (inactive)';
        }
        return $choices;
    }

    public static function parentURL($type, $id)
    {
        return TaskPresentation::parentURL($type, $id);
    }

    /** Shared parent panel, called only after the parent screen's existing access checks. */
    public static function showForParent($type, $id)
    {
        if ($_SESSION['CATS']->getAccessLevel('tasks.list') < ACCESS_LEVEL_READ ||
            $_SESSION['CATS']->getAccessLevel('tasks.show') < ACCESS_LEVEL_READ) return;
        $template = new Template();
        $template->assign('taskRowsHTML', self::renderParentRows($type, $id));
        $template->assign('parentType', $type);
        $template->assign('parentID', $id);
        $template->display('./modules/tasks/Parent.tpl');
    }
}
