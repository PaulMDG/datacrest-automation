<?php /** @var array $filters @var int $page @var list<array> $rows @var int $total @var array $counts @var array $areas @var array $genLabels @var float $threshold @var string $base
 *  @var array $presets @var bool $canGenerate */
$cls = ['needs_review' => 'info', 'manual_review' => 'warning', 'content_approved' => 'success', 'failed' => 'danger', 'rejected' => 'default', 'queued' => 'default', 'generating' => 'primary']; ?>
<div class="container-fluid">
    <ul class="list-inline">
        <li><a href="<?= site_url($base) ?>" class="<?= $filters['status'] === '' ? 'label label-primary' : '' ?>">All (<?= array_sum($counts) ?>)</a></li>
        <?php foreach ($genLabels as $k => $l): if (! $counts[$k]) { continue; } ?>
            <li><a href="<?= site_url($base) . '?status=' . $k ?>" class="<?= $filters['status'] === $k ? 'label label-primary' : '' ?>"><?= esc($l) ?> (<?= $counts[$k] ?>)</a></li>
        <?php endforeach ?>
    </ul>
    <form class="form-inline" method="get" action="<?= site_url($base) ?>" style="margin-bottom:10px">
        <input type="hidden" name="status" value="<?= esc($filters['status'], 'attr') ?>">
        <select name="area_id" class="form-control input-sm"><option value="">All areas</option>
            <?php foreach ($areas as $id => $n): ?><option value="<?= $id ?>" <?= $filters['area_id'] === $id ? 'selected' : '' ?>><?= esc($n) ?></option><?php endforeach ?>
        </select>
        <label class="checkbox-inline"><input type="checkbox" name="specialist" value="1" <?= $filters['specialist'] ? 'checked' : '' ?>> Specialist topics only</label>
        <label class="checkbox-inline"><input type="checkbox" name="style" value="missed" <?= $filters['style'] === 'missed' ? 'checked' : '' ?>> House style not met</label>
        <select name="sort" class="form-control input-sm">
            <?php foreach (['' => 'Newest first', 'oldest' => 'Oldest first', 'title' => 'Title A–Z', 'quality' => 'Lowest quality first', 'status' => 'Status'] as $k => $l): ?>
                <option value="<?= $k ?>" <?= $filters['sort'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach ?>
        </select>
        <input type="text" name="q" class="form-control input-sm" placeholder="Title contains" value="<?= esc($filters['q'], 'attr') ?>">
        <button class="btn btn-default btn-sm">Filter</button>
    </form>
    <?php if ($canGenerate): ?>
    <form id="bulk-edit" method="post" action="<?= site_url($base . '/ai-edit') ?>" class="form-inline well well-sm" style="margin-bottom:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="back" value="<?= esc('?' . http_build_query(array_filter($filters + ['page' => $page > 1 ? $page : null])), 'attr') ?>">
        <strong>Ticked courses on the website:</strong>
        <select name="preset" class="form-control input-sm no-select2">
            <option value="house_style">Edit with AI: bring to the house style</option>
            <option value="intro">Edit with AI: fix the introduction only</option>
            <option value="seo">Edit with AI: more search-friendly</option>
            <option value="practical">Edit with AI: more practical topics</option>
            <option value="">Edit with AI: only my instruction</option>
        </select>
        <input name="instruction" class="form-control input-sm" maxlength="1000" placeholder="Extra instruction (optional)" style="min-width:220px">
        <button class="btn btn-primary btn-sm" onclick="return document.querySelectorAll('.dc-pick:checked').length ? confirm('Queue an AI edit for ' + document.querySelectorAll('.dc-pick:checked').length + ' course(s)?') : (alert('Tick at least one course.'), false)">Queue AI edits</button>
        <span class="small text-muted">Only courses on the website are edited; each is checked again and, with “publish as generated”, replaces the website text when it passes (undo on its page).</span>
    </form>
    <?php endif ?>
    <table class="table table-condensed table-hover table-bordered">
        <thead><tr><?php if ($canGenerate): ?><th><input type="checkbox" onclick="document.querySelectorAll('.dc-pick:not(:disabled)').forEach(c => c.checked = this.checked)" title="Tick all on this page"></th><?php endif ?><th>#</th><th>Course</th><th>Area</th><th>Days</th><th>Quality</th><th>Checks</th><th>Status</th><th>Source</th><th>Versions</th><th>AI cost</th><th>Created (UTC)</th></tr></thead>
        <tbody>
        <?php if (! $rows): ?><tr><td colspan="12"><em>No generated courses<?= array_filter($filters) ? ' match these filters' : ' yet. Approve recommendations and use "Generate Approved Courses", or write a specific course.' ?></em></td></tr><?php endif ?>
        <?php foreach ($rows as $g): ?>
            <tr>
                <?php if ($canGenerate): ?><td><input type="checkbox" class="dc-pick" name="ids[]" value="<?= (int) $g['id'] ?>" form="bulk-edit" <?= in_array($g['status'], ['published', 'publish_problem'], true) ? '' : 'disabled title="Not on the website"' ?>></td><?php endif ?>
                <td><?= (int) $g['id'] ?></td>
                <td><a href="<?= site_url($base . '/' . $g['id']) ?>"><?= esc($g['title']) ?></a><?= (int) $g['specialist_flag'] ? ' <span class="label label-warning">specialist</span>' : '' ?></td>
                <td><?= esc($areas[$g['area_id']] ?? '#' . $g['area_id']) ?></td>
                <td><?= (int) $g['duration'] ?></td>
                <td><?= $g['quality_score'] === null ? '—' : '<span class="' . ((float) $g['quality_score'] >= $threshold ? 'text-success' : 'text-danger') . '">' . number_format((float) $g['quality_score'], 0) . '</span>' ?></td>
                <td><?= $g['mandatory_ok'] === null ? '—' : ((int) $g['mandatory_ok'] ? '<span class="text-success">pass</span>' : '<span class="text-danger">fail</span>') ?></td>
                <td><span class="label label-<?= $cls[$g['status']] ?? 'default' ?>"><?= esc($genLabels[$g['status']] ?? $g['status']) ?></span></td>
                <td><?= esc($g['source']) ?></td>
                <td><?= (int) $g['current_version'] ?></td>
                <td>$<?= number_format((float) $g['cost_usd'], 4) ?></td>
                <td><?= esc(substr($g['created_at'], 0, 16)) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?= view('Datacrest\\Automation\\Views\\_pager', ['total' => $total, 'page' => $page, 'per' => 50, 'params' => $filters]) ?>
</div>
