<?php
$d = $this->dashboard;
$e = array('Template','escapeHtml');
$attr = array('Template','escapeAttr');
$index = CATSUtility::getIndexName();
$scopeLabels = array('mine'=>'Mine','desk'=>'By Desk','everything'=>'Everything');
$scopeLabel = $scopeLabels[$d['scope']] . ($d['scope']==='desk' ? ' · ' . $d['deskChoices'][$d['selectedDesk']] : '');
$target = $d['targets'];
$badges = array('Green'=>'text-bg-success','Amber'=>'text-bg-warning','Red'=>'text-bg-danger','N/A'=>'text-bg-secondary');
$period = $d['period'];
$dateLabel = fn($date) => (new DateTimeImmutable($date))->format('j M Y');
$periodLabel = $dateLabel($period['start']) . ' to ' . $dateLabel($period['end']);
$context = array('dashboard'=>'1','month'=>$d['targetMonth']);
if ($d['targetCutoff'] !== null) $context['cutoff'] = $d['targetCutoff'];
$eventDates = array('range'=>'custom','start'=>$period['start'],'end'=>$period['end']);
$nativeScope = array('recruiter'=>$d['scope']==='mine' ? (string) $_SESSION['CATS']->getUserID() : 'all',
    'desk'=>$d['scope']==='desk' ? (string) $d['selectedDesk'] : 'all');
$clientScope = array('clientScope'=>$d['scope'],'clientDesk'=>(string) $d['selectedDesk']);
$url = fn($params) => $index . '?' . http_build_query(array('m'=>'reports') + $params);
$reportURL = fn($params) => $url(array('a'=>'reports') + $params + $eventDates + $context);
$metric = function ($key, $label) use ($d,$e,$attr) {
    $row = $d['metrics'][$key];
    $value = $row['value'] ?? 'N/A';
    return $row['url'] === null ? $e($value) : '<a href="' . $attr($row['url']) .
        '" aria-label="' . $attr('View ' . $label . ' (' . $value . ')') . '">' . $e($value) . '</a>';
};
$commercialLabels = array('conversations'=>'Client Conversations','meetings'=>'Client Meetings',
    'identified'=>'Requirements Identified','qualified'=>'Requirements Qualified','instructions'=>'Job Instructions Secured');
$targetLabels = array_intersect_key($commercialLabels, StageTargets::MEASURES);
$milestoneLabels = array('submissions'=>'Candidate Submissions','interviews'=>'Interview Stage',
    'offers'=>'Offers','placements'=>'Placements');
$attentionLabels = array('overdueTasks'=>'Overdue Tasks','stale'=>'Accounts Needing Contact',
    'overdueAccounts'=>'Accounts with Overdue Follow-up','warnings'=>'Items Needing Attention');
?>
<section class="reports-operations management-dashboard" aria-labelledby="dashboard-title">
<header class="oc-page-header mb-2">
    <h1 id="dashboard-title" class="h4 fw-semibold mb-1">Management Dashboard</h1>
    <p class="small mb-2">Active scope <strong><?php echo $e($scopeLabel); ?></strong> · Reporting period <?php echo $e($periodLabel); ?></p>
    <nav class="d-flex flex-wrap gap-2" aria-label="Reports navigation">
        <a class="btn btn-sm btn-outline-secondary" href="<?php echo $attr($reportURL(array('view'=>'overview') + $nativeScope)); ?>">Recruitment Operations</a>
        <?php if ($target): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo $attr($target['url']); ?>"><?php echo $target['urlScope'] === 'mine' && $d['scope'] !== 'mine' ? 'My Stage Targets' : 'Stage Targets'; ?></a><?php endif; ?>
        <?php if ($_SESSION['CATS']->getAccessLevel('reports.show') >= ACCESS_LEVEL_SA): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo $attr($url(array('a'=>'warningOversight'))); ?>">Warning oversight</a><?php endif; ?>
    </nav>
