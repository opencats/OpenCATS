<?php include './modules/tasks/Header.tpl'; ?>
<section class="card"><div class="card-body">
<?php if ($this->saved): ?>
    <p class="fw-semibold">Task saved.</p>
<?php elseif ($this->matches): ?>
    <p class="fw-semibold">Feedback follow-up arranged</p>
<?php elseif ($this->error === ''): ?>
    <p>Check the Tasks on this record before arranging another follow-up.</p>
<?php endif; ?>
<?php foreach ($this->matches as $task): ?>
    <div class="border-bottom pb-2 mb-2">
        <p class="fw-semibold mb-1 text-break"><?php echo Template::escapeHtml($task['title']); ?></p>
        <p class="small mb-1"><?php echo Template::escapeHtml(($this->users[$task['assignedTo'] ?? ''] ?? ('User #' . $task['assignedTo'] . ' (inactive)')) .
            ' · ' . ($task['dueDate'] ? TaskPresentation::date($task['dueDate']) : 'Undated') . ' · ' . Tasks::getStatuses()[$task['status']]); ?></p>
        <a href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&a=show&taskID=' . (int) $task['taskID'] .
            '&submissionReturn=' . rawurlencode($this->submissionReference)); ?>">View Task</a>
    </div>
<?php endforeach; ?>
<div class="d-flex flex-wrap gap-2">
<a class="btn btn-primary" href="<?php echo Template::escapeAttr($this->submissionBack); ?>">Back to record</a>
<?php if ($_SESSION['CATS']->getAccessLevel('tasks.list') >= ACCESS_LEVEL_READ): ?>
<a class="btn btn-outline-secondary" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&assignedTo=all'); ?>">All Accessible Tasks</a>
<?php endif; ?>
</div></div></section>
<?php include './modules/tasks/Footer.tpl'; ?>
