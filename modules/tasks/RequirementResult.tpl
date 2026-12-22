<?php include './modules/tasks/Header.tpl'; ?>
<section class="card"><div class="card-body">
<?php if (!empty($this->result['saved'])): ?><p class="fw-semibold">Task saved.</p>
<?php elseif (!empty($this->result['linked'])): ?><p class="fw-semibold">Task linked.</p>
<?php elseif ($this->matches): ?><p class="fw-semibold">Follow-up already arranged.</p>
<?php elseif (!empty($this->requirementLinkContext)): ?>
<p>Choose an existing follow-up for this requirement.</p>
<?php $context = $this->requirementLinkContext; $choices = $context['matches'];
$choiceUsers = $this->requirementChoiceUsers; $reference = $this->requirementReference; $rendering = $this->requirementRendering;
include LEGACY_ROOT . '/modules/tasks/RequirementChoices.tpl'; ?>
<form method="post" action="<?php echo Template::escapeAttr(RequirementFollowUp::formURL($reference)); ?>">
<input type="hidden" name="csrfToken" value="<?php echo Template::escapeAttr($_SESSION['CATS']->getCSRFToken()); ?>">
<button class="btn btn-outline-secondary" name="dismiss" value="1">Not now</button></form>
<?php elseif (!empty($this->result['dismissed'])): ?><p>Follow-up skipped.</p>
<?php elseif (!$this->error): ?><p>Review the requirement before continuing.</p><?php endif; ?>
<?php foreach ($this->matches as $task): ?>
<p><a href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&a=show&taskID=' . (int)$task['taskID'] . '&requirementReturn=' . rawurlencode($this->requirementReference)); ?>"><?php echo Template::escapeHtml($task['title']); ?></a></p>
<?php endforeach; ?>
</div></section>
<?php include './modules/tasks/Footer.tpl'; ?>
