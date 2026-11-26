<?php /** @var array $estimate @var int $usedToday @var int $dailyLimit @var string $base */
$ok = array_filter($estimate['items'], static fn ($i) => $i['ok']); ?>
<div class="container-fluid">
    <h4>Generate approved courses — please confirm</h4>
    <table class="table table-condensed table-bordered">
        <thead><tr><th>#</th><th>Recommendation</th><th>Will be generated?</th></tr></thead>
        <tbody>
        <?php foreach ($estimate['items'] as $i): ?>
            <tr class="<?= $i['ok'] ? '' : 'text-muted' ?>"><td><?= (int) $i['id'] ?></td><td><?= esc($i['title']) ?></td>
                <td><?= $i['ok'] ? 'Yes' : 'No — it is ' . esc(str_replace('_', ' ', $i['status'])) . ' (only approved ones are generated)' ?></td></tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <p>Estimated AI cost: <strong><?= $estimate['total_usd'] === null ? 'unknown (set model prices first)' : '$' . number_format($estimate['total_usd'], 4) ?></strong>
        <?= $estimate['per_course_usd'] !== null ? '(about $' . number_format($estimate['per_course_usd'], 4) . ' per course, including one revision)' : '' ?>.
        Generations today: <?= $usedToday ?> of <?= $dailyLimit ?>.</p>
    <p class="text-muted">Courses are written in the background (a few minutes each). Nothing is published: every course waits for content approval.</p>
    <?php if ($ok): ?>
    <form method="post" action="<?= site_url($base . '/generate') ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="confirm" value="1">
        <?php foreach ($ok as $i): ?><input type="hidden" name="ids[]" value="<?= (int) $i['id'] ?>"><?php endforeach ?>
        <button class="btn btn-success">Generate <?= count($ok) ?> course(s)</button>
        <a class="btn btn-default" href="<?= site_url($base . '?status=approved') ?>">Cancel</a>
    </form>
    <?php else: ?>
        <a class="btn btn-default" href="<?= site_url($base . '?status=approved') ?>">Back</a>
    <?php endif ?>
</div>
