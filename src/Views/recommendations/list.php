<?php
/**
 * @var array $filters @var int $page @var list<array> $rows @var int $total @var array $counts @var array $areas
 * @var list<array> $requests @var bool $generationAvailable @var array $labels @var callable $can @var string $base
 */
$verdictLabel = ['none' => '', 'related' => 'related', 'possible_duplicate' => 'possible duplicate', 'duplicate' => 'duplicate', 'previously_rejected' => 'rejected before'];
$verdictCls   = ['related' => 'default', 'possible_duplicate' => 'warning', 'duplicate' => 'danger', 'previously_rejected' => 'danger'];
$query        = '?' . http_build_query(array_filter($filters + ['page' => $page > 1 ? $page : null], static fn ($v) => $v !== '' && $v !== 0 && $v !== null));
?>
<div class="container-fluid">
    <ul class="list-inline">
        <li><a href="<?= site_url($base) ?>" class="<?= $filters['status'] === '' ? 'label label-primary' : '' ?>">All (<?= array_sum($counts) ?>)</a></li>
        <?php foreach ($labels as $k => $l): if (! $counts[$k]) { continue; } ?>
            <li><a href="<?= site_url($base) . '?status=' . $k ?>" class="<?= $filters['status'] === $k ? 'label label-primary' : '' ?>"><?= esc($l) ?> (<?= $counts[$k] ?>)</a></li>
        <?php endforeach ?>
    </ul>

    <form class="form-inline" method="get" action="<?= site_url($base) ?>" style="margin-bottom:10px">
        <input type="hidden" name="status" value="<?= esc($filters['status'], 'attr') ?>">
        <select name="area_id" class="form-control input-sm">
            <option value="">All areas</option>
            <?php foreach ($areas as $id => $name): ?>
                <option value="<?= $id ?>" <?= $filters['area_id'] === $id ? 'selected' : '' ?>><?= esc($name) ?></option>
            <?php endforeach ?>
        </select>
        <select name="source" class="form-control input-sm">
            <option value="">Any source</option>
            <?php foreach (['manual' => 'Manual request', 'gap' => 'Gap discovery', 'scheduled' => 'Scheduled', 'regenerate' => 'Regenerated'] as $k => $l): ?>
                <option value="<?= $k ?>" <?= $filters['source'] === $k ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach ?>
        </select>
        <input type="number" name="min_score" min="0" max="100" class="form-control input-sm" style="width:110px" placeholder="Min score" value="<?= esc($filters['min_score'], 'attr') ?>">
        <input type="text" name="q" class="form-control input-sm" placeholder="Title contains" value="<?= esc($filters['q'], 'attr') ?>">
        <button class="btn btn-default btn-sm">Filter</button>
    </form>

    <form method="post" action="<?= site_url($base . '/bulk') ?>" id="rec-bulk">
        <?= csrf_field() ?>
        <input type="hidden" name="back" value="<?= esc($query, 'attr') ?>">
        <table class="table table-condensed table-hover table-bordered">
            <thead><tr>
                <th style="width:28px"><input type="checkbox" id="rec-all" title="Select all on this page"></th>
                <th>#</th><th>Proposed course</th><th>Area</th><th>Days</th><th>Score</th><th>Confidence</th><th>Similar</th><th>Status</th><th>Source</th><th>Date (UTC)</th>
            </tr></thead>
            <tbody>
            <?php if (! $rows): ?>
                <tr><td colspan="11"><em>No recommendations<?= array_filter($filters) ? ' match these filters' : ' yet' ?>.</em></td></tr>
            <?php endif ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" class="rec-cb"></td>
                    <td><?= (int) $r['id'] ?></td>
                    <td><a href="<?= site_url($base . '/' . $r['id']) ?>"><?= esc($r['title']) ?></a></td>
                    <td><?= esc($areas[$r['area_id']] ?? ('#' . $r['area_id'])) ?></td>
                    <td><?= (int) $r['duration'] ?></td>
                    <td><?= $r['score_total'] === null ? '—' : number_format((float) $r['score_total'], 0) ?></td>
                    <td><?= $r['confidence'] === null ? '—' : number_format((float) $r['confidence'], 0) . '%' ?></td>
                    <td><?php if ($verdictLabel[$r['similarity_verdict']] ?? ''): ?><span class="label label-<?= $verdictCls[$r['similarity_verdict']] ?>"><?= esc($verdictLabel[$r['similarity_verdict']]) ?> <?= number_format((float) $r['similarity_max'], 0) ?>%</span><?php endif ?></td>
                    <td><?= esc($labels[$r['status']] ?? $r['status']) ?></td>
                    <td><?= esc($r['source']) ?></td>
                    <td><?= esc(substr($r['created_at'], 0, 16)) ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>

        <?php if ($rows): ?>
        <div class="form-inline well well-sm">
            With selected:
            <select name="action" class="form-control input-sm">
                <option value="">— choose —</option>
                <?php if ($can('auto_course.approve_recommendation')): ?>
                    <option value="approve">Approve</option>
                    <option value="reject">Reject</option>
                    <option value="defer">Defer</option>
                <?php endif ?>
                <?php if ($can('auto_course.recommend')): ?><option value="regenerate">Regenerate (replace with a new idea)</option><?php endif ?>
            </select>
            <input type="text" name="note" class="form-control input-sm" style="width:300px" maxlength="1000" placeholder="Note / reason (optional)">
            <button class="btn btn-primary btn-sm" onclick="return confirm('Apply to the selected recommendations?')">Apply</button>
            <?php if ($can('auto_course.generate')): ?>
                <button class="btn btn-success btn-sm pull-right" formaction="<?= site_url($base . '/generate') ?>"
                    <?= $generationAvailable ? '' : 'disabled title="Course generation is added in Milestone 3"' ?>
                    onclick="return confirm('Queue full course generation for the selected APPROVED recommendations?')">Generate Approved Courses</button>
            <?php endif ?>
        </div>
        <?php endif ?>
    </form>

    <?php if ($total > 50): $pages = (int) ceil($total / 50); ?>
        <ul class="pagination pagination-sm">
            <?php for ($p = 1; $p <= min($pages, 30); $p++): ?>
                <li class="<?= $p === $page ? 'active' : '' ?>"><a href="<?= site_url($base) . '?' . http_build_query(array_filter($filters) + ['page' => $p]) ?>"><?= $p ?></a></li>
            <?php endfor ?>
        </ul>
    <?php endif ?>

    <h4>Recent requests</h4>
    <table class="table table-condensed small">
        <thead><tr><th>Job</th><th>Requested (UTC)</th><th>Area</th><th>Count</th><th>Status</th><th>Result</th></tr></thead>
        <tbody>
        <?php if (! $requests): ?><tr><td colspan="6"><em>None yet.</em></td></tr><?php endif ?>
        <?php foreach ($requests as $j): $p = json_decode($j['payload'], true) ?: []; $res = json_decode((string) $j['result'], true) ?: []; ?>
            <tr>
                <td><?= (int) $j['id'] ?></td>
                <td><?= esc(substr($j['created_at'], 0, 16)) ?></td>
                <td><?= esc($areas[$p['area_id'] ?? 0] ?? '#' . ($p['area_id'] ?? '?')) ?></td>
                <td><?= (int) ($p['count'] ?? 0) ?></td>
                <td><?= esc($j['status'] === 'queued' && $j['attempts'] > 0 ? 'waiting to retry' : $j['status']) ?></td>
                <td><?php if ($j['status'] === 'done'): ?>
                        <?= (int) ($res['created'] ?? 0) ?> new, <?= (int) ($res['duplicates'] ?? 0) ?> duplicate<?= ! empty($res['dropped']) ? ', ' . count($res['dropped']) . ' refused by checks' : '' ?>
                        <?= isset($res['cost_usd']) ? ' · $' . number_format((float) $res['cost_usd'], 4) : '' ?>
                    <?php elseif ($j['last_error']): ?><span class="text-danger"><?= esc(mb_substr($j['last_error'], 0, 160)) ?></span><?php endif ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
<script>
document.getElementById('rec-all') && document.getElementById('rec-all').addEventListener('change', function () {
    document.querySelectorAll('.rec-cb').forEach(function (cb) { cb.checked = this.checked; }, this);
});
</script>
