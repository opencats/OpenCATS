<?php TemplateUtility::printHeader('Management Dashboard', array('modules/reports/reports.css', 'js/chartjs/chart.umd.min.js', 'js/charts.js')); ?>
<?php TemplateUtility::printHeaderBlock(); ?>
<?php TemplateUtility::printTabs($this->active); ?>
<?php TemplateUtility::printQuickSearch(); ?>
<main id="main" class="container-fluid py-2">
    <?php include __DIR__ . '/ManagementDashboardContent.tpl'; ?>
</main>
<?php TemplateUtility::printFooter(); ?>
