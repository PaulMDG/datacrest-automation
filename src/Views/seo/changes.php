<?php
/** @var array $res @var string $status @var int $pageNo @var array $counts @var bool $applyOn @var array $names */
$pages = max(1, (int) ceil($res['total'] / 50));
?>
<div class="container-fluid">
    <p class="small text-muted">Every change applied to the website from here, with what it did. <strong>Undo</strong> republishes the courses and removes the redirects,
        provided nobody changed them since. Applying is <?= $applyOn ? '<strong>on</strong>' : '<strong>off</strong> (Settings → SEO)' ?>; undo always works.</p>
    <p class="small">
        <a href="?status=" class="<?= $status === '' ? 'text-strong' : '' ?>">All</a> ·
        <a href="?status=applied">Applied (<?= number_format($counts['applied']) ?>)</a> ·
        <a href="?status=reverted">Undone (<?= number_format($counts['reverted']) ?>)</a> ·
        <span class="text-muted"><?= number_format($counts['rules']) ?> active address rule(s) · <?= number_format($counts['unpublished_today']) ?> course(s) unpublished today</span>
    </p>
    <?php if (! $res['rows']): ?>
        <p class="text-muted">No changes yet. Approved merge and unpublish decisions can be applied from their group page under Duplicate courses.</p>
    <?php else: ?>
        <table class="table table-condensed small">
            <thead><tr><th>#</th><th>Change</th><th>Applied</th><th>By</th><th>Status</th><th>Check</th></tr></thead>
            <?php foreach ($res['rows'] as $r): $checks = json_decode((string) $r['checks'], true) ?: []; $bad = count(array_filter($checks, static fn ($c) => ! $c['ok'])); ?>
                <tr>
                    <td><a href="<?= site_url('admin/automation/seo/changes/' . (int) $r['id']) ?>"><?= (int) $r['id'] ?></a></td>
                    <td><?= esc($r['summary']) ?><?php if ($r['source'] === 'dup_group'): ?> <a class="text-muted" href="<?= site_url('admin/automation/seo/duplicates/' . (int) $r['source_id']) ?>">group #<?= (int) $r['source_id'] ?></a><?php endif ?></td>
                    <td><?= esc(substr((string) $r['applied_at'], 0, 16)) ?></td>
                    <td><?= esc($names[(int) $r['applied_by']] ?? '') ?></td>
                    <td><?= $r['status'] === 'applied' ? '<span class="label label-success">applied</span>' : '<span class="label label-default">undone ' . esc(substr((string) $r['reverted_at'], 0, 10)) . '</span>' ?></td>
                    <td><?= $checks ? ($bad ? '<span class="text-danger">' . $bad . ' wrong</span>' : '<span class="text-success">OK</span>') : '<span class="text-muted">—</span>' ?></td>
                </tr>
            <?php endforeach ?>
        </table>
        <?php if ($pages > 1): ?><p class="small">Page <?= $pageNo ?> of <?= $pages ?>
            <?php if ($pageNo > 1): ?><a href="?status=<?= esc($status) ?>&page=<?= $pageNo - 1 ?>">&larr; newer</a><?php endif ?>
            <?php if ($pageNo < $pages): ?><a href="?status=<?= esc($status) ?>&page=<?= $pageNo + 1 ?>">older &rarr;</a><?php endif ?></p><?php endif ?>
    <?php endif ?>
</div>
