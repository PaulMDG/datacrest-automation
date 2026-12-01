<?php
/** @var array $groups @var string $status @var string $rule @var int $pageNo @var int $total @var array $rows @var string $origin @var array $rules @var callable $can */
$sevCls = ['P0' => 'danger', 'P1' => 'warning', 'P2' => 'info', 'P3' => 'default'];
$ev     = static function (array $e): string {
    unset($e['scope']);
    $parts = [];
    foreach ($e as $k => $v) {
        $parts[] = $k . ': ' . (is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (string) $v);
    }

    return mb_substr(implode(' · ', $parts), 0, 700);
};
?>
<div class="container-fluid">
    <ul class="nav nav-pills" style="margin-bottom:10px">
        <?php foreach (['open' => 'Open', 'ignored' => 'Ignored', 'closed' => 'Fixed (closed)'] as $k => $l): ?>
            <li class="<?= $status === $k ? 'active' : '' ?>"><a href="<?= site_url('admin/automation/seo/issues') ?>?status=<?= $k ?>"><?= $l ?></a></li>
        <?php endforeach ?>
    </ul>
    <div class="row">
        <div class="col-md-<?= $rule ? 4 : 12 ?>">
            <?php if (! $groups): ?>
                <p class="text-muted">No <?= esc($status) ?> issues.</p>
            <?php else: ?>
            <table class="table table-condensed table-hover">
                <thead><tr><th></th><th>Problem</th><th class="text-right">Pages / items</th><?php if (! $rule): ?><th>What to do</th><th>Last seen (UTC)</th><?php endif ?></tr></thead>
                <?php foreach ($groups as $g): $r = $rules[$g['rule']] ?? [$g['severity'], $g['rule'], '']; ?>
                    <tr class="<?= $g['rule'] === $rule ? 'active' : '' ?>"><td><span class="label label-<?= $sevCls[$g['severity']] ?? 'default' ?>"><?= esc($g['severity']) ?></span></td>
                        <td><a href="<?= site_url('admin/automation/seo/issues') ?>?status=<?= esc($status) ?>&amp;rule=<?= esc($g['rule']) ?>"><?= esc($r[1]) ?></a></td>
                        <td class="text-right"><?= number_format((int) $g['n']) ?></td>
                        <?php if (! $rule): ?><td class="small text-muted"><?= esc($r[2]) ?></td><td class="small"><?= esc(substr((string) $g['last_seen'], 0, 16)) ?></td><?php endif ?></tr>
                <?php endforeach ?>
            </table>
            <?php endif ?>
        </div>
        <?php if ($rule): ?>
        <div class="col-md-8">
            <h4><?= esc($rules[$rule][1]) ?> <small><?= esc($rules[$rule][2]) ?></small></h4>
            <table class="table table-condensed small">
                <thead><tr><th>Page</th><th>Details</th><th>Seen</th><th></th></tr></thead>
                <?php foreach ($rows as $i): ?>
                    <tr><td style="max-width:320px;word-break:break-all"><?php if ($i['path']): ?><a href="<?= esc(rtrim($origin, '/') . $i['path']) ?>" target="_blank" rel="noopener"><?= esc($i['path']) ?></a><?php else: ?><em>site-wide</em><?php endif ?></td>
                        <td style="word-break:break-word"><?= esc($ev($i['evidence'])) ?></td>
                        <td style="white-space:nowrap"><?= esc(substr((string) $i['first_seen_at'], 0, 10)) ?> → <?= esc(substr((string) $i['last_seen_at'], 0, 10)) ?><?= (int) $i['occurrences'] > 1 ? ' (' . (int) $i['occurrences'] . '×)' : '' ?></td>
                        <td><?php if ($can('auto_seo_geo.manage') && $status !== 'closed'): ?>
                            <?= form_open('admin/automation/seo/issues/' . (int) $i['id']) ?><input type="hidden" name="rule" value="<?= esc($rule) ?>">
                                <input type="hidden" name="to" value="<?= $status === 'ignored' ? 'open' : 'ignored' ?>">
                                <button class="btn btn-default btn-xs" type="submit"><?= $status === 'ignored' ? 'Put back' : 'Ignore' ?></button><?= form_close() ?>
                        <?php endif ?></td></tr>
                <?php endforeach ?>
            </table>
            <?= view('Datacrest\\Automation\\Views\\_pager', ['total' => $total, 'page' => $pageNo, 'per' => 100, 'params' => ['status' => $status, 'rule' => $rule]]) ?>
        </div>
        <?php endif ?>
    </div>
</div>
