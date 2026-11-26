<?php
/**
 * @var string $brand
 * @var list<array{check: string, status: string, detail: string}> $results
 * @var string $overall
 * @var list<array<string, mixed>> $audit
 * @var list<string> $permissions
 */
$label = ['ok' => 'success', 'warn' => 'warning', 'fail' => 'danger'];
?>
<div class="container-fluid">
    <h3>Automation status <small><?= esc($brand) ?></small></h3>
    <p><a class="btn btn-primary btn-sm" href="<?= site_url('admin/automation/recommendations') ?>">Recommended Courses</a> <a class="btn btn-default btn-sm" href="<?= site_url('admin/automation/courses') ?>">Generated courses</a></p>
    <p class="text-muted">Read-only. Settings are changed with the <code>automation:*</code> commands until the settings page arrives (Milestone 5). Times are UTC.</p>

    <div class="alert alert-<?= $label[$overall] ?>">
        Overall: <strong><?= esc(strtoupper($overall)) ?></strong>
    </div>

    <table class="table table-bordered table-condensed">
        <thead><tr><th style="width:90px">Status</th><th style="width:180px">Check</th><th>Detail</th></tr></thead>
        <tbody>
        <?php foreach ($results as $r): ?>
            <tr>
                <td><span class="label label-<?= $label[$r['status']] ?>"><?= esc(strtoupper($r['status'])) ?></span></td>
                <td><?= esc($r['check']) ?></td>
                <td><?= esc($r['detail']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>

    <p>Your automation permissions: <?= $permissions ? esc(implode(', ', $permissions)) : '<em>none</em>' ?></p>

    <h4>Recent activity</h4>
    <table class="table table-striped table-condensed">
        <thead><tr><th>When (UTC)</th><th>Who</th><th>Action</th><th>Item</th></tr></thead>
        <tbody>
        <?php if (! $audit): ?>
            <tr><td colspan="4"><em>Nothing yet.</em></td></tr>
        <?php endif ?>
        <?php foreach ($audit as $a): ?>
            <tr>
                <td><?= esc($a['created_at']) ?></td>
                <td><?= esc($a['actor_type'] . ($a['user_id'] ? ' #' . $a['user_id'] : '')) ?></td>
                <td><?= esc($a['action']) ?></td>
                <td><?= esc(trim(($a['entity_type'] ?? '') . ' ' . ($a['entity_id'] ?? ''))) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
