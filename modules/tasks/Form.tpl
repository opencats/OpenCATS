<?php include './modules/tasks/Header.tpl'; ?>
<?php $requirementAssisted = !empty($this->requirementContext); $assisted = $requirementAssisted || !empty($this->submissionContext); ?>
<section class="card">
<div class="card-header"><h2 class="h6 mb-0"><?php echo $this->action === 'add' ? 'Add Task' : 'Edit Task'; ?></h2></div>
<div class="card-body">
<?php if ($requirementAssisted && ($this->requirementContext['matches'] || $this->requirementContext['replacement'])): ?>
<?php if ($this->requirementContext['matches']): ?><p>Existing follow-ups</p><?php endif; ?>
<?php $context = $this->requirementContext; $choices = $context['matches'];
$choiceUsers = $this->requirementChoiceUsers; $reference = $this->requirementReference; $rendering = $this->requirementRendering;
include LEGACY_ROOT . '/modules/tasks/RequirementChoices.tpl'; ?>
<?php if ($choices): ?><p>Or arrange a separate next step.</p><?php endif; ?>
<?php endif; ?>
<form <?php if ($requirementAssisted): ?>data-requirement-follow-up<?php endif; ?> method="post" action="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&a=' . ($requirementAssisted ? 'requirementFollowUp&reference=' . rawurlencode($this->requirementReference) : ($assisted ? 'submissionFollowUp&reference=' . rawurlencode($this->submissionReference) : $this->action))); ?>">
<input type="hidden" name="csrfToken" value="<?php echo Template::escapeAttr($_SESSION['CATS']->getCSRFToken()); ?>">
<?php if ($requirementAssisted): ?><input type="hidden" name="rendering" value="<?php echo Template::escapeAttr($this->requirementRendering); ?>"><?php endif; ?>
<?php if (isset($this->task['taskID'])): ?><input type="hidden" name="taskID" value="<?php echo (int) $this->task['taskID']; ?>"><?php endif; ?>
<?php if (!empty($this->homeReturnFields)): ?>
<input type="hidden" name="returnTo" value="home">
<?php foreach ($this->homeReturnFields as $field => $value): ?><input type="hidden" name="<?php echo Template::escapeAttr($field); ?>" value="<?php echo Template::escapeAttr($value); ?>"><?php endforeach; ?>
<?php endif; ?>
<div class="row g-3">
<?php if ($assisted): ?>
<div class="col-12"><div class="border rounded bg-body-tertiary p-2">
<div class="small text-body-secondary">Regarding</div>
<?php if ($requirementAssisted): ?>
<div class="fw-semibold text-break"><?php echo Template::escapeHtml($this->requirementContext['row']['brief']); ?></div>
<div class="text-break"><?php echo Template::escapeHtml($this->requirementContext['parent']['name']); ?></div>
<div class="small"><?php echo Template::escapeHtml($this->requirementContext['parent']['companyName']); ?></div>
<div class="small">Relationship follow-up</div>
<p class="small mb-0">Keep confidential client details in the requirement.</p>
<?php else: ?>
<div class="fw-semibold text-break"><?php echo Template::escapeHtml($this->submissionContext['candidate']['name']); ?></div>
<div class="text-break"><?php echo Template::escapeHtml($this->submissionContext['job']['name']); ?></div>
<div class="small"><?php echo Template::escapeHtml($this->submissionContext['job']['companyName']); ?></div>
<div class="small">Submission feedback</div>
<?php endif; ?>
</div></div>
<?php endif; ?>
<div class="col-12"><label class="form-label" for="title">Title <span class="text-danger">*</span></label><input class="form-control" id="title" name="title" maxlength="255" required value="<?php echo Template::escapeAttr($this->task['title']); ?>"></div>
<div class="col-12"><label class="form-label" for="description"><?php echo $assisted ? 'Description / Notes' : 'Description'; ?></label><textarea class="form-control" id="description" name="description" rows="4"><?php echo Template::escapeHtml($this->task['description']); ?></textarea></div>
<div class="col-md-6"><label class="form-label" for="dueDate">Due date<?php if ($requirementAssisted): ?> <span class="text-danger">*</span><?php endif; ?></label><?php $dateName = 'dueDate'; $dateValue = $this->task['dueDate'] ?? ''; $dateSmall = false; $dateLabel = 'Due date'; include './modules/tasks/DateInput.tpl'; ?><div class="form-text"><?php echo $requirementAssisted ? 'Choose the agreed follow-up date.' : 'Optional calendar date; leave blank for undated work.'; ?></div></div>
<?php
$choices = array('priority' => array('Priority', Tasks::getPriorities()));
if (!$assisted) $choices += array('status' => array('Status', Tasks::getStatuses()), 'purpose' => array('Purpose', Tasks::getPurposes()));
foreach ($choices as $field => $definition): ?>
<div class="col-md-6"><label class="form-label" for="<?php echo $field; ?>"><?php echo $definition[0]; ?></label><select class="form-select" id="<?php echo $field; ?>" name="<?php echo $field; ?>">
<?php foreach ($definition[1] as $code => $label): ?><option value="<?php echo Template::escapeAttr($code); ?>" <?php if ($this->task[$field] === $code) echo 'selected'; ?>><?php echo Template::escapeHtml($label); ?></option><?php endforeach; ?>
</select></div>
<?php endforeach; ?>
<?php if ($this->permissions['manage']): ?>
<div class="col-md-6"><label class="form-label" for="assignedTo">Assigned recruiter</label><select class="form-select" id="assignedTo" name="assignedTo">
<?php if ($requirementAssisted && !isset($this->users[$this->task['assignedTo'] ?? ''])): ?>
<option selected value="unavailable">Previously selected recruiter unavailable — choose again</option>
<?php endif; ?>
<?php foreach ($this->users as $id => $name): ?><option value="<?php echo Template::escapeAttr($id); ?>" <?php if ((string) $this->task['assignedTo'] === (string) $id) echo 'selected'; ?>><?php echo Template::escapeHtml($name); ?></option><?php endforeach; ?>
</select><?php if (!$assisted): ?><div class="form-text">Standalone Tasks require an assignee.</div><?php endif; ?></div>
<?php if (!$assisted): ?>
<div class="col-md-6"><label class="form-label" for="dataItemType">Parent type</label><select class="form-select" id="dataItemType" name="dataItemType"><option value="">Standalone</option>
<?php foreach (Tasks::getParentTypes() as $id => $name): ?><option value="<?php echo (int) $id; ?>" <?php if ($this->task['dataItemType'] == $id) echo 'selected'; ?>><?php echo Template::escapeHtml($name); ?></option><?php endforeach; ?>
</select></div>
<div class="col-md-6"><label class="form-label" for="dataItemID">Parent record ID</label><input class="form-control" type="number" min="1" max="2147483647" id="dataItemID" name="dataItemID" value="<?php echo Template::escapeAttr($this->task['dataItemID']); ?>"><div class="form-text">Use Add Task on a record to preselect its parent. Clear both parent fields for standalone work.</div></div>
<div class="col-md-6"><label class="form-label" for="candidateJobOrderID">Candidate–Job Order pipeline ID</label><input class="form-control" type="number" min="1" max="2147483647" id="candidateJobOrderID" name="candidateJobOrderID" list="task-pipelines" value="<?php echo Template::escapeAttr($this->task['candidateJobOrderID']); ?>"><datalist id="task-pipelines"><?php foreach ($this->pipelineChoices as $pipelineID => $label): ?><option value="<?php echo (int) $pipelineID; ?>"><?php echo Template::escapeHtml($label); ?></option><?php endforeach; ?></datalist><div class="form-text">Optional existing pipeline entry. Suggestions use the current Candidate or Job Order parent. Both records must be accessible and match a Candidate or Job Order parent.</div></div>
<?php endif; ?>
<?php else: ?>
<div class="col-12"><p class="text-body-secondary mb-0">Assignment and record links can be changed only by an authorised creator or administrator.</p></div>
<?php endif; ?>
<div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit"><?php echo $requirementAssisted && $this->requirementContext['replacement'] ? 'Save and replace follow-up' : 'Save Task'; ?></button><?php if ($assisted): ?><button class="btn btn-outline-secondary" type="submit" name="dismiss" value="1" formnovalidate>Cancel</button><?php else: ?><a class="btn btn-outline-secondary" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?' . (!empty($this->homeReturnFields) ? TaskPresentation::homeReturnURI($this->homeReturnFields) : 'm=tasks' . (isset($this->task['taskID']) ? '&a=show&taskID=' . (int) $this->task['taskID'] : ''))); ?>">Cancel</a><?php endif; ?></div>
</div>
</form>
</div>
</section>
<?php include './modules/tasks/Footer.tpl'; ?>
