<?php
include_once(LEGACY_ROOT . '/lib/RecruitmentRequirements.php');
$requirements = new RecruitmentRequirements();
if (!$company || $company < 1 || !$requirements->can('companies.show') || !$requirements->can('joborders.show') ||
    ($contact && !$requirements->can('contacts.show'))) return;
$canEdit = ($job && $requirements->can('joborders.edit', ACCESS_LEVEL_EDIT)) ||
    $requirements->can('companies.edit', ACCESS_LEVEL_EDIT) ||
    ($contact && empty($this->data['leftCompany']) && $requirements->can('contacts.edit', ACCESS_LEVEL_EDIT));
$canInstruct = $requirements->can('joborders.edit', ACCESS_LEVEL_EDIT);
try { $after = isset($_GET['beforeRequirement']) ? RecruitmentRequirements::id($_GET['beforeRequirement']) : 0; }
catch (InvalidArgumentException $e) { $after = 0; }
if ($job) $after = 0;
$rows = $requirements->forCompany($company,$contact,$job,$after);
$more = count($rows) > 25;
if ($more) array_pop($rows);
$endpoint = Template::escapeAttr(CATSUtility::getIndexName().'?m=companies&a=requirement');
$today = DateUtility::getAdjustedDate('Y-m-d');
$token = Template::escapeAttr($_SESSION['CATS']->getCSRFToken());
$parentType = $contact ? DATA_ITEM_CONTACT : DATA_ITEM_COMPANY;
$parentID = $contact ?: $company;
$parentURL = TasksUI::parentURL($job ? DATA_ITEM_JOBORDER : $parentType, $job ?: $parentID);
$view = $_GET['requirementView'] ?? '';
$selected = $_GET['selectedRequirement'] ?? '';
$selectedRow = null;
foreach ($rows as $candidate)
    if ((string)$candidate['requirement_id'] === $selected) $selectedRow = $candidate;
// Locate the authorised exact row if the original page composition has changed.
if (!$selectedRow && !$job && is_string($selected) && $selected !== '')
{
    try
    {
        $exact = $requirements->forCompany($company, $contact, null, 0, RecruitmentRequirements::id($selected));
        if ($exact) { $selectedRow = $exact[0]; array_unshift($rows, $selectedRow); }
    }
    catch (Throwable $error) { }
}
if (!$rows && (!$canEdit || ($job && (!$canInstruct || $this->data['isSpeculative'])))) return;
$canIdentify = $canEdit && !$job;
$canDirect = $job && !$rows && !$this->data['isSpeculative'] && $canInstruct;
$showIdentify = $canIdentify && $view === 'identify';
$people = ($showIdentify || $canDirect || ($selectedRow && in_array($view, array('instruct','correct'), true)))
    ? ((new Users())->getSelectList() ?? array()) : array();
$matchingJobs = $selectedRow && $view === 'instruct' && $requirements->canEdit($selectedRow) && $canInstruct
    ? $requirements->jobChoices($company) : array();
$taskOptions = ($showIdentify || ($selectedRow && $view === 'edit' && $requirements->canEdit($selectedRow))) ?
    (new Tasks())->getAll(array('dataItemType'=>$parentType,'dataItemID'=>$parentID,'openOnly'=>true)) : array();