</header>
<form method="get" action="<?php echo $attr($index); ?>" class="card card-body p-2 mb-3" aria-label="Dashboard scope and period">
    <input type="hidden" name="m" value="reports"><input type="hidden" name="a" value="managementDashboard">
    <input type="hidden" name="month" value="<?php echo $attr($d['targetMonth']); ?>">
    <?php if ($d['targetCutoffFilter'] !== ''): ?><input type="hidden" name="cutoff" value="<?php echo $attr($d['targetCutoffFilter']); ?>"><?php endif; ?>
    <div class="row g-2 align-items-end">
        <div class="col-6 col-md">
            <label for="dashboard-scope" class="form-label small mb-1">Scope</label>
            <select id="dashboard-scope" name="scope" class="form-select form-select-sm">
                <?php foreach ($scopeLabels as $key=>$label): ?><option value="<?php echo $attr($key); ?>"<?php if ($d['scope']===$key) echo ' selected'; ?>><?php echo $e($label); ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md" data-dashboard-desk>
            <label for="dashboard-desk" class="form-label small mb-1">Desk</label>
            <select id="dashboard-desk" name="desk" class="form-select form-select-sm">
                <option value="auto">Suggested · <?php echo $e($d['deskChoices'][$d['myDesk']]); ?></option>
                <?php foreach ($d['deskChoices'] as $id=>$label): ?><option value="<?php echo $attr($id); ?>"<?php if ($d['desk']===(string) $id) echo ' selected'; ?>><?php echo $e($label); ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md">
            <label for="ops-range" class="form-label small mb-1">Reporting period</label>
            <select id="ops-range" name="range" class="form-select form-select-sm">
                <?php foreach (array('week'=>'This week','month'=>'This month','quarter'=>'This quarter','custom'=>'Custom') as $key=>$label): ?><option value="<?php echo $attr($key); ?>"<?php if ($period['range']===$key) echo ' selected'; ?>><?php echo $e($label); ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php foreach (array('start'=>'From','end'=>'To') as $key=>$label): ?>
        <div class="col-6 col-md" data-operations-custom-date>
            <label for="dashboard-<?php echo $key; ?>" class="form-label small mb-1"><?php echo $label; ?></label>
            <input type="date" name="<?php echo $key; ?>" id="dashboard-<?php echo $key; ?>" class="form-control form-control-sm" value="<?php echo $attr($period[$key]); ?>">
        </div>
        <?php endforeach; ?>
        <div class="col-12 col-md-auto"><button class="btn btn-sm btn-success" type="submit">Apply filters</button></div>
    </div>
</form>
<section class="mb-3" aria-labelledby="dashboard-attention">
    <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-1">
        <h2 id="dashboard-attention" class="h6 fw-semibold mb-1">Needs Attention</h2>
        <span class="small text-body-secondary">As at <?php echo $e($dateLabel($d['workAsOf'])); ?><?php if ($d['workAsOf']!==$d['asOf']): ?> · Account coverage <?php echo $e($dateLabel($d['asOf'])); ?><?php endif; ?></span>
    </div>
    <div class="row g-2">
        <?php foreach ($attentionLabels as $key=>$label): ?>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body p-2">
            <div class="small"><?php echo $e($label); ?></div>
            <div class="h4 mb-0" id="dashboard-<?php echo $key; ?>"><?php echo $metric($key,$label); ?></div>
        </div></div></div>
        <?php endforeach; ?>
    </div>
    <p class="small text-body-secondary mb-0 mt-1">Some items appear in more than one total. Account warnings cover your own accounts included in the follow-up policy.</p>
