<?php
/**
 * @var array $g @var ?\Datacrest\Automation\Modules\AutoCourse\Content\CourseContent $content @var int $shownVersion
 * @var \Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle $style @var ?string $preview @var ?array $validation
 * @var list<array> $versions @var list<array> $history @var array $genLabels @var array $areas @var ?array $rec
 * @var bool $canApprove @var bool $canGenerate @var int $maxManual @var string $base @var array $publish
 * @var list<array> $edits @var array $presets @var array $editLabels @var bool $live
 */
$mand   = $validation ? json_decode($validation['mandatory'], true) : [];
$qual   = $validation ? json_decode($validation['quality'], true) : [];
$review = $validation ? json_decode((string) $validation['ai_review'], true) : null;
$sim    = $validation ? json_decode((string) $validation['similar'], true) : [];
$spec   = json_decode((string) $g['specialist_reasons'], true) ?: [];
$crit   = ['relevance' => 'Content relevance', 'structure' => 'Course structure', 'practical' => 'Practical usefulness', 'originality' => 'Originality', 'writing' => 'Writing quality', 'seo' => 'SEO readiness'];
$isCurrent = $shownVersion === (int) $g['current_version'];
$reviewable = in_array($g['status'], ['needs_review', 'manual_review'], true);
?>
<div class="container-fluid">
    <p><a href="<?= site_url($base) ?>">&larr; All generated courses</a><?= $rec ? ' · from <a href="' . site_url('admin/automation/recommendations/' . $rec['id']) . '">recommendation #' . (int) $rec['id'] . '</a>' : '' ?></p>
    <h4><?= esc($g['title']) ?> <span class="label label-info"><?= esc($genLabels[$g['status']] ?? $g['status']) ?></span>
        <?= (int) $g['specialist_flag'] ? '<span class="label label-warning">specialist topic: ' . esc(implode(', ', $spec)) . '</span>' : '' ?></h4>
    <p class="text-muted small">#<?= (int) $g['id'] ?> · <?= esc($areas[$g['area_id']] ?? '') ?> · <?= (int) $g['duration'] ?> days · <?= esc($g['source']) ?>
        · AI cost so far $<?= number_format((float) $g['cost_usd'], 4) ?> · automatic revisions <?= (int) $g['ai_revisions'] ?>, requested <?= (int) $g['manual_revisions'] ?>/<?= $maxManual ?>
        <?= $g['content_approved_at'] ? ' · content approved ' . esc($g['content_approved_at']) . ' UTC' . ($g['content_approved_by'] ? ' by user #' . (int) $g['content_approved_by'] : ' automatically') : '' ?>
        <?= $g['expert_reviewed_by'] ? ' · expert: ' . esc($g['expert_reviewed_by']) : '' ?></p>
    <?php if ($g['review_reason']): ?><div class="alert alert-warning"><?= esc($g['review_reason']) ?></div><?php endif ?>
    <?php if ($g['status'] === 'failed'): ?>
        <div class="alert alert-danger">Failed: <?= esc((string) $g['last_error']) ?>
            <?php if ($canGenerate): ?>
                <form method="post" action="<?= site_url($base . '/' . $g['id'] . '/retry') ?>" style="margin-top:8px"><?= csrf_field() ?><button class="btn btn-warning btn-sm">Retry</button></form>
            <?php endif ?>
        </div>
    <?php endif ?>
    <?php if (in_array($g['status'], ['queued', 'generating'], true)): ?><div class="alert alert-info">Being written in the background. Reload this page in a minute or two.</div><?php endif ?>
    <?= view('Datacrest\Automation\Views\generations\_publish', ['g' => $g, 'base' => $base, 'publish' => $publish]) ?>
    <?= view('Datacrest\Automation\Views\generations\_ai_edit', ['g' => $g, 'base' => $base, 'edits' => $edits, 'presets' => $presets, 'editLabels' => $editLabels,
        'live' => (bool) $live, 'canGenerate' => $canGenerate, 'canPublish' => (bool) ($publish['canPublish'] ?? false)]) ?>

    <?php if ($content): ?>
    <div class="row">
        <div class="col-md-7">
            <div class="panel panel-default">
                <div class="panel-heading">Preview as it will appear on the website — version <?= $shownVersion ?><?= $isCurrent ? ' (current)' : ' (older version)' ?></div>
                <div class="panel-body" style="max-height:700px;overflow:auto"><?= $preview /* built by our own renderer from escaped plain text */ ?></div>
            </div>
        </div>
        <div class="col-md-5">
            <?php if ($validation): ?>
            <div class="panel panel-<?= (int) $validation['mandatory_ok'] ? 'success' : 'danger' ?>">
                <div class="panel-heading">Blocking checks (version <?= (int) $validation['version_no'] ?>): <strong><?= (int) $validation['mandatory_ok'] ? 'all pass' : 'FAIL' ?></strong></div>
                <ul class="list-group">
                <?php foreach ($mand as $m): ?>
                    <li class="list-group-item small"><?= $m['ok'] ? '<span class="text-success">✔</span>' : '<span class="text-danger">✘</span>' ?> <?= esc(str_replace('_', ' ', $m['check'])) ?><?= $m['ok'] ? '' : ' — ' . esc($m['message']) ?></li>
                <?php endforeach ?>
                </ul>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading">Quality <strong><?= number_format((float) $validation['quality_score'], 0) ?></strong> / 100 (needed: <?= number_format((float) $validation['threshold'], 0) ?>)
                    <?= $review === null ? '<span class="text-muted small"> — AI review unavailable, rules only</span>' : (isset($review['_version']) && (int) $review['_version'] !== (int) $validation['version_no'] ? '<span class="text-muted small"> — AI review from version ' . (int) $review['_version'] . '</span>' : '') ?></div>
                <table class="table table-condensed small">
                <?php foreach ($crit as $k => $l): $b = $qual[$k] ?? null; ?>
                    <tr><td><?= $l ?> <span class="text-muted">(<?= (int) ($b['weight'] ?? 0) ?>%)</span></td><td><?= $b ? number_format((float) $b['score'], 0) : '—' ?></td><td><?= esc($b['reason'] ?? '') ?></td></tr>
                <?php endforeach ?>
                </table>
                <?php if (! empty($review['issues'])): ?><div class="panel-body small"><strong>Reviewer notes:</strong><ul><?php foreach ($review['issues'] as $i): ?><li><?= esc($i) ?></li><?php endforeach ?></ul></div><?php endif ?>
            </div>
            <?php if (! empty($sim['content']['course_id'])): ?>
                <p class="small">Closest existing course content: <a href="<?= site_url('course/' . (int) $sim['content']['course_id']) ?>" target="_blank" rel="noopener"><?= esc($sim['content']['title']) ?></a>
                    (<?= round((float) $sim['content']['max'] * 100) ?>% shared phrasing)</p>
            <?php endif ?>
            <?php endif ?>

            <?php if ($reviewable && $isCurrent && $canApprove): ?>
                <form method="post" action="<?= site_url($base . '/' . $g['id'] . '/approve') ?>" class="well well-sm">
                    <?= csrf_field() ?>
                    <?php if ((int) $g['specialist_flag']): ?>
                        <div class="form-group"><label>Subject expert who reviewed it (required)</label><input name="expert" class="form-control input-sm" maxlength="190" required></div>
                    <?php endif ?>
                    <input name="note" class="form-control input-sm" maxlength="1000" placeholder="Note (optional)" style="margin-bottom:6px">
                    <button class="btn btn-success btn-sm" <?= $validation && (int) $validation['mandatory_ok'] ? '' : 'disabled title="Blocking checks must pass first"' ?>>Approve content</button>
                    <button class="btn btn-danger btn-sm" formaction="<?= site_url($base . '/' . $g['id'] . '/reject') ?>" onclick="return confirm('Reject this generated course?')">Reject</button>
                </form>
            <?php endif ?>
            <?php if ($reviewable && $canGenerate && (int) $g['manual_revisions'] < $maxManual): ?>
                <form method="post" action="<?= site_url($base . '/' . $g['id'] . '/revise') ?>" class="well well-sm">
                    <?= csrf_field() ?>
                    <label>Ask the AI to revise</label>
                    <textarea name="instructions" class="form-control input-sm" rows="2" maxlength="1500" placeholder="What should change? e.g. more on digital tools; fewer theory topics" required></textarea>
                    <button class="btn btn-default btn-sm" style="margin-top:6px">Request revision</button>
                </form>
            <?php endif ?>

            <h5>Versions</h5>
            <ul class="small">
            <?php foreach ($versions as $ver): ?>
                <li><a href="<?= site_url($base . '/' . $g['id']) . '?v=' . (int) $ver['version_no'] ?>">v<?= (int) $ver['version_no'] ?></a> — <?= esc(str_replace('_', ' ', $ver['origin'])) ?>
                    <?= $ver['model'] ? '(' . esc($ver['model']) . ')' : '' ?><?= $ver['edited_by'] ? ' by user #' . (int) $ver['edited_by'] : '' ?> · <?= esc(substr($ver['created_at'], 0, 16)) ?><?= $ver['note'] ? ' · ' . esc(mb_substr($ver['note'], 0, 80)) : '' ?></li>
            <?php endforeach ?>
            </ul>
        </div>
    </div>

    <?php if ($reviewable && $isCurrent && $canApprove): ?>
        <h4>Edit content</h4>
        <p class="text-muted small">Title, area and duration stay as approved. Saving creates a new version and re-runs every check (no AI cost).</p>
        <form method="post" action="<?= site_url($base . '/' . $g['id'] . '/edit') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="version" value="<?= (int) $g['version'] ?>">
            <div class="form-group"><label>Introduction <small class="text-muted">(leave a blank line between paragraphs)</small></label>
                <textarea name="intro" class="form-control" rows="7"><?= esc(implode("\n\n", $content->intro)) ?></textarea></div>
            <div class="row">
                <div class="col-md-6 form-group"><label>Target audience <small class="text-muted">(one per line)</small></label><textarea name="target_audience" class="form-control" rows="8"><?= esc(implode("\n", $content->audience)) ?></textarea></div>
                <div class="col-md-6 form-group"><label><?= esc($style->objectivesLabel) ?> <small class="text-muted">(one per line)</small></label><textarea name="objectives" class="form-control" rows="8"><?= esc(implode("\n", $content->objectives)) ?></textarea></div>
            </div>
            <?php if ($style->includeOutcomes): ?><div class="form-group"><label>Learning outcomes <small class="text-muted">(one per line)</small></label><textarea name="learning_outcomes" class="form-control" rows="5"><?= esc(implode("\n", $content->outcomes)) ?></textarea></div><?php endif ?>
            <?php if ($style->includeMethodology): ?><div class="form-group"><label>Training methodology</label><textarea name="methodology" class="form-control" rows="3"><?= esc($content->methodology) ?></textarea></div>
            <?php else: ?><input type="hidden" name="methodology" value="<?= esc($content->methodology, 'attr') ?>"><?php endif ?>
            <div class="form-group"><label>Modules <small class="text-muted">(a line starting with # is a module title; the lines under it are its topics)</small></label>
                <textarea name="modules" class="form-control" rows="20" style="font-family:monospace"><?php foreach ($content->modules as $m) { echo esc('# ' . $m['title']) . "\n"; foreach ($m['topics'] as $t) { echo esc($t) . "\n"; } echo "\n"; } ?></textarea></div>
            <button class="btn btn-primary">Save new version and re-check</button>
        </form>
    <?php endif ?>
    <?php endif ?>

    <h4>History</h4>
    <table class="table table-condensed small"><thead><tr><th>When (UTC)</th><th>Action</th><th>Status</th><th>Who</th><th>Note</th></tr></thead><tbody>
    <?php foreach ($history as $h): ?>
        <tr><td><?= esc($h['created_at']) ?></td><td><?= esc($h['action']) ?></td>
            <td><?= esc(($h['from_status'] ? ($genLabels[$h['from_status']] ?? $h['from_status']) . ' → ' : '') . ($genLabels[$h['to_status']] ?? $h['to_status'])) ?></td>
            <td><?= esc($h['actor_type'] . ($h['user_id'] ? ' #' . $h['user_id'] : '')) ?></td><td><?= esc((string) $h['note']) ?></td></tr>
    <?php endforeach ?></tbody></table>
</div>