$linkedTasks = $requirements->linkedTasks($rows);
$assignees = $requirements->taskAssignees($linkedTasks);
$viewURL = static function ($view, $id = null) use ($parentURL,$after) {
    return Template::escapeAttr($parentURL . ($after ? '&beforeRequirement=' . $after : '') .
        '&requirementView=' . $view . ($id ? '&selectedRequirement=' . $id : '') .
        ($id ? '#requirement-' . $id : '#recruitment-requirements'));
};
$taskSelect = static function ($edit = false) use ($taskOptions) {
    if (!$taskOptions && !$edit) return;
?>
<label class="form-label">Follow-up Task
    <select class="form-select form-select-sm" name="taskID">
        <?php if ($edit): ?><option value="keep">Keep current follow-up</option><?php endif; ?>
        <option value="">None</option>
        <?php foreach ($taskOptions as $task): ?>
        <option value="<?php echo (int)$task['taskID']; ?>"><?php echo Template::escapeHtml($task['title']); ?></option>
        <?php endforeach; ?>
    </select>
</label>
<?php };
$creditName = static function ($name, $id) {
    if (!$id) return 'Unknown';
    return trim((string)$name) ?: 'User #'.(int)$id;
};
$hidden = static function ($row = null) use ($token,$company,$contact,$job,$after) {
?>
<input type="hidden" name="csrfToken" value="<?php echo $token; ?>">
<input type="hidden" name="companyID" value="<?php echo (int) $company; ?>">
<?php if ($after): ?><input type="hidden" name="beforeRequirement" value="<?php echo (int)$after; ?>"><?php endif; ?>
<?php if ($contact): ?><input type="hidden" name="contactID" value="<?php echo (int) $contact; ?>"><?php endif; ?>
<?php if ($job): ?><input type="hidden" name="returnJobID" value="<?php echo (int) $job; ?>"><?php endif; ?>
<?php if ($row): ?>
<input type="hidden" name="requirementID" value="<?php echo (int) $row['requirement_id']; ?>">
<input type="hidden" name="revision" value="<?php echo (int) $row['revision']; ?>">
<?php else: ?><input type="hidden" name="createKey" value="<?php echo bin2hex(random_bytes(32)); ?>"><?php endif; ?>
<?php }; ?>
<section class="card mb-2" id="recruitment-requirements">
<div class="card-header"><h2 class="h6 mb-0"><?php echo $job ? 'Client instruction' : 'Recruitment requirements'; ?></h2></div>
<div class="card-body">
<?php foreach ($rows as $row):
    $id = (int) $row['requirement_id'];
    $open = $row['disposition'] === 'open';
    $closed = $row['disposition'] === 'closed';
    $editRow = $requirements->canEdit($row);
    $instruct = $editRow && $canInstruct && ($open || $closed) && !$row['joborder_id'];
    $correct = $requirements->canCorrect($row);
    $selectedView = $selectedRow && $id == $selectedRow['requirement_id'] ? $view : '';
    $instructionDate = $row['instruction_date'] ?: $today;
?>
<details class="border-bottom py-2" tabindex="-1" id="requirement-<?php echo $id; ?>"<?php if ($selectedView) echo ' open'; ?>>
<summary><?php echo Template::escapeHtml($row['brief']); ?> · <?php echo Template::escapeHtml(ucfirst($row['disposition'])); ?><?php if ($row['qualified_at']): ?> · Qualified<?php endif; ?></summary>
<?php if ($row['identified_at']): ?>
<p class="small mb-1">Identified <?php echo Template::escapeHtml(TaskPresentation::dateTime($row['identified_at'])); ?> by <?php echo Template::escapeHtml($creditName($row['originator_name'], $row['originator'])); ?></p>
<?php endif; ?>
<?php if ($row['instruction_date']): ?>
<p class="small mb-1">Instruction received <?php echo Template::escapeHtml(TaskPresentation::date($row['instruction_date'])); ?>
    · Won by <?php echo Template::escapeHtml($creditName($row['acquirer_name'], $row['acquirer'])); ?></p>
<?php if ($row['identified_at'] && $row['instruction_date'] < DateUtility::getAdjustedDate('Y-m-d', strtotime($row['identified_at']))): ?>
<p class="alert alert-warning py-1 mb-2">The client instruction predates recorded identification.</p>
<?php endif; ?>
<?php endif; ?>
<?php if (!$job && $row['joborder_id']): ?>
<p class="small mb-1"><a href="<?php echo Template::escapeAttr(TasksUI::parentURL(DATA_ITEM_JOBORDER,$row['joborder_id'])); ?>"><?php echo Template::escapeHtml($row['job_title']); ?></a></p>
<?php endif; ?>
<?php if ($followUp = $requirements->linkedTask($row, $linkedTasks)): ?>
<p class="small mb-1">Follow-up <a href="<?php echo Template::escapeAttr(CATSUtility::getIndexName().'?m=tasks&a=show&taskID='.(int)$followUp['taskID']); ?>"><?php echo Template::escapeHtml($followUp['title']); ?></a>
    · <?php echo Template::escapeHtml($followUp['assignedTo'] ? $creditName($assignees[$followUp['assignedTo']] ?? '', $followUp['assignedTo']) : 'Unassigned'); ?> · <?php echo Template::escapeHtml(Tasks::getStatuses()[$followUp['status']] . ($followUp['dueDate'] ? ' · ' . TaskPresentation::date($followUp['dueDate']) : '')); ?></p>