</section>
<div class="row g-3 mb-3">
    <div class="col-12 col-lg-6">
        <section class="card h-100" aria-labelledby="dashboard-commercial">
            <h2 id="dashboard-commercial" class="card-header h6 mb-0">Business Development</h2>
            <div class="card-body p-2">
                <p class="small text-body-secondary mb-1">Work recorded during the reporting period. Instructions follow the recruiter who secured them.</p>
                <table class="table table-sm mb-2"><caption class="visually-hidden">Business development results</caption><tbody>
                    <?php foreach ($commercialLabels as $key=>$label): ?><tr><th scope="row" class="fw-normal"><?php echo $e($label); ?></th><td class="text-end" id="dashboard-<?php echo $key; ?>"><?php echo $metric($key,$label); ?></td></tr><?php endforeach; ?>
                </tbody></table>
                <h3 class="h6 mb-1">Requirement Conversion</h3>
                <?php $cohort=$d['cohort']; ?>
                <p class="mb-1"><strong id="dashboard-cohort"><?php echo $cohort['rate']===null ? 'N/A' : $e(number_format($cohort['rate'],1) . '%'); ?></strong>
                <?php if ($cohort['eligible'] !== null): ?> · <a href="<?php echo $attr($cohort['url']); ?>"><?php echo $e($cohort['linked'] . ' of ' . $cohort['eligible'] . ' eligible requirements'); ?></a><?php endif; ?></p>
                <p class="small text-body-secondary mb-2">Requirements identified in this period that became job instructions, including instructions secured after the period, up to <?php echo $e($dateLabel($cohort['cutoff'])); ?>.</p>
                <div class="d-flex flex-wrap gap-3 small">
                    <a href="<?php echo $attr($reportURL(array('view'=>'business') + $clientScope)); ?>">Business Development and Client Pipeline</a>
                    <a href="<?php echo $attr($reportURL(array('view'=>'activity') + $nativeScope)); ?>">Activity &amp; Engagement</a>
                </div>
            </div>
        </section>
    </div>
    <div class="col-12 col-lg-6">
        <section class="card h-100" aria-labelledby="dashboard-delivery">
            <h2 id="dashboard-delivery" class="card-header h6 mb-0">Recruitment Delivery</h2>
            <div class="card-body p-2">
                <p class="small mb-1">Active Job Orders · <?php echo $e($dateLabel($d['asOf'])); ?> <strong class="fs-5 ms-2" id="dashboard-activeJobs"><?php echo $metric('activeJobs','Active Job Orders'); ?></strong></p>
                <p class="small text-body-secondary mb-1">Figures follow current job responsibility. Each candidate counts once per job at each recorded stage; jobs may now be closed.</p>
                <table class="table table-sm mb-2"><caption class="visually-hidden">Recruitment progress during the reporting period</caption><tbody>
                    <?php $chartLabels=$chartValues=array(); foreach ($milestoneLabels as $key=>$label):
                        if ($d['metrics'][$key]['value']!==null) { $chartLabels[]=$label; $chartValues[]=$d['metrics'][$key]['value']; } ?>
                    <tr><th scope="row" class="fw-normal"><?php echo $e($label); ?></th><td class="text-end" id="dashboard-<?php echo $key; ?>"><?php echo $metric($key,$label); ?></td></tr>
                    <?php endforeach; ?>
                </tbody></table>
                <?php if ($chartValues && array_sum($chartValues)>0):
                    $chart = Charts::comparison('Recruitment Progress',$chartLabels,$chartValues,'Recorded stage counts during the reporting period.');
                    $chart['datasets'][0]['label'] = 'Stage counts';
                    $chart['compact'] = true;
                    echo '<details class="mb-2" open><summary class="small mb-1">View recruitment progress chart</summary>' .
                        Charts::render('dashboard-milestones-chart',$chart,true) . '</details>';
                else: ?><p class="small text-body-secondary mb-2">No stage counts to chart for this selection.</p><?php endif; ?>
                <div class="d-flex flex-wrap gap-3 small">
                    <a href="<?php echo $attr($reportURL(array('view'=>'outcomes'))); ?>">Recruitment Progress &amp; Outcomes</a>
                    <a href="<?php echo $attr($reportURL(array('view'=>'conversion'))); ?>">90-day Candidate Conversion</a>
                    <a href="<?php echo $attr($reportURL(array('view'=>'jobs') + $nativeScope)); ?>">Desk Workload</a>
                </div>
            </div>
        </section>
    </div>
