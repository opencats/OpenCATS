<?php
$r = $this->report;
$e = array('Template', 'escapeHtml');
$attr = array('Template', 'escapeAttr');
$index = CATSUtility::getIndexName();
$url = fn($params) => $index . '?' . http_build_query(array('m'=>'reports', 'a'=>'stageTargets',
    'month'=>$r['month'], 'scope'=>$r['scope'], 'desk'=>$r['desk'], 'cutoff'=>$r['cutoff']) + $params);
$scopeLabels = array('mine'=>'Mine', 'desk'=>'By Desk', 'everything'=>'Everything');
$badges = array('Green'=>'text-bg-success', 'Amber'=>'text-bg-warning', 'Red'=>'text-bg-danger', 'N/A'=>'text-bg-secondary');
?>
<?php TemplateUtility::printHeader('Stage Targets', array('modules/reports/reports.css')); ?>
<?php TemplateUtility::printHeaderBlock(); ?>
<?php TemplateUtility::printTabs($this->active); ?>
<?php TemplateUtility::printQuickSearch(); ?>
<main id="main" class="container-fluid py-2 reports-operations">
<header class="oc-page-header mb-2">
    <a class="small" href="<?php echo $attr($index . '?m=reports'); ?>">Recruitment Operations</a>
    <h1 class="h4 fw-semibold mb-1">Stage Targets</h1>
    <p class="small mb-1">
        <strong>Active scope</strong> <?php echo $e($scopeLabels[$r['scope']] . ($r['scope']==='desk' ? ' · ' . $r['selectedDeskName'] : '')); ?>
        · <strong>Report month</strong> <?php echo $e($r['month']); ?>
        · <strong>Cutoff</strong> <?php echo $e($r['cutoff'] ?? 'Month has yet to start'); ?>
        · <?php echo $e($r['elapsed'] . ' of ' . $r['days'] . ' calendar days'); ?>
    </p>
    <?php if ($r['canMaintain']): ?>
    <a class="small" href="<?php echo $attr($index . '?m=settings&a=stageTargets&month=' . $r['month']); ?>">Manage monthly targets</a>
    <?php endif; ?>
