<?php
/** "Edit with AI" for a course already on the website. @var array $g @var string $base @var list<array> $edits @var array $presets @var array $editLabels @var bool $live
 *  @var bool $canGenerate @var bool $canPublish */
$cls = ['queued' => 'default', 'editing' => 'primary', 'ready' => 'info', 'held' => 'warning', 'applied' => 'success', 'undone' => 'default', 'discarded' => 'default', 'failed' => 'danger'];
$presetNames = ['house_style' => 'Bring it to the house style', 'intro' => 'Fix the introduction only', 'seo' => 'More search-friendly', 'practical' => 'More practical topics'];
$open = array_filter($edits, static fn ($e) => in_array($e['status'], ['queued', 'editing'], true));
?>
<?php if ($live || $edits): ?>
<div class="panel panel-default">
    <div class="panel-heading"><strong>Edit with AI</strong> <span class="text-muted small">— for a course already on the website (course ID <?= (int) $g['course_id'] ?>)</span></div>
    <div class="panel-body">
        <?php if ($live && $canGenerate && ! $open): ?>
        <form method="post" action="<?= site_url($base . '/' . $g['id'] . '/ai-edit') ?>" class="form-inline" style="margin-bottom:8px">
            <?= csrf_field() ?>
            <select name="preset" class="form-control input-sm no-select2">
                <option value="">Only my instruction</option>
                <?php foreach ($presets as $k => $text): ?><option value="<?= esc($k, 'attr') ?>" title="<?= esc($text, 'attr') ?>" <?= $k === 'house_style' ? 'selected' : '' ?>><?= esc($presetNames[$k] ?? $k) ?></option><?php endforeach ?>
            </select>
            <input name="instruction" class="form-control input-sm" style="width:45%;min-width:240px" maxlength="1000" placeholder="Extra instruction (optional), e.g. shorten the introduction; add a module on customs data">
            <button class="btn btn-primary btn-sm">Edit with AI</button>
        </form>
        <p class="small text-muted" style="margin:0">The AI rewrites the version on the website; the result is checked like a new course. Only the course text changes (never the title, address,
            area, duration, fee, dates or meta text), and an applied edit can be undone. About $0.01–0.02 per edit.</p>
        <?php elseif ($open): ?><p class="small">An AI edit is in progress; reload in a minute.</p><?php endif ?>
        <?php if ($edits): ?>
        <table class="table table-condensed small" style="margin:8px 0 0">
            <thead><tr><th>#</th><th>Asked (UTC)</th><th>Instruction</th><th>Versions</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($edits as $e): ?>
                <tr>
                    <td><?= (int) $e['id'] ?></td>
                    <td><?= esc(substr($e['created_at'], 0, 16)) ?></td>
                    <td><?= esc(mb_substr($e['instruction'], 0, 160)) ?></td>
                    <td>v<?= (int) $e['base_version'] ?> → <?= $e['new_version'] ? '<a href="' . site_url($base . '/' . $g['id']) . '?v=' . (int) $e['new_version'] . '">v' . (int) $e['new_version'] . '</a>' : '…' ?></td>
                    <td><span class="label label-<?= $cls[$e['status']] ?? 'default' ?>"><?= esc($editLabels[$e['status']] ?? $e['status']) ?></span>
                        <?= $e['applied_at'] ? '<br><span class="text-muted">' . esc(substr($e['applied_at'], 0, 16)) . ($e['applied_by'] ? ' by #' . (int) $e['applied_by'] : ' automatically') . '</span>' : '' ?>
                        <?= $e['reason'] ? '<br><span class="text-muted">' . esc(mb_substr($e['reason'], 0, 300)) . '</span>' : '' ?></td>
                    <td style="white-space:nowrap">
                        <?php if ($e['status'] === 'ready' && $canPublish): ?>
                            <form method="post" action="<?= site_url($base . '/edits/' . $e['id'] . '/apply') ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-success btn-xs">Apply to website</button></form>
                        <?php endif ?>
                        <?php if ($e['status'] === 'applied' && $canPublish): ?>
                            <form method="post" action="<?= site_url($base . '/edits/' . $e['id'] . '/undo') ?>" style="display:inline" onsubmit="return confirm('Put the previous course text back on the website?')"><?= csrf_field() ?><button class="btn btn-default btn-xs">Undo</button></form>
                        <?php endif ?>
                        <?php if (in_array($e['status'], ['ready', 'held', 'failed'], true) && $canGenerate): ?>
                            <form method="post" action="<?= site_url($base . '/edits/' . $e['id'] . '/discard') ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-default btn-xs">Discard</button></form>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <?php endif ?>
    </div>
</div>
<?php endif ?>
