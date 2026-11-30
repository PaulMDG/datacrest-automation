<?php
/** @var array $res @var array $f @var int $pageNo @var array $counts @var array $runs @var ?array $running @var array $areas @var ?string $why @var callable $can */
$st = ['open' => 'To decide', 'changed' => 'Changed since decision', 'decided' => 'Waiting for approval', 'approved' => 'Approved', 'applied' => 'Applied', 'gone' => 'Gone'];
$n  = static fn ($k, $s) => (int) ($counts[$k][$s]['groups'] ?? 0);
$qs = static fn (array $over) => '?' . http_build_query(array_filter($over + $f, static fn ($v) => $v !== '' && $v !== 0));
?>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-8">
            <p class="small text-muted">Published courses that compete with each other: <strong>same address</strong> (only the oldest can be opened) or <strong>same meaning</strong>
                (titles in the same area that mean almost the same). Deciding and approving change nothing on the website. An approver can then <strong>apply</strong>
                an approved merge or unpublish decision (versioned, undo under Changes); other approved decisions are a to-do list for the course editors (CSV).</p>
        </div>
        <div class="col-md-4 text-right">
            <?php if ($running): ?><span class="text-info">Search running since <?= esc($running['started_at']) ?> UTC…</span>
            <?php elseif ($can('auto_seo_geo.manage') && ! $why): ?><?= form_open('admin/automation/seo/duplicates/run', ['style' => 'display:inline']) ?><button class="btn btn-default btn-sm">Search again</button><?= form_close() ?><?php endif ?>
            <a class="btn btn-default btn-sm" href="<?= site_url('admin/automation/seo/duplicates/bulk') ?>">Bulk: safe same-address groups</a>
            <a class="btn btn-default btn-sm" href="<?= site_url('admin/automation/seo/duplicates') ?>?format=csv">Approved actions (CSV)</a>
            <?php if ($runs): $r = $runs[0]; ?><div class="small text-muted" style="margin-top:4px">Last search: <?= esc(substr((string) $r['started_at'], 0, 16)) ?> UTC, <?= esc($r['status']) ?>
                <?= $r['status'] === 'ok' ? '· similarity ≥ ' . esc((string) ($r['stats']['threshold'] ?? '')) : '' ?></div><?php endif ?>
        </div>
    </div>
    <table class="table table-condensed small" style="width:auto">
        <tr><th></th><?php foreach ($st as $s => $l): ?><th class="text-right"><?= esc($l) ?></th><?php endforeach ?></tr>
        <?php foreach (['slug' => 'Same address', 'meaning' => 'Same meaning'] as $k => $l): ?>
            <tr><td><?= esc($l) ?></td><?php foreach ($st as $s => $_): ?><td class="text-right"><a href="<?= $qs(['kind' => $k, 'status' => $s, 'page' => 1]) ?>"><?= number_format($n($k, $s)) ?></a></td><?php endforeach ?></tr>
        <?php endforeach ?>
    </table>
    <form class="form-inline" method="get" style="margin-bottom:10px">
        <select name="kind" class="form-control input-sm"><option value="">Both kinds</option><option value="slug" <?= $f['kind'] === 'slug' ? 'selected' : '' ?>>Same address</option><option value="meaning" <?= $f['kind'] === 'meaning' ? 'selected' : '' ?>>Same meaning</option></select>
        <select name="status" class="form-control input-sm"><option value="todo" <?= $f['status'] === 'todo' ? 'selected' : '' ?>>To decide (incl. changed)</option><?php foreach ($st as $s => $l): ?><option value="<?= $s ?>" <?= $f['status'] === $s ? 'selected' : '' ?>><?= esc($l) ?></option><?php endforeach ?><option value="all" <?= $f['status'] === 'all' ? 'selected' : '' ?>>All current</option></select>
        <select name="area_id" class="form-control input-sm" style="max-width:260px"><option value="0">All areas</option><?php foreach ($areas as $id => $a): ?><option value="<?= $id ?>" <?= $f['area_id'] === $id ? 'selected' : '' ?>><?= esc($a) ?></option><?php endforeach ?></select>
        <input name="q" class="form-control input-sm" placeholder="Title words" value="<?= esc($f['q']) ?>">
        <button class="btn btn-default btn-sm">Filter</button> <span class="small text-muted"><?= number_format($res['total']) ?> group(s)</span>
    </form>
    <table class="table table-condensed table-hover small">
        <thead><tr><th>#</th><th>Kind</th><th>Courses</th><th>Area</th><th class="text-right">Similar</th><th class="text-right">Applications</th><th>Status</th></tr></thead>
        <?php foreach ($res['rows'] as $g): ?>
            <tr><td><a href="<?= site_url('admin/automation/seo/duplicates/' . (int) $g['id']) ?>"><?= (int) $g['id'] ?></a></td>
                <td><?= $g['kind'] === 'slug' ? 'address' : 'meaning' ?></td>
                <td><a href="<?= site_url('admin/automation/seo/duplicates/' . (int) $g['id']) ?>"><?= esc(mb_substr((string) ($g['facts'][0]['title'] ?? ''), 0, 90)) ?></a>
                    <?= (int) $g['size'] > 1 ? '<span class="text-muted">+ ' . ((int) $g['size'] - 1) . ' more</span>' : '' ?></td>
                <td><?= esc(mb_substr($areas[(int) $g['area_id']] ?? '', 0, 40)) ?></td>
                <td class="text-right"><?= $g['max_similarity'] !== null ? number_format((float) $g['max_similarity'], 3) : '' ?></td>
                <td class="text-right"><?= (int) $g['applications'] ?: '' ?></td>
                <td><?= esc($st[$g['status']] ?? $g['status']) ?><?= $g['decision'] ? ' · ' . esc($g['decision']) : '' ?></td></tr>
        <?php endforeach ?>
    </table>
    <?php if ($res['total'] > 50): ?>
        <ul class="pager"><?php if ($pageNo > 1): ?><li><a href="<?= $qs(['page' => $pageNo - 1]) ?>">Previous</a></li><?php endif ?>
            <?php if ($pageNo * 50 < $res['total']): ?><li><a href="<?= $qs(['page' => $pageNo + 1]) ?>">Next</a></li><?php endif ?></ul>
    <?php endif ?>
</div>
