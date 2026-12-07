<?php
$s = $this->settings;
$e = array('Template', 'escapeHtml');
$attr = array('Template', 'escapeAttr');
$index = CATSUtility::getIndexName();
?>
<?php TemplateUtility::printHeader('Stage Targets settings'); ?>
<?php TemplateUtility::printHeaderBlock(); ?>
<?php TemplateUtility::printTabs($this->active, $this->subActive); ?>
<main id="main" class="container-fluid py-2">
<a class="small" href="<?php echo $attr($index . '?m=settings&a=administration'); ?>">Administration</a>
<h1 class="h5">Stage Targets settings</h1>
<?php if ($this->saved): ?><p class="alert alert-success" role="status">Monthly targets saved.</p><?php endif; ?>
<?php if ($this->conflict !== ''): ?><p class="alert alert-warning" role="alert"><?php echo $e($this->conflict); ?></p><?php endif; ?>
<form method="get" action="<?php echo $attr($index); ?>" class="row g-2 align-items-end mb-3">
    <input type="hidden" name="m" value="settings"><input type="hidden" name="a" value="stageTargets">
    <div class="col-6 col-md-auto">
        <label class="form-label small mb-1" for="target-month">Month</label>
        <input type="month" id="target-month" name="month" class="form-control form-control-sm" value="<?php echo $attr($s['month']); ?>" required>
    </div>
    <div class="col-6 col-md-auto">
        <label class="form-label small mb-1" for="target-recruiter">Recruiter</label>
        <select id="target-recruiter" name="recruiter" class="form-select form-select-sm">
            <option value="">Select recruiter</option>
            <?php foreach ($s['users'] as $id=>$user): ?>
            <option value="<?php echo $attr($id); ?>" <?php if ($id === $s['user']) echo 'selected'; ?>><?php echo $e($user['name'] .
                ($user['access_level'] <= ACCESS_LEVEL_DISABLED ? ' (inactive)' : '')); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-12 col-md-auto"><button type="submit" class="btn btn-sm btn-outline-secondary">Load targets</button></div>
</form>
<?php if ($s['user'] !== null): ?>
<section class="card mb-3">
    <h2 class="card-header h6"><?php echo $e($s['users'][$s['user']]['name'] . ' · ' . $s['month']); ?></h2>
    <form method="post" action="<?php echo $attr($index . '?m=settings&a=stageTargets'); ?>" class="card-body">
        <input type="hidden" name="postback" value="postback">
        <input type="hidden" name="csrfToken" value="<?php echo $attr($_SESSION['CATS']->getCSRFToken()); ?>">
        <input type="hidden" name="recruiter" value="<?php echo $attr($s['user']); ?>">
        <input type="hidden" name="month" value="<?php echo $attr($s['month']); ?>">
        <input type="hidden" name="version" value="<?php echo $attr($s['current']['version']); ?>">
        <p class="small">Leave a target blank to clear it. A target of zero is unscored.</p>
        <?php foreach (StageTargets::MEASURES as $key=>$label): ?>
        <div class="row g-2 mb-2 align-items-center">
            <label for="target-<?php echo $attr($key); ?>" class="col-sm-5 col-lg-3 col-form-label"><?php echo $e($label); ?></label>
            <div class="col-sm-4 col-lg-2"><input type="number" min="0" max="2147483647" step="1" id="target-<?php echo $attr($key); ?>"
                name="targets[<?php echo $attr($key); ?>]" value="<?php echo $attr($s['current']['values'][$key] ?? ''); ?>" class="form-control form-control-sm"></div>
        </div>
        <?php endforeach; ?>
        <button class="btn btn-primary btn-sm" type="submit">Save targets</button>
    </form>
</section>
<section class="card">
    <h2 class="card-header h6 mb-0">Change history</h2>
    <?php if (!$s['history']): ?><p class="card-body small mb-0">No changes recorded for this month.</p>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-sm table-striped mb-0">
        <thead><tr><th scope="col">Measure</th><th scope="col">Previous</th><th scope="col">New</th><th scope="col">Changed by</th><th scope="col">Recorded at</th></tr></thead>
        <tbody>
        <?php foreach ($s['history'] as $row): ?>
        <tr>
            <th scope="row" class="fw-normal"><?php echo $e(StageTargets::MEASURES[substr($row['the_field'], 21)] ?? $row['the_field']); ?></th>
            <td><?php echo $e($row['previous_value'] ?? 'Blank'); ?></td>
            <td><?php echo $e($row['new_value'] ?? 'Blank'); ?></td>
            <td><?php echo $e($row['editor'] ?? ('User #' . $row['entered_by'])); ?></td>
            <td><?php echo $e($row['set_date']); ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php endif; ?>
</main>
<?php TemplateUtility::printFooter(); ?>