</header>
<form method="get" action="<?php echo $attr($index); ?>" class="card card-body p-2 mb-2">
    <input type="hidden" name="m" value="reports"><input type="hidden" name="a" value="stageTargets">
    <div class="row g-2 align-items-end">
        <div class="col-6 col-md-auto">
            <label for="targets-month" class="form-label small mb-1">Month</label>
            <input type="month" id="targets-month" name="month" value="<?php echo $attr($r['month']); ?>" class="form-control form-control-sm" required>
        </div>
        <div class="col-6 col-md-auto">
            <label for="targets-scope" class="form-label small mb-1">Scope</label>
            <select id="targets-scope" name="scope" class="form-select form-select-sm">
                <?php foreach ($scopeLabels as $value=>$label): ?>
                <option value="<?php echo $attr($value); ?>" <?php if ($value === $r['scope']) echo 'selected'; ?>><?php echo $e($label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-auto">
            <label for="targets-desk" class="form-label small mb-1">Desk for By Desk</label>
            <select id="targets-desk" name="desk" class="form-select form-select-sm">
                <option value="auto"><?php echo $e('Suggested · ' . $r['myDeskName']); ?></option>
                <?php foreach ($r['deskChoices'] as $id=>$name): ?>
                <option value="<?php echo $attr($id); ?>" <?php if ((string) $id === $r['desk']) echo 'selected'; ?>><?php echo $e($name); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-md-auto"><button class="btn btn-sm btn-success" type="submit">Apply filters</button></div>
    </div>
</form>
<p class="small mb-2">Client activities follow the recorded actor. Instructions follow the credited acquirer. Desk uses the contributor’s current assignment.</p>
<?php foreach ($r['rows'] as $id=>$measures): ?>
<section class="card mb-2">
    <h2 class="card-header h6 mb-0"><?php echo $e($r['users'][$id]['name']); ?></h2>
    <div class="table-responsive">
        <table class="table table-sm small mb-0">
            <thead><tr>
                <th scope="col">Measure</th><th scope="col" class="text-end">Actual</th>
                <th scope="col" class="text-end">Monthly target</th><th scope="col" class="text-end">Expected by date</th>
                <th scope="col">Status</th>
            </tr></thead>
            <tbody>
            <?php foreach ($measures as $key=>$row): ?>
            <tr>
                <th scope="row" class="fw-normal"><?php echo $e(StageTargets::MEASURES[$key]); ?></th>
                <td class="text-end">
                    <?php if ($row['actual'] === null): ?>N/A
                    <?php else: ?><a href="<?php echo $attr($url(array('recruiter'=>$id, 'measure'=>$key)) . '#target-records'); ?>"
                        aria-label="<?php echo $attr(StageTargets::MEASURES[$key] . ' for ' . $r['users'][$id]['name'] . ' · ' . $row['actual'] . ' records'); ?>"><?php echo $e($row['actual']); ?></a>
                    <?php endif; ?>
                </td>
                <td class="text-end"><?php echo $e($row['target'] ?? 'N/A'); ?></td>
                <td class="text-end"><?php echo $row['expected'] === null ? 'N/A' : $e(number_format($row['expected'], 2)); ?></td>
                <td><span class="badge <?php echo $badges[$row['status']]; ?>"><?php echo $e($row['status']); ?></span>
                    <?php if ($row['partial']): ?><div class="small">Partial coverage. Actual shows readable records.</div>
                    <?php elseif ($row['actual'] === null): ?><div class="small">Source unavailable.</div>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endforeach; ?>
<?php if ($r['recruiter'] !== null):
    $pager = $r['pager'];
    $detailUrl = fn($page) => $url(array('recruiter'=>$r['recruiter'], 'measure'=>$r['measure'], 'page'=>$page)) . '#target-records';
?>
<section id="target-records" class="card mb-2">
    <h2 class="card-header h6 mb-0"><?php echo $e(StageTargets::MEASURES[$r['measure']] . ' · ' . $r['users'][$r['recruiter']]['name']); ?></h2>
    <div class="card-body p-2">
    <?php if (!$r['details']): ?>
        <p class="small mb-0">No readable contributing records for this selection.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm table-striped mb-2">
            <thead><tr><th scope="col">Contributing record</th><th scope="col">Date</th></tr></thead>
            <tbody>
            <?php foreach ($r['details'] as $row):
                if ($r['measure'] === 'instructions')
                {
                    $id = (int) $row['requirement_id'];
                    $record = '?m=companies&a=show&companyID=' . (int) $row['company_id'] .
                        ($id < 2147483647 ? '&beforeRequirement=' . ($id + 1) : '') .
                        '&requirementView=details&selectedRequirement=' . $id . '#requirement-' . $id;
                    $label = $row['brief'];
                    $date = $row['instruction_date'];
                }
                else
                {
                    $company = (int) $row['dataItemType'] === DATA_ITEM_COMPANY;
                    $record = $company ? '?m=companies&a=show&companyID=' . (int) $row['dataItemID'] :
                        '?m=contacts&a=show&contactID=' . (int) $row['dataItemID'] . '#activityType' . (int) $row['id'];
                    $label = $row['title'];
                    $date = $row['sourceDate'];
                }
            ?>
            <tr>
                <td><a href="<?php echo $attr($index . $record); ?>"><?php echo $e($label); ?></a>
                    <?php if ($r['measure'] === 'instructions'): ?>
                    <div><a href="<?php echo $attr($index . '?m=joborders&a=show&jobOrderID=' . (int) $row['joborder_id']); ?>"><?php echo $e($row['jobTitle']); ?></a></div>
                    <?php elseif ($row['notes'] !== null && $row['notes'] !== ''): ?>
                    <details class="small"><summary>Activity notes</summary>
                        <div class="text-break"><?php echo nl2br($e($row['notes'])); ?></div>
                    </details>
                    <?php endif; ?>
                </td>
                <td><?php echo $e($date); ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <nav class="small d-flex flex-wrap gap-2" aria-label="Contributing records pages">
            <span><?php echo $e($pager->getTotalRows() . ' records · page ' . $pager->getCurrentPage() . ' of ' . $pager->getTotalPages()); ?></span>
            <?php if ($pager->getCurrentPage() > 1): ?><a href="<?php echo $attr($detailUrl($pager->getCurrentPage()-1)); ?>">Previous records</a><?php endif; ?>
            <?php if ($pager->getCurrentPage() < $pager->getTotalPages()): ?><a href="<?php echo $attr($detailUrl($pager->getCurrentPage()+1)); ?>">Next records</a><?php endif; ?>
        </nav>
    <?php endif; ?>
    </div>
</section>
<?php endif; ?>
</main>
<?php TemplateUtility::printFooter(); ?>
