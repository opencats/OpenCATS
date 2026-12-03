<section class="card my-2">
<div class="card-header"><h3 class="h6 mb-0">Requirement History</h3></div>
<div class="card-body">
<?php if (!$history): ?>
<p class="mb-0 text-body-secondary">No history is available within your current access.</p>
<?php else:
$actionLabels = array('identify'=>'Identified','direct'=>'Recorded instruction','edit'=>'Edited',
    'qualify'=>'Qualified','unqualify'=>'Removed qualification','close'=>'Closed','reopen'=>'Reopened',
    'instruct'=>'Linked instruction','correct'=>'Corrected instruction','void'=>'Voided');
$labels = array('brief'=>'Requirement','identified_at'=>'Identified','qualified_at'=>'Qualified',
    'originator'=>'Originator','disposition'=>'Disposition','instruction_date'=>'Instruction date',
    'acquirer'=>'Acquirer','joborder_id'=>'Job Order','contact_id'=>'Contact','activity_id'=>'Activity','task_id'=>'Task');
?>
<div class="table-responsive"><table class="table table-sm table-striped mb-0">
<thead><tr><th>Date</th><th>Operator</th><th>Action</th><th>Changes</th><th>Reason</th></tr></thead>
<tbody>
<?php foreach ($history as $event):
    $prior = json_decode($event['previousValue'] ?? '[]', true);
    $next = json_decode($event['newValue'] ?? '[]', true);
?>
<tr>
<td><?php echo Template::escapeHtml(TaskPresentation::dateTime($event['setDate'])); ?></td>
<td><?php echo Template::escapeHtml($event['enteredByFullName'] ?: 'User #'.(int)$event['enteredByID']); ?></td>
<td><?php echo Template::escapeHtml($actionLabels[$event['theField']] ?? 'Updated'); ?></td>
<td class="text-break">
<?php foreach ($labels as $key => $label):
    $previous = $prior[$key] ?? null;
    $current = $next[$key] ?? null;
    if ($previous === $current) continue;
    if (in_array($key, array('identified_at','qualified_at'), true))
    {
        $previous = $previous ? TaskPresentation::dateTime($previous) : null;
        $current = $current ? TaskPresentation::dateTime($current) : null;
    }
    if ($key === 'instruction_date')
    {
        $previous = $previous ? TaskPresentation::date($previous) : null;
        $current = $current ? TaskPresentation::date($current) : null;
    }
?>
<div><strong><?php echo Template::escapeHtml($label); ?></strong>
<?php echo Template::escapeHtml($previous ?? '—'); ?> → <?php echo Template::escapeHtml($current ?? '—'); ?></div>
<?php endforeach; ?>
</td>
<td class="text-break"><?php echo Template::escapeHtml($event['description']); ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div></section>
