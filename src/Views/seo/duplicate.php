<?php
/** @var array $g @var array $areas @var array $names @var string $origin @var array $decisions @var array $history @var callable $can @var ?array $plan @var ?array $change @var bool $applyOn */
$st = ['open' => 'To decide', 'changed' => 'Changed since the decision: review it', 'decided' => 'Decided, waiting for approval', 'approved' => 'Approved (on the to-do list)', 'applied' => 'Applied to the website', 'gone' => 'Gone (no longer duplicated on the site)'];
?>
<div class="container-fluid">
    <p><a href="<?= site_url('admin/automation/seo/duplicates') ?>">&larr; Duplicate courses</a></p>
    <h4>Group #<?= (int) $g['id'] ?> — <?= $g['kind'] === 'slug' ? 'same address /course/' . esc($g['group_key']) : 'same meaning' ?>
        <small><?= esc($areas[(int) $g['area_id']] ?? '') ?><?= $g['max_similarity'] !== null ? ' · title similarity up to ' . number_format((float) $g['max_similarity'], 3) : '' ?></small></h4>
    <p><span class="label label-<?= ['open' => 'warning', 'changed' => 'danger', 'decided' => 'info', 'approved' => 'success', 'applied' => 'primary', 'gone' => 'default'][$g['status']] ?? 'default' ?>"><?= esc($st[$g['status']] ?? $g['status']) ?></span>
        <span class="small text-muted">first seen <?= esc(substr((string) $g['first_seen_at'], 0, 10)) ?>, last seen <?= esc(substr((string) $g['last_seen_at'], 0, 10)) ?></span></p>
    <table class="table table-condensed small">
        <thead><tr><th>Course</th><th>Title</th><th>Created</th><th>Modified</th><th class="text-right">Upcoming dates</th><th class="text-right">Applications</th><th>Opens at its address</th></tr></thead>
        <?php foreach ($g['facts'] as $c): ?>
            <tr class="<?= (int) $c['id'] === (int) ($g['decision_keep'] ?? $g['suggested_keep']) ? 'success' : '' ?>">
                <td>#<?= (int) $c['id'] ?></td>
                <td><?php if ($c['reachable']): ?><a href="<?= esc(rtrim($origin, '/') . '/course/' . $c['slug']) ?>" target="_blank" rel="noopener"><?= esc($c['title']) ?></a><?php else: ?><?= esc($c['title']) ?><?php endif ?>
                    <br><span class="text-muted">/course/<?= esc($c['slug']) ?></span></td>
                <td><?= esc((string) $c['created']) ?></td><td><?= esc((string) ($c['modified'] ?? '')) ?></td>
                <td class="text-right"><?= (int) $c['dates'] ?></td><td class="text-right"><?= (int) $c['applications'] ?></td>
                <td><?= $c['reachable'] ? 'yes' : '<span class="text-danger">no</span>' ?></td></tr>
        <?php endforeach ?>
    </table>
    <div class="alert alert-info small"><strong>Suggestion:</strong> <?= esc((string) $g['suggestion']) ?></div>

    <?php if ($g['decision']): ?>
        <div class="panel panel-default"><div class="panel-body">
            <strong>Decision:</strong> <?= esc($decisions[$g['decision']] ?? $g['decision']) ?><?= $g['decision_keep'] ? ' — keep #' . (int) $g['decision_keep'] : '' ?>
            <br><span class="small">by <?= esc($names[(int) $g['decided_by']] ?? '') ?> on <?= esc((string) $g['decided_at']) ?> UTC<?= $g['decision_note'] ? ' · “' . esc($g['decision_note']) . '”' : '' ?></span>
            <?php if ($g['approved_at']): ?><br><span class="small text-success">Approved by <?= esc($names[(int) $g['approved_by']] ?? '') ?> on <?= esc((string) $g['approved_at']) ?> UTC</span><?php endif ?>
            <?php if ($can('auto_seo_geo.approve') && in_array($g['status'], ['decided', 'approved', 'changed'], true)): ?>
                <div style="margin-top:8px">
                <?php if ($g['status'] === 'decided'): ?>
                    <?= form_open('admin/automation/seo/duplicates/' . (int) $g['id'], ['style' => 'display:inline']) ?><input type="hidden" name="do" value="approve"><button class="btn btn-success btn-sm">Approve</button><?= form_close() ?>
                <?php endif ?>
                <?= form_open('admin/automation/seo/duplicates/' . (int) $g['id'], ['style' => 'display:inline', 'class' => 'form-inline']) ?><input type="hidden" name="do" value="reject">
                    <input name="reason" class="form-control input-sm" placeholder="Reason (optional)" maxlength="500"> <button class="btn btn-default btn-sm">Send back</button><?= form_close() ?>
                </div>
            <?php endif ?>
        </div></div>
    <?php endif ?>

    <?php if ($change): ?>
        <div class="alert alert-<?= $change['status'] === 'applied' ? 'success' : 'default' ?> small">
            <?= $change['status'] === 'applied' ? 'Applied to the website' : 'Applied and later undone' ?> —
            <a href="<?= site_url('admin/automation/seo/changes/' . (int) $change['id']) ?>">change #<?= (int) $change['id'] ?></a> (<?= esc((string) $change['applied_at']) ?> UTC).
        </div>
    <?php endif ?>

    <?php if ($plan !== null && $can('auto_seo_geo.approve')): ?>
        <div class="panel panel-<?= $plan['ok'] ? 'warning' : 'default' ?>"><div class="panel-heading"><strong>Apply to the website</strong>
            <span class="small text-muted">(versioned; one click undoes it)</span></div><div class="panel-body small">
            <?php if ($plan['items']): ?>
                <ul style="padding-left:18px">
                <?php foreach ($plan['items'] as $i): ?>
                    <li><?= $i['action'] === 'keep' ? '<strong>Keep</strong>' : 'Unpublish' ?> #<?= (int) $i['course'] ?> “<?= esc($i['title']) ?>” <span class="text-muted">/course/<?= esc($i['slug']) ?></span></li>
                <?php endforeach ?>
                <?php foreach ($plan['rules'] as $r): ?>
                    <li><?= (int) $r['code'] === 301 ? 'Redirect (301)' : 'Answer “gone” (410) at' ?> /course/<?= esc($r['from']) ?><?= $r['to'] ? ' → /course/' . esc($r['to']) : '' ?></li>
                <?php endforeach ?>
                <?php if (! $plan['rules']): ?><li class="text-muted">No redirect needed: the unpublished courses' addresses stay with a published course.</li><?php endif ?>
                </ul>
            <?php endif ?>
            <?php foreach ($plan['warnings'] as $w): ?><div class="text-warning">⚠ <?= esc($w) ?></div><?php endforeach ?>
            <?php foreach ($plan['problems'] as $p): ?><div class="text-danger">✖ <?= esc($p) ?></div><?php endforeach ?>
            <?php if (! $applyOn): ?>
                <p class="text-muted" style="margin-top:8px">Applying is switched off (Settings → SEO → “Allow approvers to apply…”).</p>
            <?php elseif ($plan['ok']): ?>
                <?= form_open('admin/automation/seo/duplicates/' . (int) $g['id'], ['style' => 'margin-top:8px', 'onsubmit' => "return confirm('Apply this change to the live website? It can be undone from SEO → Changes.')"]) ?>
                    <input type="hidden" name="do" value="apply"><button class="btn btn-warning btn-sm">Apply to the website</button><?= form_close() ?>
            <?php endif ?>
        </div></div>
    <?php endif ?>

    <?php if ($can('auto_seo_geo.decide') && ! in_array($g['status'], ['gone', 'applied'], true)): ?>
        <div class="panel panel-default"><div class="panel-heading"><strong><?= $g['decision'] ? 'Change the decision' : 'Record a decision' ?></strong>
            <span class="small text-muted">(an approver confirms it; nothing changes on the website)</span></div><div class="panel-body">
            <?= form_open('admin/automation/seo/duplicates/' . (int) $g['id']) ?><input type="hidden" name="do" value="decide">
                <?php foreach ($decisions as $k => $l): ?>
                    <div class="radio"><label><input type="radio" name="decision" value="<?= $k ?>" <?= $g['decision'] === $k ? 'checked' : '' ?>> <?= esc($l) ?></label></div>
                <?php endforeach ?>
                <div class="form-group"><label class="small">Course to keep (for merge / unpublish)</label>
                    <select name="keep" class="form-control input-sm" style="max-width:520px"><?php foreach ($g['facts'] as $c): ?>
                        <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === (int) ($g['decision_keep'] ?? $g['suggested_keep']) ? 'selected' : '' ?>>#<?= (int) $c['id'] ?> — <?= esc(mb_substr($c['title'], 0, 90)) ?></option>
                    <?php endforeach ?></select></div>
                <div class="form-group"><textarea name="note" class="form-control input-sm" rows="2" maxlength="1000" placeholder="Note (optional)"><?= esc((string) $g['decision_note']) ?></textarea></div>
                <button class="btn btn-primary btn-sm">Save decision</button>
            <?= form_close() ?>
        </div></div>
    <?php endif ?>

    <?php if ($history): ?>
        <h5>History</h5>
        <table class="table table-condensed small"><?php foreach ($history as $h): ?>
            <tr><td><?= esc((string) $h['created_at']) ?> UTC</td><td><?= esc(str_replace('seo.duplicate_', '', (string) $h['action'])) ?></td><td>user #<?= (int) $h['user_id'] ?></td>
                <td class="text-muted"><?= esc(mb_substr((string) $h['after_json'], 0, 200)) ?></td></tr>
        <?php endforeach ?></table>
    <?php endif ?>
</div>
