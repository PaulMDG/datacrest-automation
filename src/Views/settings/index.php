<?php
/**
 * @var array $all @var array $groups @var array $fields @var array $areas @var array $health @var string $overall
 * @var array $trusted @var bool $emergency @var bool $modPaused @var array $holders @var array $perms @var array $staff
 */
$lbl = ['ok' => 'success', 'warn' => 'warning', 'fail' => 'danger'];
$val = static fn (string $k) => $all[$k]['value'] ?? null;
$f   = static fn (string $k): string => str_replace('.', '__', $k);
$areaNames = $areas; // facultyID => name
?>
<div class="container-fluid">
    <div class="row">
        <div class="col-md-6">
            <div class="panel panel-<?= $emergency || $modPaused || ! empty($seoPaused) ? 'warning' : 'default' ?>">
                <div class="panel-heading"><strong>Pause controls</strong></div>
                <div class="panel-body">
                    <p class="small">A pause stops new work at once: workers take no new jobs, no AI calls are made, nothing is uploaded. Pages stay readable. Every switch is recorded in the audit log.</p>
                    <?php foreach ([['auto_course.paused', 'AUTO_COURSE', $modPaused], ['auto_seo_geo.paused', 'SEO (AUTO_SEO_GEO)', $seoPaused ?? false], ['automation.paused', 'Emergency stop (all automation)', $emergency]] as [$k, $l, $on]): ?>
                        <form method="post" action="<?= site_url('admin/automation/settings/pause') ?>" style="display:inline-block;margin-right:8px"><?= csrf_field() ?>
                            <input type="hidden" name="switch" value="<?= $k ?>"><input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>">
                            <button class="btn btn-sm btn-<?= $on ? 'success' : ($k === 'automation.paused' ? 'danger' : 'warning') ?>"
                                onclick="return confirm('<?= $on ? 'Resume' : 'Pause' ?> <?= esc($l, 'js') ?>?')"><?= $on ? 'Resume ' : 'Pause ' ?><?= esc($l) ?></button>
                        </form>
                    <?php endforeach ?>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Fixed configuration</strong> <span class="small text-muted">(in the site's .env / import config — changed only at deployment)</span></div>
                <table class="table table-condensed small">
                    <?php foreach ($trusted as $k => $v): ?><tr><td><?= esc($k) ?></td><td><?= esc($v) ?></td></tr><?php endforeach ?>
                </table>
            </div>
        </div>
        <div class="col-md-6">
            <div class="panel panel-<?= $lbl[$overall] ?>">
                <div class="panel-heading"><strong>Health</strong> <span class="small">(no outside calls from this page; use <code>automation:health --live</code> and <code>automation:publish --check</code>)</span></div>
                <table class="table table-condensed small">
                    <?php foreach ($health as $h): ?><tr><td><span class="label label-<?= $lbl[$h['status']] ?>"><?= esc(strtoupper($h['status'])) ?></span></td><td><?= esc($h['check']) ?></td><td><?= esc($h['detail']) ?></td></tr><?php endforeach ?>
                </table>
            </div>
        </div>
    </div>

    <form method="post" action="<?= site_url('admin/automation/settings') ?>">
        <?= csrf_field() ?>
        <?php foreach ($groups as $group => $keys): ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong><?= esc($group) ?></strong></div>
            <div class="panel-body">
            <?php foreach ($keys as $key): [, $label, $type, $o] = $fields[$key]; $v = $val($key); $n = $f($key); $saved = ($all[$key]['source'] ?? '') === 'saved'; ?>
                <div class="form-group">
                    <input type="hidden" name="present__<?= $n ?>" value="1">
                    <label><?= esc($label) ?></label>
                    <?php if ($saved): ?><button class="btn btn-link btn-xs" name="key" value="<?= esc($key, 'attr') ?>" formaction="<?= site_url('admin/automation/settings/reset') ?>" onclick="return confirm('Reset to the default?')">reset to default</button><?php endif ?>
                    <?php if ($type === 'bool'): ?>
                        <input type="checkbox" name="<?= $n ?>" value="1"<?= $v ? ' checked' : '' ?>>
                    <?php elseif (in_array($type, ['int', 'float'], true)): ?>
                        <input type="number" step="<?= $type === 'int' ? '1' : '0.01' ?>" min="<?= $o['min'] ?>" max="<?= $o['max'] ?>" name="<?= $n ?>" value="<?= esc((string) $v, 'attr') ?>" class="form-control input-sm" style="max-width:160px">
                    <?php elseif ($type === 'enum'): ?>
                        <select name="<?= $n ?>" class="form-control input-sm" style="max-width:480px"><?php foreach ($o['values'] as $ov => $ol): ?><option value="<?= esc($ov, 'attr') ?>"<?= $v === $ov ? ' selected' : '' ?>><?= esc($ol) ?></option><?php endforeach ?></select>
                    <?php elseif ($type === 'text'): ?>
                        <textarea name="<?= $n ?>" rows="4" maxlength="<?= $o['max_len'] ?>" class="form-control input-sm"><?= esc((string) $v) ?></textarea>
                    <?php elseif (in_array($type, ['lines', 'emails'], true)): ?>
                        <textarea name="<?= $n ?>" rows="<?= $type === 'emails' ? 3 : 5 ?>" class="form-control input-sm"><?= esc(implode("\n", (array) $v)) ?></textarea>
                    <?php elseif ($type === 'ids'): ?>
                        <?php foreach ($o['allowed'] as $id): ?><label class="checkbox-inline"><input type="checkbox" name="<?= $n ?>[]" value="<?= $id ?>"<?= in_array($id, array_map('intval', (array) $v), true) ? ' checked' : '' ?>> <?= $id ?> days</label><?php endforeach ?>
                    <?php elseif ($type === 'areas'): ?>
                        <select name="<?= $n ?>[]" multiple size="6" class="form-control input-sm"><?php foreach ($areaNames as $id => $an): ?><option value="<?= $id ?>"<?= in_array($id, array_map('intval', (array) $v), true) ? ' selected' : '' ?>><?= esc($an) ?></option><?php endforeach ?></select>
                        <span class="help-block small">Ctrl/Cmd-click to choose several; none = all areas treated the same.</span>
                    <?php elseif ($type === 'weights'): ?>
                        <div class="form-inline"><?php foreach ($o['keys'] as $wk): ?><label class="small" style="margin-right:10px"><?= esc(str_replace('_', ' ', $wk)) ?>
                            <input type="number" min="0" max="100" name="<?= $n ?>[<?= $wk ?>]" value="<?= (int) (((array) $v)[$wk] ?? 0) ?>" class="form-control input-sm" style="width:70px"></label><?php endforeach ?></div>
                        <span class="help-block small">Must add up to 100.</span>
                    <?php elseif ($type === 'models'): ?>
                        <div class="form-inline"><?php foreach (\Datacrest\Automation\Foundation\Settings\SettingsSchema::AI_TASKS as $task): ?><label class="small" style="margin-right:10px"><?= esc(str_replace('auto_course.', '', $task)) ?>
                            <input name="<?= $n ?>[<?= esc($task, 'attr') ?>]" value="<?= esc((string) (((array) $v)[$task] ?? ''), 'attr') ?>" class="form-control input-sm" style="width:150px"></label><?php endforeach ?></div>
                        <span class="help-block small">Empty = use the default model. Every model used needs a price below.</span>
                    <?php elseif ($type === 'prices'): $rows = []; foreach ((array) $v as $m => $p) { $rows[] = ['model' => $m] + (array) $p; } $rows[] = ['model' => '', 'input_per_1m' => '', 'output_per_1m' => '']; ?>
                        <?php foreach ($rows as $i => $p): ?><div class="form-inline" style="margin-bottom:4px">
                            <input name="<?= $n ?>[<?= $i ?>][model]" value="<?= esc((string) $p['model'], 'attr') ?>" placeholder="model" class="form-control input-sm" style="width:160px">
                            in <input name="<?= $n ?>[<?= $i ?>][input_per_1m]" value="<?= esc((string) $p['input_per_1m'], 'attr') ?>" class="form-control input-sm" style="width:90px">
                            out <input name="<?= $n ?>[<?= $i ?>][output_per_1m]" value="<?= esc((string) $p['output_per_1m'], 'attr') ?>" class="form-control input-sm" style="width:90px"></div><?php endforeach ?>
                        <span class="help-block small">Clear a model name to remove it. Without a price for a model, calls to it are refused.</span>
                    <?php elseif ($type === 'style'): $st = array_replace(\Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle::DEFAULT, (array) $v); ?>
                        <div class="form-inline small">
                            Objectives heading <select name="<?= $n ?>[objectives_label]" class="form-control input-sm"><?php foreach (['Objectives', 'Course Objectives', 'Learning Outcomes'] as $o2): ?><option<?= $st['objectives_label'] === $o2 ? ' selected' : '' ?>><?= $o2 ?></option><?php endforeach ?></select>
                            · modules 5 days <input type="number" name="<?= $n ?>[modules_5]" value="<?= (int) $st['modules']['5'][0] ?>" class="form-control input-sm" style="width:65px">
                            · 10 days <input type="number" name="<?= $n ?>[modules_10]" value="<?= (int) $st['modules']['10'][0] ?>" class="form-control input-sm" style="width:65px"><br>
                            <label class="checkbox-inline"><input type="checkbox" name="<?= $n ?>[intro_heading]" value="1"<?= $st['intro_heading'] ? ' checked' : '' ?>> "Introduction" heading</label>
                            <label class="checkbox-inline"><input type="checkbox" name="<?= $n ?>[include_outcomes]" value="1"<?= $st['include_outcomes'] ? ' checked' : '' ?>> Learning Outcomes section</label>
                            <label class="checkbox-inline"><input type="checkbox" name="<?= $n ?>[include_methodology]" value="1"<?= $st['include_methodology'] ? ' checked' : '' ?>> Training Methodology section</label>
                        </div>
                        <div class="form-inline small" style="margin-top:4px">
                            <?php foreach (\Datacrest\Automation\Foundation\Settings\SettingsSchema::STYLE_RANGES as $rk => [$rlo, $rhi, $rlabel]): $rv = (array) $st[$rk]; ?>
                                <span style="white-space:nowrap;margin-right:10px"><?= esc($rlabel) ?>
                                    <input type="number" min="<?= $rlo ?>" max="<?= $rhi ?>" name="<?= $n ?>[<?= $rk ?>_min]" value="<?= (int) $rv[0] ?>" class="form-control input-sm" style="width:65px">–<input type="number" min="<?= $rlo ?>" max="<?= $rhi ?>" name="<?= $n ?>[<?= $rk ?>_max]" value="<?= (int) $rv[1] ?>" class="form-control input-sm" style="width:65px"></span>
                            <?php endforeach ?>
                            <span class="help-block">Same number twice = exactly that many (e.g. 5–5 topics, 11–11 audience items).</span>
                        </div>
                        <input name="<?= $n ?>[objectives_lead]" value="<?= esc((string) $st['objectives_lead'], 'attr') ?>" class="form-control input-sm" style="margin-top:4px" placeholder="Lead line above the objectives">
                    <?php endif ?>
                </div>
            <?php endforeach ?>
            </div>
        </div>
        <?php endforeach ?>
        <p><button class="btn btn-primary">Save settings</button> <span class="small text-muted">Only changed values are saved; each change is recorded in the audit log. If any value is invalid, nothing is saved.</span></p>
    </form>

    <div class="panel panel-default" id="permissions">
        <div class="panel-heading"><strong>Who may do what</strong> <span class="small text-muted">(staff accounts only)</span></div>
        <div class="panel-body">
            <table class="table table-condensed small">
                <thead><tr><th>User</th><th>Permission</th><th>Since</th><th></th></tr></thead>
                <?php foreach ($holders as $h): ?>
                    <tr><td>#<?= (int) $h['user_id'] ?> <?= esc($staff[(int) $h['user_id']] ?? '') ?></td><td><?= esc($h['permission']) ?> <span class="text-muted"><?= esc($perms[$h['permission']] ?? 'everything in AUTO_COURSE') ?></span></td>
                        <td><?= esc(substr((string) $h['created_at'], 0, 10)) ?></td>
                        <td><form method="post" action="<?= site_url('admin/automation/settings/permissions') ?>"><?= csrf_field() ?>
                            <input type="hidden" name="user_id" value="<?= (int) $h['user_id'] ?>"><input type="hidden" name="permission" value="<?= esc($h['permission'], 'attr') ?>">
                            <button class="btn btn-link btn-xs" name="do" value="revoke" onclick="return confirm('Remove this permission?')">remove</button></form></td></tr>
                <?php endforeach ?>
            </table>
            <form method="post" action="<?= site_url('admin/automation/settings/permissions') ?>" class="form-inline"><?= csrf_field() ?>
                <select name="user_id" class="form-control input-sm"><?php foreach ($staff as $id => $name): ?><option value="<?= (int) $id ?>">#<?= (int) $id ?> <?= esc($name) ?></option><?php endforeach ?></select>
                <select name="permission" class="form-control input-sm"><?php foreach ($perms as $p => $d): ?><option value="<?= esc($p, 'attr') ?>"><?= esc($p) ?> — <?= esc($d) ?></option><?php endforeach ?>
                    <option value="auto_course.*">auto_course.* — everything</option></select>
                <button class="btn btn-default btn-sm" name="do" value="grant">Grant</button>
            </form>
        </div>
    </div>
</div>
