<?php
/** @var list<array> $rows @var array $counts @var string $status @var list<array> $areas @var array $areaNames @var list<int> $durations
 *  @var array $sources @var array $genLabels @var int $room @var int $perDay @var bool $enabled @var bool $asIs @var array $old
 *  @var string $sort @var string $q @var array $sorts @var int $pageNo @var array $skipped @var string $base @var callable $can */
$o   = static fn ($k, $d = '') => $old[$k] ?? $d;
$lbl = ['waiting' => ['Waiting', 'default'], 'starting' => ['Starting', 'primary'], 'queued' => ['Started', 'info'], 'skipped' => ['Not added', 'warning'], 'duplicate' => ['Already in the list', 'default'], 'removed' => ['Removed', 'default']];
?>
<div class="container-fluid"><div class="row">
<div class="col-md-5">
    <p class="text-muted">Paste course titles you want written: client requests, or courses you know the industry needs. One title per line.
        Each title gets the same checks as “Write a specific course” (existing courses, rejected titles, titles being written).
        Titles that pass wait here and are started automatically, oldest first, while today’s limit has room
        (<?= number_format($perDay) ?> a day; <strong><?= number_format($room) ?></strong> left today). Written courses appear under
        “Generated courses”<?= $asIs ? ' and are published as written (Settings → Publishing), except those held for a person' : ' for review and approval as usual: nothing is published without approval' ?>.
        A title already on the list is not added again; it is shown under “Already in the list” with where the original is.</p>
    <p class="text-muted small">The wording of each title is kept; “Training Course” is added at the end (a trailing “Course” or “Training” is replaced).
        List numbers and bullets are dropped. To give one title another duration, end its line with <code>| 10</code> or <code>| 5</code>.</p>
    <?php if (! $enabled): ?><div class="alert alert-warning">Starting titles from this list is switched off (setting auto_course.title_list.enabled). Titles can be added and wait.</div><?php endif ?>
    <form method="post" action="<?= site_url($base) ?>" onsubmit="var b=this.querySelector('button[type=submit]');if(b.disabled){return false}b.disabled=true;b.textContent='Adding… (a long list takes up to a minute)';return true">
        <?= csrf_field() ?>
        <div class="form-group"><label>Course titles (one per line, up to 1,000)</label>
            <textarea name="titles" class="form-control" rows="10" required placeholder="Outcome Harvesting for NGO Programmes&#10;Climate Finance Proposal Writing | 10&#10;Data Analysis with Power BI Training Course"><?= esc($o('titles')) ?></textarea></div>
        <div class="form-group"><label>Training area (for all titles in this list)</label><select name="area_id" class="form-control" required>
            <option value="">Choose…</option>
            <?php foreach ($areas as $a): ?><option value="<?= $a['area_id'] ?>" <?= (int) $o('area_id') === $a['area_id'] ? 'selected' : '' ?>><?= esc($a['area']) ?></option><?php endforeach ?>
        </select></div>
        <div class="row">
            <div class="form-group col-sm-4"><label>Duration</label><select name="duration" class="form-control">
                <?php foreach ($durations as $d): ?><option value="<?= $d ?>" <?= (int) $o('duration', 5) === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach ?>
            </select></div>
            <div class="form-group col-sm-8"><label>Where the titles come from</label><select name="source" class="form-control">
                <?php foreach ($sources as $k => $l): ?><option value="<?= $k ?>" <?= $o('source', 'client_request') === $k ? 'selected' : '' ?>><?= esc($l) ?></option><?php endforeach ?>
            </select></div>
        </div>
        <div class="form-group"><label>Note for the writer</label>
            <textarea name="note" class="form-control" rows="2" maxlength="1000" placeholder="Optional: e.g. the client works with county health teams; include practical tools"><?= esc($o('note')) ?></textarea></div>
        <button type="submit" class="btn btn-primary">Add to the list</button>
    </form>
    <?php if ($skipped): ?>
        <h4 style="margin-top:20px">Not added</h4>
        <table class="table table-condensed small"><?php foreach ($skipped as $s): ?><tr><td><?= esc($s['title']) ?></td><td class="text-warning"><?= esc($s['reason']) ?></td></tr><?php endforeach ?></table>
    <?php endif ?>