</div>
<section class="card mb-3" aria-labelledby="dashboard-targets">
    <h2 id="dashboard-targets" class="card-header h6 mb-0">Monthly Target Progress</h2>
    <div class="card-body p-2">
        <form method="get" action="<?php echo $attr($index); ?>" aria-label="Target month and cutoff" class="row g-2 align-items-end mb-2">
            <?php foreach (array('m'=>'reports','a'=>'managementDashboard','scope'=>$d['scope'],'desk'=>$d['desk']) + $period as $key=>$val): ?>
            <input type="hidden" name="<?php echo $attr($key); ?>" value="<?php echo $attr($val); ?>">
            <?php endforeach; ?>
            <div class="col-6 col-md-auto"><label for="dashboard-month" class="form-label small mb-1">Target month</label>
                <input type="month" id="dashboard-month" name="month" class="form-control form-control-sm" value="<?php echo $attr($d['targetMonth']); ?>" required></div>
            <div class="col-6 col-md-auto"><label for="dashboard-cutoff" class="form-label small mb-1">Progress to (optional)</label>
                <input type="date" id="dashboard-cutoff" name="cutoff" class="form-control form-control-sm" value="<?php echo $attr($d['targetCutoffFilter']); ?>"></div>
            <div class="col-12 col-md-auto"><button type="submit" class="btn btn-sm btn-success">Apply target period</button></div>
        </form>
        <?php if (!$target): ?><p class="small mb-0" role="status">Monthly targets are unavailable with your access.</p>
        <?php else: ?>
        <p class="small mb-1"><strong><?php echo $e((new DateTimeImmutable($target['month'] . '-01'))->format('F Y')); ?></strong> · <?php echo $target['cutoff']===null ? 'Month has yet to start' : $e('Progress to ' . $dateLabel($target['cutoff'])); ?> · <?php echo $e($target['elapsed'] . ' of ' . $target['days'] . ' days'); ?></p>
        <p class="small text-body-secondary mb-2">Expected progress is based on the number of calendar days elapsed this month.</p>
        <?php if (!$target['rows']): ?>
        <p class="small" role="status">No target results available for this selection.</p>
        <?php elseif ($d['scope']!=='mine' && $target['canViewPeers']): ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-1" id="dashboard-target-distribution" role="table">
                <caption class="visually-hidden">Team monthly target progress</caption>
                <thead><tr><th scope="col">Measure</th><?php foreach ($badges as $status=>$badge): ?><th scope="col" class="text-end"><span class="badge <?php echo $badge; ?>"><?php echo $e($status); ?></span></th><?php endforeach; ?><th scope="col" class="text-end">Recruiters shown</th></tr></thead>
                <tbody><?php foreach ($targetLabels as $key=>$label): $row=$target['distribution'][$key]; ?>
                    <tr><th scope="row" class="fw-normal"><?php echo $e($label); ?><?php if ($row['partial']): ?><div class="small text-body-secondary"><?php echo (int) $row['partial']; ?> with incomplete information</div><?php endif; ?></th>
                    <?php foreach ($badges as $status=>$badge): ?><td class="text-end" role="cell"><span class="d-block d-sm-none small"><?php echo $e($status); ?></span><?php echo (int) $row[$status]; ?></td><?php endforeach; ?>
                    <td class="text-end" role="cell"><span class="d-block d-sm-none small">Shown</span><?php echo (int) $row['visible']; ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
        </div>
        <p class="small text-body-secondary mb-2">Counts include only recruiters whose results you can view for each measure. N/A means no rating is available.</p>
        <?php else: $mine=$target['rows'][(int) $_SESSION['CATS']->getUserID()] ?? array(); ?>
        <p class="small fw-semibold mb-1"><?php echo $d['scope']==='mine' ? 'My targets' : 'Personal results only'; ?></p>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-2" id="dashboard-personal-targets" role="table">
                <caption class="visually-hidden">Personal monthly targets and expected progress</caption>
                <thead><tr><th scope="col">Measure</th><th scope="col" class="text-end">Actual</th><th scope="col" class="text-end">Expected</th><th scope="col" class="text-end">Target</th><th scope="col">Status</th></tr></thead>
                <tbody><?php foreach ($targetLabels as $key=>$label): $row=$mine[$key]; ?>
                    <tr><th scope="row" class="fw-normal"><?php echo $e($label); ?></th>
                        <td class="text-end" role="cell"><span class="d-block d-sm-none small">Actual</span><?php if ($row['url']!==null): ?><a href="<?php echo $attr($row['url']); ?>" aria-label="<?php echo $attr('View ' . $label . ' (' . $row['actual'] . ')'); ?>"><?php echo $e($row['actual']); ?></a><?php else: ?>N/A<?php endif; ?></td>
                        <td class="text-end" role="cell"><span class="d-block d-sm-none small">Expected</span><?php echo $row['expected']===null ? 'N/A' : $e(number_format($row['expected'],2)); ?></td><td class="text-end" role="cell"><span class="d-block d-sm-none small">Target</span><?php echo $e($row['target'] ?? 'N/A'); ?></td>
                        <td role="cell"><span class="badge <?php echo $badges[$row['status']]; ?>"><?php echo $e($row['status']); ?></span>
                        <?php if ($row['partial']): ?><div class="small">Incomplete information · available work shown</div><?php elseif ($row['actual']===null): ?><div class="small">Source unavailable</div><?php endif; ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
        </div>
        <?php endif; ?>
        <a class="small" href="<?php echo $attr($target['url']); ?>"><?php echo $target['urlScope']==='mine' ? 'View my Stage Targets' : 'View individual Stage Targets'; ?></a>
        <?php endif; ?>
    </div>
</section>
<p class="small text-body-secondary">N/A means a figure is unavailable or a calculation does not apply. Full metric definitions are in the user guide.</p>
<nav class="d-flex flex-wrap gap-3 small mb-2" aria-label="Explore reports">
    <a href="<?php echo $attr($reportURL(array('view'=>'tasks') + $nativeScope)); ?>">Follow-up &amp; Candidate Care</a>
    <a href="<?php echo $attr($reportURL(array('view'=>'coverage') + $clientScope)); ?>">Client Relationship Coverage</a>
    <a href="<?php echo $attr($reportURL(array('view'=>'warnings') + $nativeScope)); ?>">Warnings &amp; Follow-up</a>
    <a href="<?php echo $attr($url(array('a'=>'reports'))); ?>">Existing &amp; Specialist Reports</a>
</nav>
</section>
