<?php
include_once(LEGACY_ROOT . '/lib/SubmissionFollowUp.php');
try
{
    $reference = $_GET['submissionResult'];
    $entry = SubmissionFollowUp::get($reference, 'task');
    $event = $entry['event'];
    $originID = $event['parentType'] === DATA_ITEM_JOBORDER ? $event['jobOrderID'] : $event['candidateID'];
    if ($entry['state'] !== 'consumed' || $event['parentType'] !== $submissionParentType ||
        (int) $originID !== (int) $submissionParentID) return;
    $matches = (new Tasks())->getByIDs($entry['result']['taskIDs'] ?? array());
    if (!$matches) return;
}
catch (Throwable $error) { return; }
?>
<div id="submission-follow-up-result" class="alert alert-success py-2" role="status">
    <span class="fw-semibold"><?php echo !empty($entry['result']['saved']) ? 'Task saved.' : 'Feedback follow-up arranged.'; ?></span>
    <?php foreach ($matches as $task): ?>
        <a class="ms-2" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&a=show&taskID=' .
            (int) $task['taskID'] . '&submissionReturn=' . rawurlencode($reference)); ?>">View Task</a>
    <?php endforeach; ?>
</div>
