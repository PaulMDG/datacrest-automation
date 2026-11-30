<?php
/**
 * @var array $sum @var array $examples @var int $pending @var bool $nightly @var ?string $why @var string $origin @var callable $can
 * @var array $counts @var array $crawls @var ?array $crawling @var bool $crawlNightly
 */
$labels = ['home' => 'Home page', 'page' => 'Main pages', 'area' => 'Training areas', 'course' => 'Courses', 'news' => 'News'];
$last   = $sum['runs'][0] ?? null;
$okRun  = null;
foreach ($sum['runs'] as $r) {
    if ($r['status'] === 'ok') {
        $okRun = $r;
        break;
    }
}
$tot = ['total' => 0, 'both' => 0, 'db_only' => 0, 'sitemap_only' => 0];
foreach ($sum['by_type'] as $n) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $n[$k];
    }
}
$fmt = static fn ($n): string => number_format((int) $n);
?>
<div class="container-fluid">
    <?php if ($why): ?>
        <div class="alert alert-info">AUTO_SEO_GEO is not running: <?= esc($why) ?>.</div>
    <?php endif ?>

    <div class="row">
        <div class="col-md-8">
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Public URLs</strong>
                    <span class="small text-muted">— what the database says should be public, compared with what the sitemap lists</span></div>
                <?php if (! $last): ?>
                    <div class="panel-body text-muted">No URL list yet. Use “Refresh now”, or run <code>php spark automation:seo inventory</code>.</div>
                <?php else: ?>
                <table class="table table-condensed" style="margin-bottom:0">
                    <thead><tr><th>Type</th><th class="text-right">URLs</th><th class="text-right">In both</th>
                        <th class="text-right" title="Published in the database but missing from the sitemap">Not in sitemap</th>
                        <th class="text-right" title="Listed in the sitemap without a published database row (main pages are normal here)">Only in sitemap</th></tr></thead>
                    <tbody>
                    <?php foreach ($sum['by_type'] as $t => $n): ?>
                        <tr><td><?= esc($labels[$t] ?? $t) ?></td><td class="text-right"><?= $fmt($n['total']) ?></td><td class="text-right"><?= $fmt($n['both']) ?></td>
                            <td class="text-right <?= $n['db_only'] && $t !== 'home' ? 'text-danger' : '' ?>"><?= $fmt($n['db_only']) ?></td>
                            <td class="text-right <?= $n['sitemap_only'] && in_array($t, ['course', 'area', 'news'], true) ? 'text-danger' : '' ?>"><?= $fmt($n['sitemap_only']) ?></td></tr>
                    <?php endforeach ?>
                    <tr><th>All</th><th class="text-right"><?= $fmt($tot['total']) ?></th><th class="text-right"><?= $fmt($tot['both']) ?></th>
                        <th class="text-right"><?= $fmt($tot['db_only']) ?></th><th class="text-right"><?= $fmt($tot['sitemap_only']) ?></th></tr>
                    </tbody>
                </table>
                <div class="panel-body small text-muted">
                    No longer published or listed (“gone”): <?= $fmt($sum['gone']) ?>.
                    <?php if ($okRun && isset($okRun['stats']['sitemap'])): $m = $okRun['stats']['sitemap']; ?>
                        Sitemap at the last refresh: <?= $fmt($m['files']) ?> file(s), <?= $fmt($m['urls']) ?> URLs, <?= $fmt($m['duplicates']) ?> listed twice,
                        <?= $fmt($m['foreign_host']) ?> on another host.
                    <?php endif ?>
                </div>
                <?php endif ?>
            </div>

            <?php foreach (['db_only' => 'Published but not in the sitemap', 'sitemap_only' => 'In the sitemap but not published (courses, areas, news)', 'gone' => 'Recently gone'] as $g => $title): ?>
                <?php if ($examples[$g]): ?>
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><?= esc($title) ?></strong> <span class="small text-muted">newest <?= count($examples[$g]) ?></span></div>
                    <table class="table table-condensed small" style="margin-bottom:0">
                        <?php foreach ($examples[$g] as $u): ?>
                            <tr><td style="width:70px"><?= esc($labels[$u['url_type']] ?? $u['url_type']) ?></td>
                                <td><?php if ($g !== 'gone'): ?><a href="<?= esc(rtrim($origin, '/') . $u['path']) ?>" target="_blank" rel="noopener"><?= esc($u['path']) ?></a><?php else: ?><?= esc($u['path']) ?><?php endif ?></td>
                                <td class="text-muted" style="width:150px"><?= esc($g === 'gone' ? 'gone ' . $u['gone_at'] : 'since ' . $u['first_seen_at']) ?></td></tr>
                        <?php endforeach ?>
                    </table>
                </div>
                <?php endif ?>
            <?php endforeach ?>
        </div>

        <div class="col-md-4">
            <div class="panel panel-<?= $counts['P0'] ? 'danger' : ($counts['P1'] ? 'warning' : 'default') ?>">
                <div class="panel-heading"><strong>Open issues</strong> <a class="small" href="<?= site_url('admin/automation/seo/issues') ?>">all</a></div>
                <div class="panel-body">
                    <?php foreach (['P0' => 'danger', 'P1' => 'warning', 'P2' => 'info', 'P3' => 'default'] as $sev => $cls): ?>
                        <span class="label label-<?= $cls ?>" style="font-size:13px;margin-right:6px"><?= $sev ?> <?= (int) $counts[$sev] ?></span>
                    <?php endforeach ?>
                    <p class="small text-muted" style="margin-top:8px">P0 = visibility at risk now · P1 = fix this week · P2 = plan · P3 = minor</p>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Technical check</strong></div>
                <div class="panel-body">
                    <p class="small">Loads every main page and training area, and the least recently checked course pages, one per second; checks status,
                        redirects, canonical, titles, descriptions, headings, structured data and internal links; then robots.txt, the sitemap and the www redirect.
                        Read-only.</p>
                    <p class="small">Nightly check: <strong><?= $crawlNightly ? 'on' : 'off' ?></strong> (Settings → SEO).</p>
                    <?php if ($crawling): $st = json_decode((string) $crawling['state'], true) ?: []; ?>
                        <p class="text-info">Running since <?= esc($crawling['started_at']) ?> UTC: <?= esc($st['phase'] ?? '') ?>,
                            <?= (int) ($st['pages_done'] ?? 0) ?>/<?= (int) ($st['pages_total'] ?? 0) ?> pages.</p>
                    <?php elseif ($can('auto_seo_geo.manage') && ! $why): ?>
                        <?= form_open('admin/automation/seo/crawl') ?><button class="btn btn-primary btn-sm" type="submit">Check now</button><?= form_close() ?>
                    <?php endif ?>
                    <?php if ($crawls): ?>
                    <table class="table table-condensed small" style="margin:10px 0 0">
                        <?php foreach ($crawls as $r): $s = $r['stats']; ?>
                            <tr class="<?= $r['status'] === 'failed' ? 'danger' : '' ?>"><td>#<?= (int) $r['id'] ?></td><td><?= esc(substr((string) $r['started_at'], 0, 16)) ?></td>
                                <td><?= esc($r['status']) ?><?php if ($r['status'] === 'ok'): ?> · <?= (int) ($s['pages'] ?? 0) ?> pages · <?= (int) ($s['new_issues'] ?? 0) ?> new · <?= (int) ($s['closed_issues'] ?? 0) ?> fixed<?php endif ?>
                                    <?php if ($r['error']): ?><br><span class="text-danger"><?= esc($r['error']) ?></span><?php endif ?></td></tr>
                        <?php endforeach ?>
                    </table>
                    <?php endif ?>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Refresh</strong></div>
                <div class="panel-body">
                    <p class="small">Reads the sitemap at <code><?= esc($origin) ?>/sitemap.xml</code> and the site’s published courses, areas and news.
                        Changes nothing on the website.</p>
                    <p class="small">Nightly refresh: <strong><?= $nightly ? 'on' : 'off' ?></strong> (Settings → SEO).</p>
                    <?php if ($pending): ?>
                        <p class="text-info">A refresh is waiting or running.</p>
                    <?php elseif ($can('auto_seo_geo.manage') && ! $why): ?>
                        <?= form_open('admin/automation/seo/refresh') ?>
                            <button class="btn btn-primary btn-sm" type="submit">Refresh now</button>
                        <?= form_close() ?>
                    <?php endif ?>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-heading"><strong>Recent refreshes</strong> <span class="small text-muted">UTC</span></div>
                <?php if (! $sum['runs']): ?>
                    <div class="panel-body text-muted small">None yet.</div>
                <?php else: ?>
                <table class="table table-condensed small" style="margin-bottom:0">
                    <?php foreach ($sum['runs'] as $r): ?>
                        <tr class="<?= $r['status'] === 'failed' ? 'danger' : '' ?>"><td>#<?= (int) $r['id'] ?></td><td><?= esc($r['started_at']) ?></td>
                            <td><?= esc($r['status']) ?><?= $r['status'] === 'ok' ? ' · ' . $fmt($r['stats']['total'] ?? 0) . ' URLs · +' . $fmt($r['stats']['new'] ?? 0) . ' / −' . $fmt($r['stats']['gone'] ?? 0) : '' ?>
                                <?php if ($r['error']): ?><br><span class="text-danger"><?= esc($r['error']) ?></span><?php endif ?></td>
                            <td class="text-muted"><?= esc($r['trigger_by']) ?></td></tr>
                    <?php endforeach ?>
                </table>
                <?php endif ?>
            </div>
        </div>
    </div>
</div>
