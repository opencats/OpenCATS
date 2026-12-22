<?php
$reference = $_GET['requirementOffer'];
try
{
    $entry = SubmissionFollowUp::get($reference, 'requirement');
    $event = $entry['event'];
    if ($event['requirementID'] !== $id || $event['companyID'] != $company ||
        ((bool)$contact !== $event['contactOrigin']) || ($contact && $event['contactID'] != $contact)) return;
    $entry = SubmissionFollowUp::presentRequirement($reference);
    if (!$entry) return;
    $context = null;
    if ($entry['state'] === 'ready')
    {
        try { $context = $requirements->followUpContext($event); }
        catch (Throwable $error) { }
    }
    $result = $entry['result'] ?? array();
    $currentQualification = $row['qualified_at'] === $event['qualifiedAt'] &&
        $row['disposition'] === 'open' && !$row['joborder_id'] &&
        ($row['revision'] == $event['revision'] ||
            (($result['saved'] ?? false) || ($result['linked'] ?? false)) &&
            $row['revision'] == $event['revision'] + 1 &&
            in_array((int)$row['task_id'], array_map('intval', $result['taskIDs'] ?? array()), true));

?>
<div class="alert alert-success my-2">
<?php if ($currentQualification): ?><p class="fw-semibold mb-2">Client requirement qualified.</p>
<?php else: ?><p class="fw-semibold mb-2">The requirement has changed since this follow-up decision.</p><?php endif; ?>
<?php if ($entry['state'] === 'ready' && $context): ?>
<?php if ($context['linked']): ?><p>Follow-up already arranged.</p><?php elseif ($context['canCreate'] || $context['matches']): ?><p>Would you like to arrange the next step with the client?</p><?php else: ?><p>Review the Tasks on this record before continuing.</p><?php endif; ?>
<?php $rendering = SubmissionFollowUp::reviewRequirementChoices($reference, $context['matches']); $choices = $context['matches']; $choiceUsers = $requirements->taskAssignees($choices); ?>
<?php include LEGACY_ROOT . '/modules/tasks/RequirementChoices.tpl'; ?>
<div class="d-flex flex-wrap gap-2">
<?php if (!$context['linked'] && $context['canCreate']): ?><a class="btn btn-primary" href="<?php echo Template::escapeAttr(RequirementFollowUp::formURL($reference)); ?>"><?php echo $context['replacement'] ? 'Arrange replacement follow-up' : 'Arrange next step'; ?></a><?php endif; ?>
<form method="post" action="<?php echo Template::escapeAttr(RequirementFollowUp::formURL($reference)); ?>">
<input type="hidden" name="csrfToken" value="<?php echo $token; ?>"><button class="btn btn-outline-secondary" name="dismiss" value="1">Not now</button></form>
</div>
<?php elseif (!empty($result['saved'])): ?><p><?php echo $currentQualification ? 'Task saved.' : 'Task saved for the earlier decision.'; ?></p>
<?php elseif (!empty($result['linked'])): ?><p><?php echo $currentQualification ? 'Task linked.' : 'Task linked for the earlier decision.'; ?></p>
<?php elseif (!empty($result['taskIDs'])): ?><p><?php echo $currentQualification ? 'Follow-up already arranged.' : 'Follow-up previously arranged.'; ?></p>
<?php elseif (!empty($result['dismissed'])): ?><p>Follow-up skipped.</p>
<?php else: ?><p>Review the requirement and its follow-up before continuing.</p><?php endif; ?>
<?php if ($result['taskIDs'] ?? array()): ?>
<?php foreach ((new Tasks())->getByIDs($result['taskIDs']) as $savedTask): ?>
<a class="btn btn-sm btn-outline-secondary" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&a=show&taskID=' . (int)$savedTask['taskID'] . '&requirementReturn=' . rawurlencode($reference)); ?>">View Task</a>
<?php endforeach; ?>
<?php endif; ?>
</div>
<?php } catch (Throwable $error) { /* A stale continuation cannot expose record details. */ } ?>
