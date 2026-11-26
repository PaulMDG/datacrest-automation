<?php
/**
 * @var array $r @var list<array> $history @var array $areas @var list<int> $durations @var list<string> $actions
 * @var bool $canDecide @var bool $canRegenerate @var bool $editable @var array $labels @var string $base
 */
$similar   = json_decode($r['similar'], true) ?: [];
$outcomes  = json_decode($r['outcomes'], true) ?: [];
$breakdown = json_decode((string) $r['score_breakdown'], true) ?: [];
$crit      = ['catalogue_gap' => 'Catalogue gap', 'industry_relevance' => 'Target industry relevance', 'professional_relevance' => 'Professional relevance', 'originality' => 'Originality', 'feasibility' => 'Delivery feasibility'];
$btn       = ['approve' => 'success', 'reject' => 'danger', 'defer' => 'default', 'reconsider' => 'warning', 'reopen' => 'default'];
?>
<div class="container-fluid">
    <p><a href="<?= site_url($base) ?>">&larr; All recommendations</a></p>
    <h4><?= esc($r['title']) ?> <span class="label label-info"><?= esc($labels[$r['status']] ?? $r['status']) ?></span></h4>
    <p class="text-muted small">#<?= (int) $r['id'] ?> · ID <?= esc($r['rec_uid']) ?> · <?= esc($r['source']) ?> · recommended <?= esc($r['created_at']) ?> UTC
        <?= $r['decided_at'] ? ' · decision: ' . esc($r['decision']) . ' ' . esc($r['decided_at']) . ' UTC by user #' . (int) $r['decided_by'] : '' ?></p>

    <div class="row">
        <div class="col-md-7">
            <table class="table table-condensed">
                <tr><th style="width:190px">Area</th><td><?= esc($areas[$r['area_id']] ?? '#' . $r['area_id']) ?></td></tr>
                <tr><th>Duration</th><td><?= (int) $r['duration'] ?> days · level: <?= esc($r['level']) ?></td></tr>
                <tr><th>Target audience</th><td><?= esc($r['target_audience']) ?></td></tr>
                <tr><th>Industry</th><td><?= esc($r['industry']) ?></td></tr>
                <tr><th>Concept</th><td><?= esc($r['concept']) ?></td></tr>
                <tr><th>Learning outcomes</th><td><ul style="padding-left:18px;margin:0"><?php foreach ($outcomes as $x): ?><li><?= esc($x) ?></li><?php endforeach ?></ul></td></tr>
                <tr><th>Why recommended</th><td><?= esc($r['reason']) ?></td></tr>
                <tr><th>Catalogue gap</th><td><?= esc($r['gap']) ?></td></tr>
                <tr><th>Evidence</th><td><?= esc($r['evidence_type']) ?> <span class="text-muted">(not market-demand data)</span></td></tr>
                <tr><th>Est. generation cost</th><td><?= $r['est_generation_usd'] === null ? '<span class="text-muted">set model prices to see this</span>' : '$' . number_format((float) $r['est_generation_usd'], 4) ?></td></tr>
                <?php if ($r['generation_instructions']): ?><tr><th>Generation instructions</th><td><?= nl2br(esc($r['generation_instructions'])) ?></td></tr><?php endif ?>
                <?php if ($r['admin_notes']): ?><tr><th>Admin notes</th><td><?= nl2br(esc($r['admin_notes'])) ?></td></tr><?php endif ?>
            </table>
        </div>
        <div class="col-md-5">
            <div class="panel panel-default">
                <div class="panel-heading">Opportunity score: <strong><?= $r['score_total'] === null ? 'unknown' : number_format((float) $r['score_total'], 0) . ' / 100' ?></strong>
                    · confidence <strong><?= $r['confidence'] === null ? '—' : number_format((float) $r['confidence'], 0) . '%' ?></strong></div>
                <table class="table table-condensed small">
                    <?php foreach ($crit as $k => $label): $b = $breakdown[$k] ?? null; ?>
                        <tr><td><?= $label ?> <span class="text-muted">(<?= (int) ($b['weight'] ?? 0) ?>%)</span></td>
                            <td><?= $b && $b['score'] !== null ? number_format((float) $b['score'], 0) : '<em>unknown</em>' ?></td>
                            <td><?= esc($b['reason'] ?? '') ?> <span class="text-muted">[<?= ($b['source'] ?? '') === 'catalogue' ? 'measured from catalogue' : 'AI judgement' ?>]</span></td></tr>
                    <?php endforeach ?>
                </table>
            </div>
        </div>
    </div>

    <h4>Similar existing courses and recommendations</h4>
    <table class="table table-condensed table-bordered small">
        <thead><tr><th>Match</th><th>Title</th><th>Where</th><th>Similarity</th><th>Why</th></tr></thead>
        <tbody>
        <?php if (! $similar): ?><tr><td colspan="5"><em>Nothing similar found.</em></td></tr><?php endif ?>
        <?php foreach ($similar as $m): ?>
            <tr class="<?= $m['other_brand'] ? 'text-muted' : ($m['score'] >= 85 ? 'danger' : ($m['score'] >= 65 ? 'warning' : '')) ?>">
                <td><?= esc(['course' => 'Course', 'other_brand_course' => 'Other brand', 'recommendation' => 'Recommendation', 'batch' => 'Same batch'][$m['source']] ?? $m['source']) ?></td>
                <td><?php if ($m['source'] === 'course'): ?><a href="<?= site_url('course/' . (int) $m['id']) ?>" target="_blank" rel="noopener"><?= esc($m['title']) ?></a>
                    <?php elseif ($m['source'] === 'recommendation'): ?><a href="<?= site_url($base . '/' . (int) $m['id']) ?>"><?= esc($m['title']) ?></a> (<?= esc($labels[$m['status']] ?? $m['status']) ?>)
                    <?php else: ?><?= esc($m['title']) ?><?php endif ?></td>
                <td><?= esc(($m['brand'] ?? '') . ' ' . ($m['area'] ?? ($areas[$m['area_id']] ?? ''))) ?><?= ! empty($m['same_area']) ? ' <span class="label label-default">same area</span>' : '' ?></td>
                <td><?= number_format((float) $m['score'], 0) ?>%</td>
                <td><?= esc($m['reason']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>

    <?php if ($canDecide && $actions): ?>
        <form method="post" action="<?= site_url($base . '/' . $r['id'] . '/decide') ?>" class="well well-sm form-inline">
            <?= csrf_field() ?>
            <input type="text" name="note" class="form-control input-sm" style="width:340px" maxlength="1000" placeholder="Note / reason (optional)">
            <?php foreach ($actions as $a): if (! isset($btn[$a])) { continue; } ?>
                <button name="action" value="<?= $a ?>" class="btn btn-<?= $btn[$a] ?> btn-sm"><?= ucfirst($a) ?></button>
            <?php endforeach ?>
            <?php if ($canRegenerate && $editable): ?><button name="action" value="regenerate" class="btn btn-default btn-sm" onclick="return confirm('Replace this with a fresh AI suggestion? This one will be rejected when the new one arrives.')">Regenerate</button><?php endif ?>
        </form>
    <?php endif ?>

    <?php if ($canDecide && $editable): ?>
        <h4>Edit before approval</h4>
        <form method="post" action="<?= site_url($base . '/' . $r['id'] . '/edit') ?>" class="form-horizontal">
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= (int) $r['version'] ?>">
            <div class="form-group"><label class="col-sm-2 control-label">Title</label><div class="col-sm-8"><input name="title" class="form-control" maxlength="150" value="<?= esc($r['title'], 'attr') ?>"></div></div>
            <div class="form-group"><label class="col-sm-2 control-label">Area</label><div class="col-sm-5"><select name="area_id" class="form-control">
                <?php foreach ($areas as $id => $name): ?><option value="<?= $id ?>" <?= (int) $r['area_id'] === $id ? 'selected' : '' ?>><?= esc($name) ?></option><?php endforeach ?>
            </select></div>
                <label class="col-sm-1 control-label">Days</label><div class="col-sm-2"><select name="duration" class="form-control">
                <?php foreach ($durations as $d): ?><option value="<?= $d ?>" <?= (int) $r['duration'] === $d ? 'selected' : '' ?>><?= $d ?></option><?php endforeach ?>
            </select></div></div>
            <div class="form-group"><label class="col-sm-2 control-label">Audience</label><div class="col-sm-8"><textarea name="target_audience" class="form-control" rows="2" maxlength="1000"><?= esc($r['target_audience']) ?></textarea></div></div>
            <div class="form-group"><label class="col-sm-2 control-label">Industry</label><div class="col-sm-8"><input name="industry" class="form-control" maxlength="190" value="<?= esc($r['industry'], 'attr') ?>"></div></div>
            <div class="form-group"><label class="col-sm-2 control-label">Generation instructions</label><div class="col-sm-8"><textarea name="generation_instructions" class="form-control" rows="3" maxlength="2000" placeholder="Used later when the full course is written"><?= esc((string) $r['generation_instructions']) ?></textarea></div></div>
            <div class="form-group"><div class="col-sm-offset-2 col-sm-8"><button class="btn btn-primary btn-sm">Save and re-check</button>
                <span class="help-block">Saving re-runs the duplicate check and recalculates the score.</span></div></div>
        </form>
    <?php endif ?>

    <h4>History</h4>
    <table class="table table-condensed small">
        <thead><tr><th>When (UTC)</th><th>Action</th><th>Status</th><th>Who</th><th>Note / changes</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): $ch = json_decode((string) $h['changes'], true) ?: []; ?>
            <tr><td><?= esc($h['created_at']) ?></td><td><?= esc($h['action']) ?></td>
                <td><?= esc(($h['from_status'] ? ($labels[$h['from_status']] ?? $h['from_status']) . ' → ' : '') . ($labels[$h['to_status']] ?? $h['to_status'])) ?></td>
                <td><?= esc($h['actor_type'] . ($h['user_id'] ? ' #' . $h['user_id'] : '')) ?></td>
                <td><?= esc((string) $h['note']) ?><?php foreach ($ch as $field => $d): ?><div><?= esc($field) ?>: <?= esc(mb_substr((string) $d['from'], 0, 80)) ?> → <?= esc(mb_substr((string) $d['to'], 0, 80)) ?></div><?php endforeach ?></td></tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