<?php endif; ?>
<?php if (!$job && $selectedRow && $id == $selectedRow['requirement_id'] && isset($_GET['requirementOffer'])):
    include_once(LEGACY_ROOT . '/lib/RequirementFollowUp.php');
    include LEGACY_ROOT . '/modules/companies/RequirementFollowUp.tpl';
endif; ?>
<?php if ($activity = $requirements->linkedActivity($row)):
    $activityLabel = Template::escapeHtml($activity['typeDescription'].' · '.$activity['dateCreated']); ?>
<p class="small mb-1">Originating Activity
<?php if ((int)$activity['dataItemType'] === DATA_ITEM_CONTACT): ?>
<a href="<?php echo Template::escapeAttr(TasksUI::parentURL(DATA_ITEM_CONTACT,$activity['dataItemID']).'#activityDate'.(int)$activity['activityID']); ?>"><?php echo $activityLabel; ?></a>
<?php else: echo $activityLabel; endif; ?>
</p>
<?php endif; ?>
<a class="btn btn-outline-secondary btn-sm" href="<?php echo $viewURL('history',$id); ?>">History</a>
<?php if ($selectedView === 'history'):
    $history = $requirements->getHistory($id);
    include LEGACY_ROOT . '/modules/companies/RequirementHistory.tpl';
