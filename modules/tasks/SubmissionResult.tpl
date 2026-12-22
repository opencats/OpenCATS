<?php
include_once(LEGACY_ROOT . '/lib/SubmissionFollowUp.php');
$confirmed = false;
$saved = false;
$matches = array();
$reference = $_GET['submissionResult'];
$canShow = $_SESSION['CATS']->getAccessLevel('tasks.show') >= ACCESS_LEVEL_READ;
$canList = $canShow && $_SESSION['CATS']->getAccessLevel('tasks.list') >= ACCESS_LEVEL_READ;
try
{
    $entry = SubmissionFollowUp::get($reference, 'task');
    $event = $entry['event'];
    $originID = $event['parentType'] === DATA_ITEM_JOBORDER ? $event['jobOrderID'] : $event['candidateID'];
    $result = $entry['result'] ?? array();
    $confirmed = $canShow && $entry['state'] === 'consumed' && $event['parentType'] === $submissionParentType &&
        (int) $originID === (int) $submissionParentID && is_bool($result['saved'] ?? null) && !empty($result['taskIDs']);
    if ($confirmed)
    {
        $saved = $result['saved'];
        // The receipt confirms the earlier result independently of a fresh Task read.
        try { $matches = (new Tasks())->getByIDs($result['taskIDs']); }
        catch (Throwable $error) { $matches = array(); }
    }
}
catch (Throwable $error) { /* Unavailable proof requires review, without revealing Task details. */ }
?>
<div id="submission-follow-up-result" class="alert <?php echo $confirmed && ($saved || $matches) ? 'alert-success' : 'alert-secondary'; ?> py-2" role="status">
    <?php if ($confirmed && $saved): ?>
        <span class="fw-semibold">Task saved.</span>
    <?php elseif ($confirmed && $matches): ?>
        <span class="fw-semibold">Feedback follow-up arranged.</span>
    <?php endif; ?>

    <?php if ($matches): ?>
        <?php foreach ($matches as $task): ?>
            <a class="ms-2" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&a=show&taskID=' .
                (int) $task['taskID'] . '&submissionReturn=' . rawurlencode($reference)); ?>">View Task</a>
        <?php endforeach; ?>
    <?php else: ?>
        <span><?php echo $canShow ? 'Check the Tasks on this record before arranging another follow-up.' : 'Review the record before arranging another follow-up.'; ?></span>
        <?php if ($canList): ?>
            <a class="ms-2" href="<?php echo Template::escapeAttr(CATSUtility::getIndexName() . '?m=tasks&assignedTo=all'); ?>">All Accessible Tasks</a>
        <?php endif; ?>
    <?php endif; ?>
</div>
