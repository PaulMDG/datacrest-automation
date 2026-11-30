<?php
/** @var string $brand @var bool $paused @var array $flash @var callable $can @var bool $courses */
$here = uri_string();
?>
<div class="container-fluid" style="margin-top:10px">
    <h3 style="margin-top:0">SEO and AI search <small><?= esc($brand) ?></small></h3>
    <ul class="nav nav-tabs" style="margin-bottom:15px">
        <li class="<?= $here === 'admin/automation/seo' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/seo') ?>">Overview</a></li>
        <li class="<?= $here === 'admin/automation/seo/issues' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/seo/issues') ?>">Issues</a></li>
        <li class="<?= $here === 'admin/automation/seo/crawlers' ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/seo/crawlers') ?>">Crawlers</a></li>
        <li class="<?= str_starts_with($here, 'admin/automation/seo/duplicates') ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/seo/duplicates') ?>">Duplicate courses</a></li>
        <li class="<?= str_starts_with($here, 'admin/automation/seo/changes') ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/seo/changes') ?>">Changes</a></li>
        <?php if ($courses): ?>
            <li><a href="<?= site_url('admin/automation') ?>">AI courses</a></li>
        <?php endif ?>
    </ul>
    <?php if ($paused): ?>
        <div class="alert alert-warning">SEO automation is paused or off. You can look around; nothing is checked or refreshed until it is resumed.</div>
    <?php endif ?>
    <?php foreach (['success' => 'success', 'warning' => 'warning', 'error' => 'danger'] as $k => $cls): ?>
        <?php if (! empty($flash[$k])): ?><div class="alert alert-<?= $cls ?>"><?= esc($flash[$k]) ?></div><?php endif ?>
    <?php endforeach ?>
</div>