endif; ?>
<?php if ($editRow && $open && $selectedView === 'edit'): ?>
<form method="post" action="<?php echo $endpoint; ?>" class="my-2"><?php $hidden($row); ?>
<label class="form-label">Requirement <input class="form-control form-control-sm" name="brief" maxlength="255" value="<?php echo Template::escapeAttr($row['brief']); ?>" required></label>
<?php $taskSelect(true); ?>
<button class="btn btn-outline-primary btn-sm" name="operation" value="edit">Save details</button>
<a class="btn btn-outline-secondary btn-sm" href="<?php echo $viewURL('details',$id); ?>">Cancel</a></form>
<?php elseif ($editRow && ($open || $closed)): ?>
<?php if ($open): ?>
<a class="btn btn-outline-primary btn-sm" href="<?php echo $viewURL('edit',$id); ?>">Edit details</a>
<?php endif; ?>
<form method="post" action="<?php echo $endpoint; ?>" class="d-inline-block my-1"><?php $hidden($row); ?>
<?php if ($open && !$row['qualified_at']): ?><button class="btn btn-outline-primary btn-sm" name="operation" value="qualify" title="Client confirmed a specific need and agreed a next step">Mark qualified</button><?php endif; ?>
<button class="btn btn-outline-secondary btn-sm" name="operation" value="<?php echo $open ? 'close' : 'reopen'; ?>"><?php echo $open ? 'Close requirement' : 'Reopen requirement'; ?></button></form>
<?php endif; ?>
<?php if ($instruct && $selectedView !== 'edit'): ?>
<a class="btn btn-outline-primary btn-sm" href="<?php echo $viewURL('instruct',$id); ?>">Record instruction</a>
<?php if ($selectedView === 'instruct'): ?>
<?php if ($requirements->canCreateJob() && !$row['joborder_id']): ?>
<a class="btn btn-sm btn-primary my-2" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName().'?m=joborders&a=add&selected_company_id='.(int)$company.'&requirementID='.$id); ?>">Create Job Order</a>
<?php elseif (!empty($_SESSION['hooks']['JO_ON_ADD'])): ?>
<p class="small mb-2">Create the Job Order through normal Job Add, then return here to link it.</p>
<?php endif; ?>
<?php if ($matchingJobs): ?>
<form action="<?php echo $endpoint; ?>" method="post"><?php $hidden($row); ?>
<label class="form-label">Existing Job Order
<select name="jobOrderID" class="form-select form-select-sm" required><option value="">Select Job Order</option>
<?php foreach ($matchingJobs as $choice): if ($row['joborder_id'] && $row['joborder_id'] != $choice['joborder_id']) continue; ?><option value="<?php echo (int)$choice['joborder_id']; ?>"><?php echo Template::escapeHtml($choice['title']); ?></option><?php endforeach; ?>
</select></label>
<?php include LEGACY_ROOT.'/modules/companies/RequirementCredit.tpl'; ?>
<button class="btn btn-sm btn-primary" name="operation" value="instruct">Link and record instruction</button></form>
<?php else: ?><p class="small text-body-secondary">No available Job Orders.</p><?php endif; ?>
<?php endif; endif; ?>
<?php if ($correct && ($row['disposition'] !== 'void' || $row['joborder_id'] || $row['qualified_at']) && $selectedView !== 'edit'): ?>
<a class="btn btn-outline-secondary btn-sm" href="<?php echo $viewURL('correct',$id); ?>">Correct record</a>
<?php if ($selectedView === 'correct'): ?>
<form method="post" action="<?php echo $endpoint; ?>"><?php $hidden($row); ?>
<label class="form-label">Reason <input class="form-control form-control-sm" name="reason" required maxlength="192"></label>
<?php if ($row['qualified_at']): ?><button class="btn btn-sm btn-outline-secondary" name="operation" value="unqualify">Remove mistaken qualification</button><?php endif; ?>
<?php if ($row['disposition'] !== 'void'): ?><button class="btn btn-sm btn-outline-secondary" name="operation" value="void">Void mistaken <?php echo $row['instruction_date'] ? 'instruction' : 'requirement'; ?></button><?php endif; ?></form>
<?php if ($row['joborder_id']): ?>
<form action="<?php echo $endpoint; ?>" method="post"><?php $hidden($row); ?><label class="form-label">Reason <input class="form-control form-control-sm" name="reason" required maxlength="192"></label>
<label class="form-label">Correct Job Order ID <input class="form-control form-control-sm" type="number" min="1" name="jobOrderID" required value="<?php echo (int)$row['joborder_id']; ?>"></label>
<?php $retainedContributor = $requirements->retainedCredit($row);
include LEGACY_ROOT.'/modules/companies/RequirementCredit.tpl'; unset($retainedContributor); ?><button class="btn btn-sm btn-primary" name="operation" value="correct">Correct instruction</button></form>
<?php endif; endif; endif; ?>
</details>
<?php endforeach; ?>
<?php if ($more): ?><a href="<?php echo Template::escapeAttr($parentURL.'&beforeRequirement='.(int)end($rows)['requirement_id'].'#recruitment-requirements'); ?>">Older requirements</a><?php endif; ?>
<?php if ($canIdentify && !$showIdentify): ?>
<a class="btn btn-outline-primary btn-sm mt-2" href="<?php echo $viewURL('identify'); ?>">Record requirement</a>
<?php endif; ?>
<?php if ($showIdentify || $canDirect): ?>
<details class="mt-2"<?php if ($showIdentify) echo ' open'; ?>><summary><?php echo $job ? 'Record direct instruction' : 'Record requirement'; ?></summary>
<form action="<?php echo $endpoint; ?>" method="post" class="mt-2"><?php $hidden(); ?>
<?php if ($job): ?><input type="hidden" name="jobOrderID" value="<?php echo (int)$job; ?>">
<?php $instructionDate=$today; include LEGACY_ROOT.'/modules/companies/RequirementCredit.tpl'; ?>
<?php else: ?>
<label class="form-label">Prospective role or requirement <input class="form-control form-control-sm" name="brief" required maxlength="255"></label>
<label class="form-label">Identified by <select class="form-select form-select-sm" name="originator"><option value="unknown">Unknown</option>
<?php foreach ($people as $person): ?><option value="<?php echo (int)$person['userID']; ?>" <?php if ($person['userID']==$_SESSION['CATS']->getUserID()) echo 'selected'; ?>><?php echo Template::escapeHtml(trim($person['firstName'].' '.$person['lastName'])); ?></option><?php endforeach; ?>
</select></label>
<label class="form-label">Originating Activity <select class="form-select form-select-sm" name="activityID"><option value="">None</option>
<?php foreach ($requirements->originatingActivities($company,$contact) as $activity): ?>
<option value="<?php echo (int)$activity['activityID']; ?>"><?php echo Template::escapeHtml($activity['typeDescription'].' · '.$activity['dateCreated']); ?></option><?php endforeach; ?></select></label>
<?php $taskSelect(); ?>
<?php endif; ?><button class="btn btn-sm btn-primary" name="operation" value="<?php echo $job ? 'direct' : 'identify'; ?>">Save <?php echo $job ? 'instruction' : 'requirement'; ?></button>
</form></details><?php endif; ?>
</div></section>
