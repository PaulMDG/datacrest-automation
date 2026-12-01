<?php
/** @var string $brand @var bool $paused @var array $flash @var callable $can @var string $base @var bool $seo */
$here = uri_string();
?>
<div class="container-fluid" style="margin-top:10px">
    <h3 style="margin-top:0">AI courses <small><?= esc($brand) ?></small></h3>
    <ul class="nav nav-tabs" style="margin-bottom:15px">
        <li class="<?= $here === 'admin/automation' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation') ?>">Overview</a></li>
        <li class="<?= $here === 'admin/automation/pipeline' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/pipeline') ?>">Pipeline</a></li>
        <li class="<?= str_starts_with($here, 'admin/automation/recommendations') && $here !== 'admin/automation/recommendations/new' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/recommendations') ?>">Recommendations</a></li>
        <?php if ($can('auto_course.recommend')): ?>
            <li class="<?= $here === 'admin/automation/recommendations/new' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/recommendations/new') ?>">Ask for recommendations</a></li>
        <?php endif ?>
        <li class="<?= str_starts_with($here, 'admin/automation/courses') && ! in_array($here, ['admin/automation/courses/new', 'admin/automation/courses/list'], true) ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/courses') ?>">Generated courses</a></li>
        <?php if ($can('auto_course.generate')): ?>
            <li class="<?= $here === 'admin/automation/courses/new' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/courses/new') ?>">Write a specific course</a></li>
            <li class="<?= $here === 'admin/automation/courses/list' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/courses/list') ?>">Title list</a></li>
        <?php endif ?>
        <li class="<?= $here === 'admin/automation/published' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/published') ?>">Published</a></li>
        <li class="<?= $here === 'admin/automation/costs' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/costs') ?>">AI costs</a></li>
        <li class="<?= $here === 'admin/automation/audit' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/audit') ?>">Audit log</a></li>
        <?php if ($can('auto_course.settings')): ?>
            <li class="<?= $here === 'admin/automation/settings' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/settings') ?>">Settings</a></li>
        <?php endif ?>
        <li><a href="<?= site_url('admin/automation/health') ?>">Health</a></li>
        <?php if (! empty($seo)): ?>
            <li><a href="<?= site_url('admin/automation/seo') ?>">SEO</a></li>
        <?php endif ?>
    </ul>
    <?php if ($paused): ?>
        <div class="alert alert-warning">Automation is paused. You can look around, but nothing can be requested or decided until it is resumed.</div>
    <?php endif ?>
    <?php foreach (['success' => 'success', 'warning' => 'warning', 'error' => 'danger'] as $k => $cls): ?>
        <?php if (! empty($flash[$k])): ?><div class="alert alert-<?= $cls ?>"><?= esc($flash[$k]) ?></div><?php endif ?>
    <?php endforeach ?>
    <?php if (str_starts_with($here, 'admin/automation/recommendations')): ?>
    <p class="text-muted small">Recommendations are based on your existing catalogue and the business priorities set for this brand.
        They are <strong>not</strong> market-demand or search-volume data. Scores are explained on each recommendation.</p>
    <?php endif ?>
</div>
