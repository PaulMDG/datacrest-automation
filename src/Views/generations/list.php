<?php /** @var array $filters @var int $page @var list<array> $rows @var int $total @var array $counts @var array $areas @var array $genLabels @var float $threshold @var string $base */
$cls = ['needs_review' => 'info', 'manual_review' => 'warning', 'content_approved' => 'success', 'failed' => 'danger', 'rejected' => 'default', 'queued' => 'default', 'generating' => 'primary']; ?>
<div class="container-fluid">
    <ul class="list-inline">
        <li><a href="<?= site_url($base) ?>" class="<?= $filters['status'] === '' ? 'label label-primary' : '' ?>">All (<?= array_sum($counts) ?>)</a></li>
        <?php foreach ($genLabels as $k => $l): if (! $counts[$k]) { continue; } ?>
            <li><a href="<?= site_url($base) . '?status=' . $k ?>" class="<?= $filters['status'] === $k ? 'label label-primary' : '' ?>"><?= esc($l) ?> (<?= $counts[$k] ?>)</a></li>
        <?php endforeach ?>
    </ul>
    <form class="form-inline" method="get" action="<?= site_url($base) ?>" style="margin-bottom:10px">
        <input type="hidden" name="status" value="<?= esc($filters['status'], 'attr') ?>">
        <select name="area_id" class="form-control input-sm"><option value="">All areas</option>
            <?php foreach ($areas as $id => $n): ?><option value="<?= $id ?>" <?= $filters['area_id'] === $id ? 'selected' : '' ?>><?= esc($n) ?></option><?php endforeach ?>
        </select>
        <label class="checkbox-inline"><input type="checkbox" name="specialist" value="1" <?= $filters['specialist'] ? 'checked' : '' ?>> Specialist topics only</label>
        <input type="text" name="q" class="form-control input-sm" placeholder="Title contains" value="<?= esc($filters['q'], 'attr') ?>">
        <button class="btn btn-default btn-sm">Filter</button>
    </form>
    <table class="table table-condensed table-hover table-bordered">
        <thead><tr><th>#</th><th>Course</th><th>Area</th><th>Days</th><th>Quality</th><th>Checks</th><th>Status</th><th>Source</th><th>Versions</th><th>AI cost</th><th>Created (UTC)</th></tr></thead>
        <tbody>
        <?php if (! $rows): ?><tr><td colspan="11"><em>No generated courses<?= array_filter($filters) ? ' match these filters' : ' yet. Approve recommendations and use "Generate Approved Courses", or write a specific course.' ?></em></td></tr><?php endif ?>
        <?php foreach ($rows as $g): ?>
            <tr>
                <td><?= (int) $g['id'] ?></td>
                <td><a href="<?= site_url($base . '/' . $g['id']) ?>"><?= esc($g['title']) ?></a><?= (int) $g['specialist_flag'] ? ' <span class="label label-warning">specialist</span>' : '' ?></td>
                <td><?= esc($areas[$g['area_id']] ?? '#' . $g['area_id']) ?></td>
                <td><?= (int) $g['duration'] ?></td>
                <td><?= $g['quality_score'] === null ? '—' : '<span class="' . ((float) $g['quality_score'] >= $threshold ? 'text-success' : 'text-danger') . '">' . number_format((float) $g['quality_score'], 0) . '</span>' ?></td>
                <td><?= $g['mandatory_ok'] === null ? '—' : ((int) $g['mandatory_ok'] ? '<span class="text-success">pass</span>' : '<span class="text-danger">fail</span>') ?></td>
                <td><span class="label label-<?= $cls[$g['status']] ?? 'default' ?>"><?= esc($genLabels[$g['status']] ?? $g['status']) ?></span></td>
                <td><?= esc($g['source']) ?></td>
                <td><?= (int) $g['current_version'] ?></td>
                <td>$<?= number_format((float) $g['cost_usd'], 4) ?></td>
                <td><?= esc(substr($g['created_at'], 0, 16)) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?php if ($total > 50): ?><ul class="pagination pagination-sm"><?php for ($p = 1; $p <= min((int) ceil($total / 50), 30); $p++): ?>
        <li class="<?= $p === $page ? 'active' : '' ?>"><a href="<?= site_url($base) . '?' . http_build_query(array_filter($filters) + ['page' => $p]) ?>"><?= $p ?></a></li><?php endfor ?></ul><?php endif ?>
</div>
