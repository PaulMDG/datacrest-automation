<?php /** @var array $res @var array $filters @var int $page @var list<string> $actions */
$qs = static fn (array $extra) => http_build_query(array_filter($extra + $filters + ['from' => $res['from'], 'to' => $res['to']]));
$j  = static function (?string $json): string {
    if ($json === null || $json === '') {
        return '';
    }
    $s = json_encode(json_decode($json, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return mb_strlen($s) > 300 ? mb_substr($s, 0, 300) . '…' : $s;
};
?>
<div class="container-fluid">
    <?php if (! empty($res['error'])): ?><div class="alert alert-danger"><?= esc($res['error']) ?></div><?php endif ?>
    <form method="get" class="form-inline" style="margin-bottom:10px">
        <input type="date" name="from" value="<?= esc($res['from'], 'attr') ?>" class="form-control input-sm"> to
        <input type="date" name="to" value="<?= esc($res['to'], 'attr') ?>" class="form-control input-sm">
        <select name="action" class="form-control input-sm"><option value="">All actions</option>
            <?php foreach ($actions as $a): ?><option<?= $filters['action'] === $a ? ' selected' : '' ?>><?= esc($a) ?></option><?php endforeach ?></select>
        <select name="entity_type" class="form-control input-sm"><option value="">Anything</option>
            <?php foreach (['recommendation', 'generation', 'setting', 'user', 'module', 'job'] as $t): ?><option<?= $filters['entity_type'] === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
        <input name="entity_id" value="<?= esc($filters['entity_id'], 'attr') ?>" placeholder="ID" class="form-control input-sm" style="width:90px">
        <input name="user_id" value="<?= $filters['user_id'] ?: '' ?>" placeholder="User #" class="form-control input-sm" style="width:80px">
        <button class="btn btn-default btn-sm">Show</button>
    </form>
    <p class="small text-muted"><?= (int) $res['total'] ?> entries. Every decision, setting change, permission change and publishing step is recorded here; entries cannot be edited.</p>
    <table class="table table-condensed table-striped small">
        <thead><tr><th>When (UTC)</th><th>Who</th><th>Action</th><th>On</th><th>Before</th><th>After</th></tr></thead>
        <tbody>
        <?php foreach ($res['rows'] as $r): ?>
            <tr><td style="white-space:nowrap"><?= esc(substr($r['created_at'], 0, 16)) ?></td>
                <td><?= $r['user_id'] ? 'user #' . (int) $r['user_id'] : esc($r['actor_type']) ?></td>
                <td><?= esc($r['action']) ?></td>
                <td><?php if ($r['entity_type'] === 'generation'): ?><a href="<?= site_url('admin/automation/courses/' . (int) $r['entity_id']) ?>">course #<?= (int) $r['entity_id'] ?></a>
                    <?php elseif ($r['entity_type'] === 'recommendation'): ?><a href="<?= site_url('admin/automation/recommendations/' . (int) $r['entity_id']) ?>">recommendation #<?= (int) $r['entity_id'] ?></a>
                    <?php else: ?><?= esc(trim($r['entity_type'] . ' ' . $r['entity_id'])) ?><?php endif ?></td>
                <td><code style="white-space:pre-wrap"><?= esc($j($r['before_json'])) ?></code></td>
                <td><code style="white-space:pre-wrap"><?= esc($j($r['after_json'])) ?></code></td></tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?php if ($res['total'] > $page * 50): ?><a class="btn btn-default btn-sm" href="?<?= $qs(['page' => $page + 1]) ?>">Older</a><?php endif ?>
    <?php if ($page > 1): ?><a class="btn btn-default btn-sm" href="?<?= $qs(['page' => $page - 1]) ?>">Newer</a><?php endif ?>
</div>
