<?php /** @var array $res @var array $filters @var int $page @var array $areas */
$qs = static fn (array $extra) => http_build_query(array_filter($extra + ['from' => $res['from'], 'to' => $res['to'], 'area_id' => $filters['area_id'] ?: null, 'q' => $filters['q'] ?: null]));
?>
<div class="container-fluid">
    <?php if (! empty($res['error'])): ?><div class="alert alert-danger"><?= esc($res['error']) ?></div><?php endif ?>
    <form method="get" class="form-inline" style="margin-bottom:10px">
        <input type="date" name="from" value="<?= esc($res['from'], 'attr') ?>" class="form-control input-sm"> to
        <input type="date" name="to" value="<?= esc($res['to'], 'attr') ?>" class="form-control input-sm">
        <select name="area_id" class="form-control input-sm"><option value="">All areas</option>
            <?php foreach ($areas as $id => $n): ?><option value="<?= (int) $id ?>"<?= (int) $filters['area_id'] === (int) $id ? ' selected' : '' ?>><?= esc($n) ?></option><?php endforeach ?></select>
        <input name="q" value="<?= esc($filters['q'], 'attr') ?>" placeholder="Title contains" class="form-control input-sm">
        <button class="btn btn-default btn-sm">Show</button>
        <a class="btn btn-link btn-sm" href="?<?= $qs(['format' => 'csv']) ?>">Download CSV</a>
    </form>
    <p><strong><?= (int) $res['total'] ?></strong> course(s) published · AI cost for them $<?= number_format((float) $res['cost'], 2) ?></p>
    <table class="table table-condensed table-striped small">
        <thead><tr><th>Published (UTC)</th><th>Course</th><th>Area</th><th>Days</th><th>Quality</th><th>AI cost</th><th>Dates</th><th>Checks</th></tr></thead>
        <tbody>
        <?php foreach ($res['rows'] as $r): ?>
            <tr>
                <td><?= esc(substr((string) $r['published_at'], 0, 16)) ?></td>
                <td><a href="<?= site_url('admin/automation/courses/' . (int) $r['id']) ?>"><?= esc($r['title']) ?></a>
                    <?php if ($r['published_url']): ?> · <a href="<?= esc($r['published_url'], 'attr') ?>" target="_blank" rel="noopener">ID <?= (int) $r['course_id'] ?></a><?php endif ?>
                    <?= $r['expert_reviewed_by'] ? '<br><span class="text-muted">expert: ' . esc($r['expert_reviewed_by']) . '</span>' : '' ?></td>
                <td><?= esc($areas[$r['area_id']] ?? '') ?></td><td><?= (int) $r['duration'] ?></td>
                <td><?= $r['quality_score'] !== null ? number_format((float) $r['quality_score'], 0) : '—' ?></td>
                <td>$<?= number_format((float) $r['cost_usd'], 4) ?></td><td><?= (int) $r['schedule_dates'] ?></td>
                <td><?= (int) $r['checks_ok'] ? '<span class="text-success">all pass</span>' : '<span class="text-warning">needs attention</span>' ?></td>
            </tr>
        <?php endforeach ?>
        <?php if (! $res['rows']): ?><tr><td colspan="8" class="text-muted">Nothing published in this period.</td></tr><?php endif ?>
        </tbody>
    </table>
    <?php if ($res['total'] > $page * 50): ?><a class="btn btn-default btn-sm" href="?<?= $qs(['page' => $page + 1]) ?>">Next page</a><?php endif ?>
    <?php if ($page > 1): ?><a class="btn btn-default btn-sm" href="?<?= $qs(['page' => $page - 1]) ?>">Previous page</a><?php endif ?>
</div>
