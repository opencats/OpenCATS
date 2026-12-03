<?php
$coverage = $f['view'] === 'coverage';
$metric = $f['clientMetric'];
$totals = $client['totals'];
$asOf = $client['asOf'];
$period = $f['start'] . ' to ' . $f['end'];
$notes = $coverage ? array(
    'Current relationship coverage' => 'Snapshot on ' . $asOf . '. Mine and By Desk follow the Company’s current owner and their current Desk. Categories can overlap. Stale includes companies without a recorded conversation or meeting.',
    'Selected-period client activity' => 'Activities on eligible companies and their current contacts from ' . $period . '. Scope follows the Company’s current owner and their current Desk.'
) : array(
    'Client engagement in the period' => 'Company and current Contact activities from ' . $period . '. Mine uses the recorder. By Desk uses the recorder’s current Desk. Call attempts include conversations, messages, missed calls and calls without recorded contact.',
    'Requirements and instructions in the period' => 'Events from ' . $period . '. Mine uses the originator for identifications, the recorded operator for qualifications and the credited acquirer for instructions. By Desk uses each contributor’s current Desk.',
    'Identified requirement conversion' => 'Mine uses the originator. By Desk uses the originator’s current Desk. The cutoff includes linked instructions received after the selected period.',
    'Current active Job coverage' => 'Snapshot on ' . $asOf . '. Mine uses the current Job recruiter. By Desk uses the current Job Desk.',
    'Recruitment outcomes in the period' => 'Distinct Candidate–Job pairs per milestone from ' . $period . '. Mine uses the current Job recruiter. By Desk uses the current Job Desk. Historical milestone credit is Unknown.'
);
?>
<p class="small text-body-secondary mb-2">Figures cover records you can access. N/A indicates unavailable evidence or an undefined rate.
<?php if (!$client['canContacts']): ?>Contact records are unavailable with your access.<?php endif; ?></p>
<div class="row g-2 mb-2">
<?php foreach ($client['groups'] as $heading=>$labels): ?>
<div class="col-12 col-xl-6">
    <section class="card h-100">
        <h2 class="card-header h6 mb-0"><?php echo $e($heading); ?></h2>
        <div class="card-body p-2">
            <p class="small mb-2"><?php echo $e($notes[$heading]); ?></p>
            <?php if (isset($labels['cohort'])): ?>
            <p class="small mb-2">
                <?php if ($totals['cohort'] === null): ?>Conversion N/A.
                <?php else: ?>
                Of the requirements identified in this period, <?php echo (int) $client['linked']; ?> of
                <?php echo (int) $totals['cohort']; ?> had a linked instruction by <?php echo $e($asOf); ?>.
                <strong><?php echo $client['rate'] === null ? 'N/A' : $e(number_format($client['rate'], 1) . '%'); ?></strong>
                <?php endif; ?>
            </p>
            <?php endif; ?>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead class="visually-hidden"><tr><th scope="col">Measure</th><th scope="col">Count</th></tr></thead>
                    <tbody>
                    <?php foreach ($labels as $key=>$label): ?>
                    <tr><th scope="row" class="fw-normal"><?php echo $e($label); ?></th><td class="text-end">
                        <?php if ($totals[$key] === null): ?>N/A
                        <?php else: ?><a href="<?php echo Template::escapeAttr($url(array('clientMetric'=>$key, 'page'=>'1')) . '#client-records'); ?>" aria-label="<?php echo Template::escapeAttr($label . ' · ' . $totals[$key] . ' records'); ?>" <?php if ($key === $metric) echo 'aria-current="true"'; ?>><?php echo (int) $totals[$key]; ?></a>
                        <?php endif; ?>
                    </td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (isset($labels['companies']) || isset($labels['calls'])):
                $chartCounts = array_filter(array_intersect_key($totals, $labels), fn($value) => $value !== null);
                if (array_filter($chartCounts)):
                    $chart = Charts::comparison($heading, array_intersect_key($labels, $chartCounts),
                        $chartCounts, 'Counts for the active scope.');
                    $chart['datasets'][0]['label'] = $coverage ? 'Companies' : 'Activities';
            ?>
            <details class="small mt-2"><summary>View chart</summary>
                <?php echo Charts::render('client-operations-counts', $chart, true); ?>
            </details>
            <?php endif; endif; ?>
        </div>
    </section>
</div>
<?php endforeach; ?>
</div>
<section class="card mb-2" id="client-records">
    <h2 class="card-header h6 mb-0"><?php echo $e($client['metrics'][$metric]); ?> · contributing records</h2>
    <div class="card-body p-2">
        <?php if ($totals[$metric] === null): ?>
        <p class="small mb-0">N/A</p>
        <?php elseif (!$client['details']): ?>
        <p class="small mb-0">No contributing records for this selection.</p>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-striped mb-2">
                <thead><tr><th scope="col">Record</th><th scope="col"><?php echo $coverage && $metric !== 'clientActivity' ? 'Last meaningful contact' : 'Date'; ?></th><th scope="col">Details</th></tr></thead>
                <tbody>
                <?php foreach ($client['details'] as $row): ?>
                <tr>
                    <td><a href="<?php echo Template::escapeAttr($row['url']); ?>"><?php echo $e($row['title']); ?></a>
                        <?php if (isset($row['jobURL'])): ?><div><a href="<?php echo Template::escapeAttr($row['jobURL']); ?>"><?php echo $e($row['jobTitle']); ?></a></div><?php endif; ?>
                    </td>
                    <td><?php echo $e($row['date']); ?></td>
                    <td><ul class="small list-unstyled mb-0">
                        <?php if (isset($row['type'])): ?><li><?php echo $e($recordStatus($row)); ?></li><?php endif; ?>
                        <?php foreach ($row['facts'] as $label=>$fact): ?><li><strong><?php echo $e($label); ?></strong> · <?php echo $e($fact); ?></li><?php endforeach; ?>
                    </ul></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $pager = $client['pager']; ?>
        <nav class="small d-flex flex-wrap gap-2" aria-label="Contributing records pages">
            <span><?php echo $pager->getTotalRows(); ?> records · page <?php echo $pager->getCurrentPage(); ?> of <?php echo $pager->getTotalPages(); ?></span>
            <?php if ($pager->getCurrentPage() > 1): ?><a href="<?php echo Template::escapeAttr($url(array('page'=>$pager->getCurrentPage()-1)) . '#client-records'); ?>">Previous records</a><?php endif; ?>
            <?php if ($pager->getCurrentPage() < $pager->getTotalPages()): ?><a href="<?php echo Template::escapeAttr($url(array('page'=>$pager->getCurrentPage()+1)) . '#client-records'); ?>">Next records</a><?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>
</section>
