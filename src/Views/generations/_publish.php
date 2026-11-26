<?php
/**
 * Publishing panel (Milestone 4).
 * @var array $g @var string $base @var array $publish {readiness, pub, pubs, canPublish, canDownload, autoPost, sheetLabel}
 */
$pub   = $publish['pub'];
$st    = $g['status'];
$id    = (int) $g['id'];
$chk   = $pub && $pub['checks'] ? json_decode($pub['checks'], true) : [];
$crit  = \Datacrest\Automation\Modules\AutoCourse\Publish\PublishService::CRITICAL;
$after = in_array($st, ['content_approved', 'uploading', 'upload_failed', 'awaiting_import', 'import_problem', 'published', 'publish_problem'], true);
if (! $after) {
    return;
}
$colour = ['published' => 'success', 'publish_problem' => 'warning', 'import_problem' => 'danger', 'upload_failed' => 'danger'][$st] ?? 'info';
?>
<div class="panel panel-<?= $colour ?>">
    <div class="panel-heading"><strong>Website</strong>
        <?php if ($st === 'published' && $pub): ?> — live as <a href="<?= esc($pub['published_url'], 'attr') ?>" target="_blank" rel="noopener">Course ID <?= (int) $pub['course_id'] ?></a><?php endif ?>
    </div>
    <div class="panel-body small">
    <?php if ($st === 'content_approved'): ?>
        <?php if (($g['publishing_mode'] ?? '') === 'manual'): ?>
            <p>Manual publishing mode: download the Word file and add it to the import folder yourself.</p>
        <?php elseif ($publish['readiness']): ?>
            <p><strong>Not ready to send:</strong></p><ul><?php foreach ($publish['readiness'] as $r): ?><li><?= esc($r) ?></li><?php endforeach ?></ul>
        <?php else: ?>
            <p>Approved and ready. Sending puts the Word file in the "AI generated courses" folder;
                the existing importer <?= $publish['autoPost'] ? 'posts it within about 15 minutes (it can still be held in the sheet)' : 'lists it in the sheet, where someone must tick Approve' ?>.</p>
        <?php endif ?>
        <?php if ($g['last_error']): ?><p class="text-danger"><?= esc($g['last_error']) ?></p><?php endif ?>
        <?php if ($publish['canPublish'] && ! $publish['readiness'] && ($g['publishing_mode'] ?? '') !== 'manual'): ?>
            <form method="post" action="<?= site_url($base . '/' . $id . '/send') ?>" style="display:inline"><?= csrf_field() ?>
                <button class="btn btn-primary btn-sm" onclick="return confirm('Send this course to the website?')">Send to website</button></form>
        <?php endif ?>
    <?php elseif ($st === 'uploading'): ?>
        <p>Uploading in the background. Reload in a minute.</p>
    <?php elseif ($st === 'upload_failed'): ?>
        <p class="text-danger">Upload failed — nothing was posted. <?= esc((string) ($pub['last_error'] ?? $g['last_error'])) ?></p>
        <?php if ($publish['canPublish']): ?>
            <form method="post" action="<?= site_url($base . '/' . $id . '/send') ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-warning btn-sm">Retry upload</button></form>
        <?php endif ?>
    <?php elseif (in_array($st, ['awaiting_import', 'import_problem'], true)): ?>
        <p>Uploaded as <code><?= esc((string) $pub['file_name']) ?></code> <?= $pub['uploaded_at'] ? 'at ' . esc(substr($pub['uploaded_at'], 0, 16)) . ' UTC' : '' ?>.
            Import sheet: <strong><?= esc($pub['sheet_status'] ?: 'not listed yet') ?></strong><?= $pub['sheet_notes'] ? ' — ' . esc($pub['sheet_notes']) : '' ?>
            <?= $pub['last_checked_at'] ? '<span class="text-muted">(checked ' . esc(substr($pub['last_checked_at'], 11, 5)) . ' UTC)</span>' : '' ?></p>
        <?php if ($st === 'import_problem'): ?><p class="text-danger"><?= esc((string) $pub['last_error']) ?></p><p>Fix it in the import sheet / Word file, or withdraw it.</p><?php endif ?>
    <?php endif ?>

    <?php if ($chk): ?>
        <table class="table table-condensed" style="margin:8px 0">
        <?php foreach ($chk as $c): ?>
            <tr><td><?= $c['ok'] ? '<span class="text-success">✔</span>' : (in_array($c['key'], $crit, true) ? '<span class="text-danger">✘</span>' : '<span class="text-warning">!</span>') ?></td>
                <td><?= esc($c['label']) ?></td><td><?= esc($c['detail']) ?></td></tr>
        <?php endforeach ?>
        </table>
        <p class="text-muted">Checked <?= esc(substr((string) $pub['verified_at'], 0, 16)) ?> UTC. Fees, venues and trainers are never changed by this system.</p>
    <?php endif ?>

    <?php if ($publish['canPublish']): ?>
        <?php if (in_array($st, ['awaiting_import', 'import_problem', 'published', 'publish_problem'], true)): ?>
            <form method="post" action="<?= site_url($base . '/' . $id . '/recheck') ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-default btn-sm">Check again now</button></form>
        <?php endif ?>
        <?php if ($pub && $pub['course_id'] && (int) $pub['schedule_dates'] === 0 && in_array($st, ['published', 'publish_problem'], true)): ?>
            <form method="post" action="<?= site_url($base . '/' . $id . '/dates') ?>" style="display:inline"><?= csrf_field() ?>
                <button class="btn btn-warning btn-sm" onclick="return confirm('Create dates for this course with the site\'s standard schedule rules?')">Create dates</button></form>
        <?php endif ?>
        <?php if (in_array($st, ['awaiting_import', 'import_problem', 'upload_failed'], true)): ?>
            <form method="post" action="<?= site_url($base . '/' . $id . '/withdraw') ?>" style="display:inline"><?= csrf_field() ?>
                <button class="btn btn-danger btn-sm" onclick="return confirm('Withdraw before it is posted? The uploaded Word file goes to the Drive bin.')">Withdraw</button></form>
        <?php endif ?>
    <?php endif ?>
    <?php if ($publish['canDownload']): ?>
        <a class="btn btn-link btn-sm" href="<?= site_url($base . '/' . $id . '/docx') ?>">Download Word file</a>
    <?php endif ?>

    <?php if (count($publish['pubs']) > 1): ?>
        <p class="text-muted" style="margin-top:8px">Earlier sends:
        <?php foreach (array_slice($publish['pubs'], 1) as $p): ?>#<?= (int) $p['attempt_no'] ?> <?= esc($p['state']) ?> <?= esc(substr((string) $p['created_at'], 0, 16)) ?>; <?php endforeach ?></p>
    <?php endif ?>
    </div>
</div>
