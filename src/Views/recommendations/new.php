<?php
/**
 * @var list<array> $areas @var list<int> $durations @var array $audiences @var array $industries
 * @var int $maxCount @var int $usedToday @var int $dailyLimit @var array $old @var string $base
 */
$o = static fn (string $k, $d = '') => $old[$k] ?? $d;
?>
<div class="container-fluid">
    <div class="row"><div class="col-md-8">
    <form method="post" action="<?= site_url($base . '/new') ?>" class="form-horizontal">
        <?= csrf_field() ?>
        <div class="form-group">
            <label class="col-sm-3 control-label">What to do</label>
            <div class="col-sm-9">
                <label class="radio-inline"><input type="radio" name="mode" value="manual" <?= $o('mode', 'manual') === 'manual' ? 'checked' : '' ?>> Suggest courses for my request</label>
                <label class="radio-inline"><input type="radio" name="mode" value="gap" <?= $o('mode') === 'gap' ? 'checked' : '' ?>> Find gaps in the catalogue</label>
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label" for="area_id">Training area</label>
            <div class="col-sm-9">
                <select name="area_id" id="area_id" class="form-control">
                    <option value="0">Whole catalogue (gap discovery only: least-covered areas first)</option>
                    <?php foreach ($areas as $a): ?>
                        <option value="<?= $a['area_id'] ?>" <?= (int) $o('area_id') === $a['area_id'] ? 'selected' : '' ?>><?= esc($a['area']) ?> — <?= $a['courses'] ?> courses</option>
                    <?php endforeach ?>
                </select>
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label" for="count">How many</label>
            <div class="col-sm-3"><input type="number" name="count" id="count" class="form-control" min="1" max="<?= $maxCount ?>" value="<?= (int) $o('count', 3) ?>"></div>
            <div class="col-sm-6 help-block"><?= $usedToday ?> of <?= $dailyLimit ?> used today.</div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label" for="duration">Duration</label>
            <div class="col-sm-4">
                <select name="duration" id="duration" class="form-control">
                    <option value="0">Either</option>
                    <?php foreach ($durations as $d): ?><option value="<?= $d ?>" <?= (int) $o('duration') === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach ?>
                </select>
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label" for="audience">Target audience</label>
            <div class="col-sm-9">
                <input type="text" name="audience" id="audience" class="form-control" maxlength="120" list="aud-list" value="<?= esc($o('audience'), 'attr') ?>" placeholder="Optional">
                <datalist id="aud-list"><?php foreach ($audiences as $a): ?><option value="<?= esc($a, 'attr') ?>"><?php endforeach ?></datalist>
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label" for="industry">Industry focus</label>
            <div class="col-sm-9">
                <input type="text" name="industry" id="industry" class="form-control" maxlength="120" list="ind-list" value="<?= esc($o('industry'), 'attr') ?>" placeholder="Optional">
                <datalist id="ind-list"><?php foreach ($industries as $a): ?><option value="<?= esc($a, 'attr') ?>"><?php endforeach ?></datalist>
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label" for="instructions">Additional instructions</label>
            <div class="col-sm-9">
                <textarea name="instructions" id="instructions" class="form-control" rows="3" maxlength="1000" placeholder="Optional, e.g. focus on digital tools for county governments"><?= esc($o('instructions')) ?></textarea>
                <p class="help-block">Do not include names, e-mail addresses or phone numbers — they are refused before anything is sent to the AI.</p>
            </div>
        </div>
        <div class="form-group"><div class="col-sm-offset-3 col-sm-9">
            <button class="btn btn-primary">Queue request</button>
            <span class="help-block">Only short proposals are created (no full course). Each costs a fraction of a cent and counts against the AI budget.</span>
        </div></div>
    </form>
    </div></div>
</div>
