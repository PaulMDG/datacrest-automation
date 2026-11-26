<?php /** @var array $r */
$t = $r['totals'];
$max = max(0.000001, ...array_map(static fn ($d) => (float) $d['usd'], $r['by_day'] ?: [['usd' => 0]]));
?>
<div class="container-fluid">
    <?php if (! empty($r['error'])): ?><div class="alert alert-danger"><?= esc($r['error']) ?></div><?php endif ?>
    <form method="get" class="form-inline" style="margin-bottom:10px">
        <input type="date" name="from" value="<?= esc($r['from'], 'attr') ?>" class="form-control input-sm"> to
        <input type="date" name="to" value="<?= esc($r['to'], 'attr') ?>" class="form-control input-sm">
        <button class="btn btn-default btn-sm">Show</button>
        <span class="text-muted small">Dates are local (site time zone). Costs are what the AI provider charges at the prices set in Settings.</span>
    </form>
    <div class="row">
        <div class="col-sm-3"><div class="well well-sm text-center"><div class="small text-muted">AI cost</div><h3 style="margin:4px 0">$<?= number_format((float) $t['usd'], 2) ?></h3></div></div>
        <div class="col-sm-3"><div class="well well-sm text-center"><div class="small text-muted">Calls (errors)</div><h3 style="margin:4px 0"><?= (int) $t['calls'] ?> <small>(<?= (int) $t['errors'] ?>)</small></h3></div></div>
        <div class="col-sm-3"><div class="well well-sm text-center"><div class="small text-muted">Courses published</div><h3 style="margin:4px 0"><?= (int) $r['published'] ?></h3></div></div>
        <div class="col-sm-3"><div class="well well-sm text-center"><div class="small text-muted">AI cost per published course</div><h3 style="margin:4px 0"><?= $r['per_course'] !== null ? '$' . number_format((float) $r['per_course'], 2) : '—' ?></h3></div></div>
    </div>
    <p class="small">Budget now: today $<?= number_format((float) $r['budget']['today'], 2) ?> of $<?= number_format((float) $r['budget']['daily_cap'], 2) ?>,
        this month $<?= number_format((float) $r['budget']['month'], 2) ?> of $<?= number_format((float) $r['budget']['monthly_cap'], 2) ?>.</p>
    <div class="row">
        <div class="col-md-6"><h5>By day</h5>
            <table class="table table-condensed small">
                <thead><tr><th>Day</th><th>Calls</th><th>Cost</th><th style="width:40%"></th></tr></thead>
                <?php foreach ($r['by_day'] as $d): ?>
                    <tr><td><?= esc($d['day']) ?></td><td><?= (int) $d['calls'] ?><?= (int) $d['errors'] ? ' <span class="text-danger">(' . (int) $d['errors'] . ' err)</span>' : '' ?></td>
                        <td>$<?= number_format((float) $d['usd'], 4) ?></td>
                        <td><div style="background:#5b9bd5;height:10px;width:<?= round((float) $d['usd'] / $max * 100) ?>%"></div></td></tr>
                <?php endforeach ?>
                <?php if (! $r['by_day']): ?><tr><td colspan="4" class="text-muted">No AI calls in this period.</td></tr><?php endif ?>
            </table></div>
        <div class="col-md-6"><h5>By task and model</h5>
            <table class="table table-condensed small">
                <thead><tr><th>Task</th><th>Model</th><th>Calls</th><th>Tokens in / out</th><th>Cost</th></tr></thead>
                <?php foreach ($r['by_task'] as $x): ?>
                    <tr><td><?= esc($x['task']) ?></td><td><?= esc($x['model']) ?></td><td><?= (int) $x['calls'] ?></td>
                        <td><?= number_format((int) $x['tin']) ?> / <?= number_format((int) $x['tout']) ?></td><td>$<?= number_format((float) $x['usd'], 4) ?></td></tr>
                <?php endforeach ?>
            </table></div>
    </div>
</div>
