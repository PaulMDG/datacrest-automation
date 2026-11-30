<?php
/** @var array $r @var array $names @var string $origin @var callable $can */
$labels = ['unpublish' => 'Unpublished course', 'redirect' => 'Redirect (301)', 'gone' => 'Gone (410)'];
?>
<div class="container-fluid">
    <p><a href="<?= site_url('admin/automation/seo/changes') ?>">&larr; Changes</a></p>
    <h4>Change #<?= (int) $r['id'] ?> <small><?= esc($r['level']) ?> · <?= esc($r['summary']) ?></small></h4>
    <p class="small">
        <?php if ($r['source'] === 'dup_group'): ?>From <a href="<?= site_url('admin/automation/seo/duplicates/' . (int) $r['source_id']) ?>">duplicate group #<?= (int) $r['source_id'] ?></a>,
            approved by <?= esc($names[(int) $r['approved_by']] ?? '—') ?> on <?= esc((string) $r['approved_at']) ?> UTC.<br><?php endif ?>
        Applied by <?= esc($names[(int) $r['applied_by']] ?? '') ?> on <?= esc((string) $r['applied_at']) ?> UTC.
        <?php if ($r['status'] === 'reverted'): ?><br><strong>Undone</strong> by <?= esc($names[(int) $r['reverted_by']] ?? '') ?> on <?= esc((string) $r['reverted_at']) ?> UTC<?= $r['revert_note'] ? ' · “' . esc($r['revert_note']) . '”' : '' ?>.<?php endif ?>
    </p>
    <table class="table table-condensed small">
        <thead><tr><th>Step</th><th>What</th><th>Address</th><th>Before</th><th>After</th><th>Status</th></tr></thead>
        <?php foreach ($r['versions'] as $v): $b = json_decode((string) $v['before_json'], true); $a = json_decode((string) $v['after_json'], true) ?: []; ?>
            <tr>
                <td><?= (int) $v['seq'] ?></td>
                <td><?= esc($labels[$v['action']] ?? $v['action']) ?><?= $v['target'] === 'course' ? ' #' . (int) $v['target_id'] : '' ?></td>
                <td><?php if ($v['target'] === 'redirect' || $r['status'] !== 'applied'): ?><a href="<?= esc(rtrim($origin, '/') . $v['path']) ?>" target="_blank" rel="noopener"><?= esc($v['path']) ?></a><?php else: ?><?= esc($v['path']) ?><?php endif ?></td>
                <td><?= $v['target'] === 'course' ? 'published' . (isset($b['title']) ? ' — “' . esc(mb_substr((string) $b['title'], 0, 80)) . '”' : '') : '<span class="text-muted">no rule</span>' ?></td>
                <td><?= $v['target'] === 'course' ? 'unpublished' : ((int) $a['code'] === 301 ? '301 → ' . esc((string) $a['to']) : '410 Gone') ?></td>
                <td><?= $v['status'] === 'applied' ? 'applied' : 'undone ' . esc(substr((string) $v['reverted_at'], 0, 16)) ?></td>
            </tr>
        <?php endforeach ?>
    </table>

    <?php if ($r['checks']): ?>
        <h5>Address check <small><?= esc((string) $r['checked_at']) ?> UTC</small></h5>
        <table class="table table-condensed small" style="width:auto">
            <tr><th>Address</th><th>Expected</th><th>Answer</th><th></th></tr>
            <?php foreach ($r['checks'] as $c): ?>
                <tr class="<?= $c['ok'] ? '' : 'danger' ?>"><td><?= esc($c['path']) ?></td><td><?= esc($c['expect']) ?></td><td><?= esc($c['got']) ?></td><td><?= $c['ok'] ? '✔' : '✖' ?></td></tr>
            <?php endforeach ?>
        </table>
    <?php endif ?>

    <?php if ($can('auto_seo_geo.approve')): ?>
        <div style="margin-top:10px">
            <?= form_open('admin/automation/seo/changes/' . (int) $r['id'], ['style' => 'display:inline']) ?><input type="hidden" name="do" value="check"><button class="btn btn-default btn-sm">Check the addresses now</button><?= form_close() ?>
            <?php if ($r['status'] === 'applied'): ?>
                <?= form_open('admin/automation/seo/changes/' . (int) $r['id'], ['style' => 'display:inline', 'class' => 'form-inline', 'onsubmit' => "return confirm('Undo this change? The courses are published again and the redirects removed.')"]) ?>
                    <input type="hidden" name="do" value="undo"><input name="note" class="form-control input-sm" placeholder="Reason (optional)" maxlength="500">
                    <button class="btn btn-danger btn-sm">Undo</button><?= form_close() ?>
            <?php endif ?>
        </div>
    <?php endif ?>
    <p class="small text-muted" style="margin-top:12px">Measuring the effect (search clicks 28 and 56 days later) needs Search Console access (milestone S3).</p>
</div>
