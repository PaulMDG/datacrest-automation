<?php
/** @var string $brand @var bool $paused @var array $flash @var callable $can @var string $base */
$here = uri_string();
?>
<div class="container-fluid" style="margin-top:10px">
    <h3 style="margin-top:0">AI courses <small><?= esc($brand) ?></small></h3>
    <ul class="nav nav-tabs" style="margin-bottom:15px">
        <li class="<?= $here === $base ? 'active' : '' ?>"><a href="<?= site_url($base) ?>">Recommendations</a></li>
        <?php if ($can('auto_course.recommend')): ?>
            <li class="<?= $here === $base . '/new' ? 'active' : '' ?>"><a href="<?= site_url($base . '/new') ?>">Ask for recommendations</a></li>
        <?php endif ?>
        <li class="<?= str_starts_with($here, 'admin/automation/courses') ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/courses') ?>">Generated courses</a></li>
        <?php if ($can('auto_course.generate')): ?>
            <li class="<?= $here === 'admin/automation/courses/new' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/courses/new') ?>">Write a specific course</a></li>
        <?php endif ?>
        <li><a href="<?= site_url('admin/automation') ?>">Automation status</a></li>
    </ul>
    <?php if ($paused): ?>
        <div class="alert alert-warning">Automation is paused. You can look around, but nothing can be requested or decided until it is resumed.</div>
    <?php endif ?>
    <?php foreach (['success' => 'success', 'warning' => 'warning', 'error' => 'danger'] as $k => $cls): ?>
        <?php if (! empty($flash[$k])): ?><div class="alert alert-<?= $cls ?>"><?= esc($flash[$k]) ?></div><?php endif ?>
    <?php endforeach ?>
    <p class="text-muted small">Recommendations are based on your existing catalogue and the business priorities set for this brand.
        They are <strong>not</strong> market-demand or search-volume data. Scores are explained on each recommendation.</p>
</div>
