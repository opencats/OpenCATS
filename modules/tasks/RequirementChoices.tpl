<?php if ($context['replacement']): ?>
<p>Replacing the <?php echo Template::escapeHtml(strtolower(Tasks::getStatuses()[$context['replacement']['status']])); ?> follow-up <strong><?php echo Template::escapeHtml($context['replacement']['title']); ?></strong> will change this requirement’s follow-up link. The previous Task and its history will be kept.</p>
<?php endif; ?>
<?php foreach ($choices as $choice): ?>
<div class="border-bottom py-2 mb-2">
<p class="fw-semibold mb-1 text-break"><?php echo Template::escapeHtml($choice['title']); ?></p>
<p class="small mb-1"><?php echo Template::escapeHtml(($choice['assignedTo'] ? ($choiceUsers[$choice['assignedTo']] ?? 'Recruiter unavailable') : 'Unassigned') . ' · ' .
    ($choice['dueDate'] ? TaskPresentation::date($choice['dueDate']) : 'Undated') . ' · ' . Tasks::getStatuses()[$choice['status']]); ?></p>
<div class="d-flex flex-wrap gap-2">
<a class="btn btn-sm btn-outline-secondary" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&a=show&taskID=' . (int)$choice['taskID'] . '&requirementReturn=' . rawurlencode($reference)); ?>">View Task</a>
<?php if (!$context['linked']): ?><form action="<?php echo Template::escapeAttr(RequirementFollowUp::formURL($reference)); ?>" method="post">
<input type="hidden" name="csrfToken" value="<?php echo Template::escapeAttr($_SESSION['CATS']->getCSRFToken()); ?>">
<input type="hidden" name="rendering" value="<?php echo Template::escapeAttr($rendering); ?>">
<button class="btn btn-sm btn-outline-primary" name="linkTask" value="<?php echo (int)$choice['taskID']; ?>"><?php echo $context['replacement'] ? 'Link and replace follow-up' : 'Link Task'; ?></button></form><?php endif; ?>
</div></div>
<?php endforeach; ?>
