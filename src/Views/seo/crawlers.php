<?php
/** @var array $days @var bool $configured */
$main  = ['Googlebot', 'Bingbot', 'OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'ClaudeBot', 'Applebot', 'GPTBot'];
$types = ['course' => 'courses', 'area' => 'areas', 'page' => 'pages', 'home' => 'home', 'cc_prefixed' => 'country-prefixed (redirect)', 'apply' => 'apply',
    'analytics' => 'tracking', 'robots_sitemap' => 'robots/sitemap', 'asset' => 'files', 'default' => '/default/', 'news' => 'news'];
?>
<div class="container-fluid">
    <p class="small text-muted">Requests by search and AI crawlers per day, from the web server's access log (counts only; crawlers recognised by their
        user agent). Server local dates.</p>
    <?php if (! $configured && ! $days): ?>
        <div class="alert alert-info">Crawler statistics are not set up on this site (automation.seoAccessLog in .env, and the nightly
            <code>automation:seo logs</code> line).</div>
    <?php elseif (! $days): ?>
        <p class="text-muted">No data yet.</p>
    <?php else: ?>
    <table class="table table-condensed small">
        <thead><tr><th>Day</th><?php foreach ($main as $b): ?><th class="text-right"><?= esc($b) ?></th><?php endforeach ?></tr></thead>
        <?php foreach ($days as $day => $bots): ?>
            <tr><td><?= esc($day) ?></td>
                <?php foreach ($main as $b): $x = $bots[$b] ?? null; ?>
                    <td class="text-right"><?php if ($x): $err = ($x['status']['5xx'] ?? 0) + ($x['status']['4xx'] ?? 0); $redir = $x['status']['3xx'] ?? 0; ?>
                        <?= number_format($x['hits']) ?><br><span class="text-muted" title="redirects / errors"><?= $x['hits'] ? round($redir / $x['hits'] * 100) : 0 ?>% 3xx<?= $err ? ' · ' . round($err / $x['hits'] * 100) . '% err' : '' ?></span>
                    <?php else: ?>–<?php endif ?></td>
                <?php endforeach ?></tr>
        <?php endforeach ?>
    </table>
    <?php $latest = array_key_first($days); ?>
    <h4>Where crawlers went on <?= esc($latest) ?></h4>
    <table class="table table-condensed small">
        <thead><tr><th>Crawler</th><?php foreach ($types as $t => $l): ?><th class="text-right"><?= esc($l) ?></th><?php endforeach ?></tr></thead>
        <?php foreach ($days[$latest] as $bot => $x): ?>
            <tr><td><?= esc($bot) ?></td><?php foreach ($types as $t => $l): ?><td class="text-right"><?= isset($x['types'][$t]) ? number_format($x['types'][$t]) : '' ?></td><?php endforeach ?></tr>
        <?php endforeach ?>
    </table>
    <?php endif ?>
</div>
