<?php
/** @var array $steps @var int $room @var bool $applyOn @var bool $all @var ?string $why @var callable $can */
$titles = [
    'decide'  => ['1. Decide', 'Same-address groups that are safe to merge: record “merge, keep the course that opens at the address”.', 'auto_seo_geo.decide'],
    'approve' => ['2. Approve', 'Bulk decisions waiting for approval. Approving changes nothing on the website.', 'auto_seo_geo.approve'],
    'apply'   => ['3. Apply to the website', 'Approved bulk decisions. Each group becomes its own change (undo one by one under SEO → Changes).', 'auto_seo_geo.approve'],
];
$buttons = ['decide' => 'Record the decision for these %s groups', 'approve' => 'Approve these %s decisions', 'apply' => 'Apply now (up to today’s limit)'];
$show = $all ? PHP_INT_MAX : 50;
?>
<div class="container-fluid">
    <p class="small text-muted" style="max-width:900px">
        Courses that share one web address: only the oldest can be opened, the others are hidden copies that still appear in lists and search.
        A group is handled here only when it is <strong>safe</strong>, checked against the live site each time this page opens and again when you press a button:
        every course still has the address, the course kept is the one that opens there, the hidden copies have <strong>no applications</strong>,
        the titles are the same, nobody loses the only upcoming dates, and the address has no redirect rule.
        Everything else is listed with the reason and stays for a person to decide one by one.
        Merging a same-address group needs no redirect: the address keeps opening the kept course; the hidden copies are unpublished
        (nothing is deleted, their dates and history stay in the database).
    </p>
    <?php if ($why): ?><div class="alert alert-warning">The SEO module is paused (<?= esc($why) ?>): nothing can be decided, approved or applied.</div><?php endif ?>

    <?php foreach ($steps as $step => $r): [$h, $text, $perm] = $titles[$step]; ?>
        <div class="panel panel-default">
            <div class="panel-heading"><strong><?= esc($h) ?></strong> · <?= number_format(count($r['safe'])) ?> group(s), <?= number_format($r['courses']) ?> hidden course(s) to unpublish
                <?= $r['skipped'] ? '· <span class="text-warning">' . number_format(count($r['skipped'])) . ' left for a person</span>' : '' ?></div>
            <div class="panel-body small">
                <p class="text-muted"><?= esc($text) ?></p>
                <?php if ($step === 'apply'): ?>
                    <p>Today’s limit allows <strong><?= number_format($room) ?></strong> more course(s) to be unpublished (Settings → SEO, daily limit).
                        <?php if ($r['courses'] > $room): ?>The rest is applied on the following days: open this page again tomorrow.<?php endif ?></p>
                    <?php if (! $applyOn): ?><p class="text-warning">Applying is switched off (Settings → SEO, “Allow approvers to apply…”).</p><?php endif ?>
                <?php endif ?>

                <?php if ($r['safe']): ?>
                    <?php if (! $why && $can($perm) && ($step !== 'apply' || ($applyOn && $room > 0))): ?>
                        <?= form_open('admin/automation/seo/duplicates/bulk', ['onsubmit' => "return confirm('Go ahead with this step for the whole list below?')"]) ?>
                            <input type="hidden" name="do" value="<?= esc($step) ?>"><input type="hidden" name="hash" value="<?= esc($r['hash']) ?>">
                            <button class="btn btn-<?= $step === 'apply' ? 'danger' : 'primary' ?> btn-sm"><?= esc(sprintf($buttons[$step], number_format(count($r['safe'])))) ?></button>
                        <?= form_close() ?>
                    <?php elseif (! $can($perm)): ?>
                        <p class="text-muted">You need the “<?= esc(substr($perm, strlen('auto_seo_geo.'))) ?>” permission for this step.</p>
                    <?php endif ?>
                    <table class="table table-condensed" style="margin-top:8px">
                        <thead><tr><th>Group</th><th>Course kept (opens at the address)</th><th>Hidden copies to unpublish</th><th class="text-right">Upcoming dates kept / hidden</th><th>Areas</th></tr></thead>
                        <?php foreach (array_slice($r['safe'], 0, $show) as $g): ?>
                            <tr><td><a href="<?= site_url('admin/automation/seo/duplicates/' . $g['id']) ?>"><?= $g['id'] ?></a></td>
                                <td>#<?= $g['keep'] ?> <?= esc(mb_substr($g['title'], 0, 80)) ?><br><span class="text-muted">/course/<?= esc(mb_substr($g['slug'], 0, 80)) ?></span></td>
                                <td><?= esc('#' . implode(', #', $g['retire'])) ?></td>
                                <td class="text-right"><?= $g['keep_dates'] ?> / <?= $g['hidden_dates'] ?></td>
                                <td><?= $g['areas'] > 1 ? $g['areas'] . ' areas' : '' ?></td></tr>
                        <?php endforeach ?>
                    </table>
                    <?php if (count($r['safe']) > $show): ?><p><a href="?all=1">Show all <?= number_format(count($r['safe'])) ?></a> (the button always covers the whole list)</p><?php endif ?>
                    <p class="text-muted">“Areas”: a hidden copy filed under another training area disappears from that area’s list too; the kept course stays in its own area.</p>
                <?php else: ?>
                    <p>Nothing to do in this step.</p>
                <?php endif ?>

                <?php if ($r['skipped']): ?>
                    <details><summary><?= number_format(count($r['skipped'])) ?> group(s) left for a person (open them one by one)</summary>
                        <table class="table table-condensed"><?php foreach (array_slice($r['skipped'], 0, $all ? PHP_INT_MAX : 200) as $s): ?>
                            <tr><td><a href="<?= site_url('admin/automation/seo/duplicates/' . $s['id']) ?>"><?= $s['id'] ?></a></td><td><?= esc(mb_substr($s['slug'], 0, 80)) ?></td><td><?= esc($s['reason']) ?></td></tr>
                        <?php endforeach ?></table>
                    </details>
                <?php endif ?>
            </div>
        </div>
    <?php endforeach ?>
</div>
