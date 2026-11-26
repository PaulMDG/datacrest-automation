<?php /** @var array $stages @var array $areas */ ?>
<div class="container-fluid">
    <p class="text-muted small">Every course on its way to the website, oldest first in each stage. Red = waiting longer than usual for that stage.</p>
    <div class="row">
    <?php foreach ($stages as $key => $st): ?>
        <div class="col-md-4 col-lg-3">
            <div class="panel panel-<?= $key === 'attention' && $st['count'] ? 'danger' : ($key === 'published' ? 'success' : 'default') ?>">
                <div class="panel-heading"><strong><?= esc($st['label']) ?></strong> <span class="badge"><?= (int) $st['count'] ?></span></div>
                <?php if ($st['items']): ?>
                <ul class="list-group small" style="max-height:420px;overflow:auto">
                    <?php foreach ($st['items'] as $i): ?>
                        <li class="list-group-item<?= $i['stuck'] ? ' list-group-item-danger' : '' ?>">
                            <a href="<?= site_url($i['link']) ?>"><?= esc($i['title']) ?></a><br>
                            <span class="text-muted"><?= esc($i['status_label']) ?> · <?= esc($areas[$i['area_id']] ?? '') ?> · <?= (int) $i['age_days'] ?> day(s)</span>
                        </li>
                    <?php endforeach ?>
                    <?php if ($st['count'] > count($st['items'])): ?><li class="list-group-item text-muted">… and <?= $st['count'] - count($st['items']) ?> more</li><?php endif ?>
                </ul>
                <?php elseif ($key === 'published'): ?>
                    <div class="panel-body small"><a href="<?= site_url('admin/automation/published') ?>">See the published history</a></div>
                <?php endif ?>
            </div>
        </div>
    <?php endforeach ?>
    </div>
</div>