</div>
<div class="col-md-7">
    <?php $keep = array_filter(['status' => $status, 'sort' => $sort, 'q' => $q]); $back = '?' . http_build_query($keep + ($pageNo > 1 ? ['page' => $pageNo] : [])); ?>
    <ul class="list-inline">
        <li><a href="<?= site_url($base) . '?' . http_build_query(array_filter(['sort' => $sort, 'q' => $q])) ?>" class="<?= $status === '' ? 'label label-primary' : '' ?>">All (<?= array_sum($counts) ?>)</a></li>
        <?php foreach (['waiting', 'queued', 'skipped', 'duplicate', 'removed'] as $k): if (empty($counts[$k])) { continue; } ?>
            <li><a href="<?= site_url($base) . '?' . http_build_query(array_filter(['status' => $k, 'sort' => $sort, 'q' => $q])) ?>" class="<?= $status === $k ? 'label label-primary' : '' ?>"><?= esc($lbl[$k][0]) ?> (<?= $counts[$k] ?>)</a></li>
        <?php endforeach ?>
    </ul>
    <form class="form-inline" method="get" action="<?= site_url($base) ?>" style="margin-bottom:8px">
        <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= esc($status, 'attr') ?>"><?php endif ?>
        <input type="text" name="q" class="form-control input-sm" placeholder="Title contains" value="<?= esc($q, 'attr') ?>">
        <select name="sort" class="form-control input-sm"><?php foreach ($sorts as $k => $l): ?><option value="<?= esc($k, 'attr') ?>" <?= $sort === $k ? 'selected' : '' ?>><?= esc($l) ?></option><?php endforeach ?></select>
        <button class="btn btn-default btn-sm">Show</button>
    </form>
    <?php if ($status === 'duplicate' && ! empty($counts['duplicate'])): ?>
    <form method="post" action="<?= site_url($base . '/bulk') ?>" style="margin-bottom:8px" onsubmit="return confirm('Clear all <?= (int) $counts['duplicate'] ?> duplicates? They move to Removed; the originals stay.')">
        <?= csrf_field() ?><input type="hidden" name="action" value="clear_duplicates"><input type="hidden" name="back" value="?status=removed">
        <button class="btn btn-warning btn-sm">Clear all duplicates (<?= number_format($counts['duplicate']) ?>)</button>
        <span class="small text-muted">They are only records of a title sent twice; the original of each stays on the list.</span>
    </form>
    <?php endif ?>
    <form id="tl-bulk" method="post" action="<?= site_url($base . '/bulk') ?>" class="form-inline well well-sm" style="margin-bottom:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="back" value="<?= esc($back, 'attr') ?>">
        <strong>Ticked titles:</strong>
        <select name="action" class="form-control input-sm no-select2">
            <option value="retry">Check again (after a fix elsewhere)</option>
            <option value="duration5">Set to 5 days and check again</option>
            <option value="duration10">Set to 10 days and check again</option>
            <option value="area">Move to the area below and check again</option>
            <option value="remove">Remove from the list</option>
        </select>
        <select name="area_id" class="form-control input-sm"><option value="">(area, for “Move”)</option>
            <?php foreach ($areas as $a): ?><option value="<?= $a['area_id'] ?>"><?= esc($a['area']) ?></option><?php endforeach ?>
        </select>
        <button class="btn btn-primary btn-sm" onclick="return document.querySelectorAll('.tl-pick:checked').length ? true : (alert('Tick at least one title.'), false)">Apply</button>
    </form>
    <table class="table table-condensed table-bordered small">
        <thead><tr><th><input type="checkbox" onclick="document.querySelectorAll('.tl-pick:not(:disabled)').forEach(c => c.checked = this.checked)" title="Tick all on this page"></th>
            <th>Title</th><th>Area</th><th>Days</th><th>From</th><th>Status</th><th>Added (UTC)</th><th></th></tr></thead>
        <tbody>
        <?php if (! $rows): ?><tr><td colspan="8"><em><?= $q !== '' ? 'No titles match.' : 'No titles yet.' ?></em></td></tr><?php endif ?>
        <?php foreach ($rows as $r): [$l, $c] = $lbl[$r['status']] ?? [$r['status'], 'default']; $fixable = in_array($r['status'], ['waiting', 'skipped', 'duplicate', 'removed'], true); ?>
            <tr>
                <td><input type="checkbox" class="tl-pick" name="ids[]" value="<?= (int) $r['id'] ?>" form="tl-bulk" <?= $fixable ? '' : 'disabled' ?>></td>
                <td><?= esc($r['title']) ?><?= $r['note'] ? '<br><span class="text-muted">' . esc(mb_substr($r['note'], 0, 120)) . '</span>' : '' ?>
                    <?php if ($fixable): ?>
                    <details style="margin-top:4px"><summary class="text-primary" style="cursor:pointer">Fix<?= $r['status'] === 'waiting' ? ' / edit' : '' ?></summary>
                        <form method="post" action="<?= site_url($base . '/' . $r['id'] . '/fix') ?>" style="margin-top:4px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="back" value="<?= esc($back, 'attr') ?>">
                            <textarea name="title" class="form-control input-sm" rows="2" maxlength="300"><?= esc(preg_replace('/\s*Training Course$/u', '', $r['title'])) ?></textarea>
                            <span class="text-muted">At most 150 characters with “Training Course”, which is added.</span>
                            <div class="form-inline" style="margin-top:4px">
                                <select name="duration" class="form-control input-sm no-select2"><?php foreach ($durations as $d): ?><option value="<?= $d ?>" <?= (int) $r['duration'] === $d ? 'selected' : '' ?>><?= $d ?> days</option><?php endforeach ?></select>
                                <button class="btn btn-primary btn-xs">Save and check</button>
                            </div>
                        </form>
                    </details>
                    <?php endif ?></td>
                <td><?= esc($areaNames[$r['area_id']] ?? '#' . $r['area_id']) ?></td>
                <td><?= (int) $r['duration'] ?></td>
                <td><?= esc($sources[$r['source']] ?? $r['source']) ?></td>
                <td><span class="label label-<?= $c ?>"><?= esc($l) ?></span>
                    <?php if ($r['generation_id']): ?><br><a href="<?= site_url('admin/automation/courses/' . $r['generation_id']) ?>">#<?= (int) $r['generation_id'] ?> <?= esc($genLabels[$r['gen_status']] ?? (string) $r['gen_status']) ?></a><?php endif ?>
                    <?php if ($r['status'] === 'duplicate'): $og = $r['orig'] ?? null; ?>
                        <br><span class="text-muted">Not added again.<?php if ($og): ?> The original (#<?= (int) $og['id'] ?>) is <?= esc(mb_strtolower($lbl[$og['status']][0] ?? $og['status'])) ?><?php if ($og['generation_id']): ?>:
                            <a href="<?= site_url('admin/automation/courses/' . $og['generation_id']) ?>">#<?= (int) $og['generation_id'] ?> <?= esc($genLabels[$og['gen_status']] ?? (string) $og['gen_status']) ?></a><?php endif ?>.<?php endif ?></span>
                    <?php elseif ($r['reason']): ?><br><span class="text-muted"><?= esc($r['reason']) ?></span><?php endif ?></td>
                <td><?= esc(substr($r['created_at'], 0, 16)) ?></td>
                <td><?php if ($r['status'] === 'waiting'): ?>
                    <?= form_open($base . '/' . $r['id'] . '/remove', ['onsubmit' => "return confirm('Remove this title from the list?')"]) ?><button class="btn btn-default btn-xs">Remove</button><?= form_close() ?>
                <?php endif ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?= view('Datacrest\\Automation\\Views\\_pager', ['total' => $total, 'page' => $pageNo, 'per' => 50, 'params' => $keep]) ?>
</div>
</div></div>
