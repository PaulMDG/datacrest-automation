<?php
/** @var array $o @var array $genLabels @var bool $canSettings @var array $labels */
$m  = $o['module'];
$b  = $o['budget'];
$pc = static fn (float $v, float $cap): int => $cap > 0 ? (int) min(100, round($v / $cap * 100)) : 0;
$hb = $o['worker'];
?>
<div class="container-fluid">
    <?php if ($m['available']): ?>
        <div class="alert alert-info">AUTO_COURSE is not active: <?= esc($m['available']) ?>.</div>
    <?php elseif ($m['paused']): ?>
        <div class="alert alert-warning"><strong>Paused:</strong> <?= esc($m['paused']) ?>. Nothing new is written, sent or charged until it is resumed.</div>
    <?php endif ?>

    <div class="row">
        <div class="col-md-6">
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Waiting for you</strong></div>
                <?php if (! $o['actions']): ?>
                    <div class="panel-body text-muted">Nothing is waiting.</div>
                <?php else: ?>
                    <ul class="list-group">
                    <?php foreach ($o['actions'] as $a): ?>
                        <li class="list-group-item"><span class="badge"><?= (int) $a['count'] ?></span><a href="<?= site_url($a['link']) ?>"><?= esc($a['label']) ?></a></li>
                    <?php endforeach ?>
                    </ul>
                <?php endif ?>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Published</strong></div>
                <div class="panel-body">
                    <p>Last 7 days: <strong><?= (int) $o['published_7'] ?></strong> · last 30 days: <strong><?= (int) $o['published_30'] ?></strong>
                        · <a href="<?= site_url('admin/automation/published') ?>">history</a></p>
                    <p class="small text-muted">Publishing: <?= $m['publishing'] ? 'on' : 'off' ?> · mode: <?= esc($m['mode']) ?></p>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="panel panel-default">
                <div class="panel-heading"><strong>AI spend</strong> <a class="small" href="<?= site_url('admin/automation/costs') ?>">report</a></div>
                <div class="panel-body">
                    <?php foreach ([['Today', $b['today'], $b['daily_cap']], ['This month', $b['month'], $b['monthly_cap']]] as [$l, $v, $cap]): ?>
                        <p style="margin-bottom:4px"><?= $l ?>: $<?= number_format((float) $v, 2) ?> of <?= $cap > 0 ? '$' . number_format((float) $cap, 2) : '<em>no budget set — AI calls are refused</em>' ?></p>
                        <div class="progress" style="height:10px;margin-bottom:10px"><div class="progress-bar progress-bar-<?= $pc($v, $cap) >= 80 ? 'warning' : 'success' ?>" style="width:<?= $pc($v, $cap) ?>%"></div></div>
                    <?php endforeach ?>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Background work</strong></div>
                <div class="panel-body small">
                    <?php foreach ($o['queue']['counts'] as $st => $n): ?><?= esc($st) ?>: <strong><?= (int) $n ?></strong> · <?php endforeach ?>
                    <br>Worker last seen: <?= $hb ? esc(substr((string) $hb['at'], 0, 16)) . ' UTC' : '<span class="text-warning">never</span>' ?>
                    <?= $o['queue']['oldest_queued_due'] ? ' · oldest waiting job due ' . esc(substr($o['queue']['oldest_queued_due'], 0, 16)) . ' UTC' : '' ?>
                    · <a href="<?= site_url('admin/automation/health') ?>">health checks</a>
                </div>
            </div>
            <?php if ($canSettings): ?>
            <div class="panel panel-<?= $m['emergency_stop'] || $m['module_paused'] ? 'warning' : 'default' ?>">
                <div class="panel-heading"><strong>Pause controls</strong></div>
                <div class="panel-body">
                    <?php foreach ([['auto_course.paused', 'AUTO_COURSE', $m['module_paused']], ['automation.paused', 'Emergency stop (all automation)', $m['emergency_stop']]] as [$k, $l, $on]): ?>
                        <form method="post" action="<?= site_url('admin/automation/settings/pause') ?>" style="display:inline-block;margin-right:8px"><?= csrf_field() ?>
                            <input type="hidden" name="switch" value="<?= $k ?>"><input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>"><input type="hidden" name="back" value="overview">
                            <button class="btn btn-sm btn-<?= $on ? 'success' : ($k === 'automation.paused' ? 'danger' : 'warning') ?>"
                                onclick="return confirm('<?= $on ? 'Resume' : 'Pause' ?> <?= esc($l, 'js') ?>?')"><?= $on ? 'Resume ' : 'Pause ' ?><?= esc($l) ?></button>
                        </form>
                    <?php endforeach ?>
                </div>
            </div>
            <?php endif ?>
        </div>
    </div>

    <div class="row">
        <div class="col-md-6"><h5>Recommendations by status</h5>
            <table class="table table-condensed small"><?php foreach ($o['recommendations'] as $st => $n): ?><tr><td><a href="<?= site_url('admin/automation/recommendations?status=' . $st) ?>"><?= esc($labels[$st] ?? $st) ?></a></td><td><?= (int) $n ?></td></tr><?php endforeach ?></table></div>
        <div class="col-md-6"><h5>Generated courses by status</h5>
            <table class="table table-condensed small"><?php foreach ($o['generations'] as $st => $n): ?><tr><td><a href="<?= site_url('admin/automation/courses?status=' . $st) ?>"><?= esc($genLabels[$st] ?? $st) ?></a></td><td><?= (int) $n ?></td></tr><?php endforeach ?></table></div>
    </div>
</div>
