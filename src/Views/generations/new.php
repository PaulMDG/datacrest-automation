<?php /** @var list<array> $areas @var list<int> $durations @var ?array $check @var array $old @var string $base */
$o = static fn ($k, $d = '') => $old[$k] ?? $d; ?>
<div class="container-fluid"><div class="row"><div class="col-md-8">
    <p class="text-muted">Write one specific course from a title you choose. It goes through the same checks and approval as recommended courses.</p>
    <?php if ($check): ?>
        <?php if (! empty($check['error'])): ?><div class="alert alert-danger"><?= esc($check['error']) ?></div><?php endif ?>
        <div class="alert alert-<?= $check['ok'] ? 'success' : 'danger' ?>">
            <?= $check['ok'] ? '<strong>Checks passed.</strong> Confirm below to queue it.' : '<strong>Cannot be queued:</strong> ' . esc(implode('; ', $check['problems'])) . '.' ?>
            <?php foreach ($check['warnings'] as $w): ?><br><?= esc($w) ?><?php endforeach ?>
            <br>Estimated AI cost: <?= $check['estimate_usd'] === null ? 'unknown (set model prices first)' : '$' . number_format($check['estimate_usd'], 4) ?>.
        </div>
        <?php if ($check['duplicate']['matches']): ?>
            <table class="table table-condensed small"><thead><tr><th>Similar</th><th>Title</th><th>Similarity</th><th>Why</th></tr></thead><tbody>
            <?php foreach (array_slice($check['duplicate']['matches'], 0, 8) as $m): ?>
                <tr class="<?= $m['other_brand'] ? 'text-muted' : '' ?>"><td><?= esc(str_replace('_', ' ', $m['source'])) ?></td><td><?= esc($m['title']) ?></td><td><?= number_format((float) $m['score'], 0) ?>%</td><td><?= esc($m['reason']) ?></td></tr>
            <?php endforeach ?></tbody></table>
        <?php endif ?>
    <?php endif ?>
    <form method="post" action="<?= site_url($base . '/new') ?>" class="form-horizontal">
        <?= csrf_field() ?>
        <div class="form-group"><label class="col-sm-3 control-label">Course title</label><div class="col-sm-9"><input name="title" class="form-control" maxlength="150" required value="<?= esc($o('title'), 'attr') ?>" placeholder="e.g. Outcome Harvesting for NGO Programmes Training Course"></div></div>
        <div class="form-group"><label class="col-sm-3 control-label">Training area</label><div class="col-sm-9"><select name="area_id" class="form-control">
            <?php foreach ($areas as $a): ?><option value="<?= $a['area_id'] ?>" <?= (int) $o('area_id') === $a['area_id'] ? 'selected' : '' ?>><?= esc($a['area']) ?></option><?php endforeach ?>
        </select></div></div>
        <div class="form-group"><label class="col-sm-3 control-label">Duration</label><div class="col-sm-3"><select name="duration" class="form-control">
            <?php foreach ($durations as $d): ?><option value="<?= $d ?>" <?= (int) $o('duration', 5) === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach ?>
        </select></div></div>
        <div class="form-group"><label class="col-sm-3 control-label">Target audience</label><div class="col-sm-9"><input name="audience" class="form-control" maxlength="500" value="<?= esc($o('audience'), 'attr') ?>" placeholder="Optional"></div></div>
        <div class="form-group"><label class="col-sm-3 control-label">Instructions</label><div class="col-sm-9"><textarea name="instructions" class="form-control" rows="3" maxlength="2000" placeholder="Optional: focus, examples to use, topics to include"><?= esc($o('instructions')) ?></textarea></div></div>
        <div class="form-group"><div class="col-sm-offset-3 col-sm-9">
            <button class="btn btn-default" name="confirm" value="0">Check</button>
            <?php if ($check && $check['ok']): ?><button class="btn btn-success" name="confirm" value="1">Confirm and generate</button><?php endif ?>
        </div></div>
    </form>
</div></div></div>
