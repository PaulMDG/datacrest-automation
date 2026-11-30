<?php

namespace Datacrest\Automation\Modules\AutoSeo\Crawl;

use Closure;
use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Notify\Notifier;
use Datacrest\Automation\Foundation\Settings\SettingsRepository;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoSeo\Inventory\UrlInventory;
use Throwable;

/**
 * The nightly technical check (milestone S2), run in short resumable steps so it fits the existing worker:
 *   1. refresh the URL list (S1 inventory) unless it is fresh;
 *   2. pages: every main page, area and news page, plus N courses (least recently checked first) — fetch, parse, rules,
 *      snapshot on change, issues opened/refreshed/closed per page;
 *   3. links: internal link targets that are not known published URLs are fetched once (catches menus that point to 404s);
 *   4. site: robots.txt, www redirect, sitemap completeness, duplicate titles, link issues; then alerts for new P0 issues.
 *
 * Polite: one request at a time, a pause between requests (default 1 s), honest user agent, no redirects followed
 * outside the brand's hosts. Read-only towards the website.
 */
final class CrawlService
{
    public const SITE_RULES = ['link_broken', 'link_redirect', 'link_www', 'sitemap_unreadable', 'sitemap_missing_urls', 'sitemap_extra_urls',
        'sitemap_duplicates', 'robots_unreadable', 'robots_blocks_all', 'robots_no_sitemap', 'www_not_redirected', 'title_duplicate'];
    public const MAX_LINKS_TRACKED = 3000;
    public const SKIP_LINKS = '#\.(css|js|png|jpe?g|gif|webp|svg|ico|pdf|docx?|xlsx?|zip|woff2?)(\?|$)|^/(admin|analytics|applyonline|applycourse|cdn-cgi|[a-z]{2}/apply)(/|$|\?)#i';
    public const MAX_TEMPLATE_PAGES = 400;

    /** @param Closure(int): void $sleep milliseconds */
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly SettingsRepository $settings,
        private readonly UrlInventory $inventory,
        private readonly IssueStore $issues,
        private readonly PageClient $client,
        private readonly ?Notifier $notifier,
        private readonly string $origin,
        private readonly string $domain,
        private readonly Closure $sleep,
        private readonly string $brandName = '',
    ) {
    }

    /** The running crawl of this brand, if any. */
    public function running(): ?array
    {
        return $this->db->table('seo_crawl_runs')->where(['brand_code' => $this->brandCode, 'kind' => 'crawl', 'status' => 'running'])
            ->orderBy('id', 'DESC')->get()->getRowArray() ?: null;
    }

    /** Starts a crawl (or returns the running one). A crawl stuck for 6 hours is marked failed first. */
    public function start(string $trigger): int
    {
        if ($r = $this->running()) {
            if (strtotime($r['started_at'] . ' UTC') > $this->clock->now()->getTimestamp() - 6 * 3600) {
                return (int) $r['id'];
            }
            $this->db->table('seo_crawl_runs')->where('id', $r['id'])->update(['status' => 'failed', 'error' => 'abandoned after 6 hours', 'finished_at' => $this->clock->sql()]);
        }
        $this->db->table('seo_crawl_runs')->insert(['brand_code' => $this->brandCode, 'kind' => 'crawl', 'status' => 'running',
            'trigger_by' => mb_substr($trigger, 0, 32), 'started_at' => $this->clock->sql(),
            'state' => Util::json(['phase' => 'inventory', 'trigger' => $trigger])]);

        return (int) $this->db->insertID();
    }

    /**
     * Works on the run for at most $seconds. Returns true when the run is finished (ok or failed).
     */
    public function step(int $runId, int $seconds = 40): bool
    {
        $run = $this->db->table('seo_crawl_runs')->where(['id' => $runId, 'brand_code' => $this->brandCode])->get()->getRowArray();
        if (! $run || $run['status'] !== 'running') {
            return true;
        }
        $state    = json_decode((string) $run['state'], true) ?: ['phase' => 'inventory'];
        $deadline = microtime(true) + $seconds;
        try {
            do { // at least one unit of work per step (one page, one link, or one phase change)
                match ($state['phase']) {
                    'inventory' => $this->phaseInventory($state),
                    'pages'     => $this->phasePage($state, $runId),
                    'links'     => $this->phaseLink($state),
                    'site'      => $this->phaseSite($state, $runId),
                };
                $this->save($runId, $state);
            } while (microtime(true) < $deadline && $state['phase'] !== 'done');
        } catch (Throwable $e) {
            $this->db->table('seo_crawl_runs')->where('id', $runId)->update(['status' => 'failed', 'state' => Util::json($state),
                'error' => mb_substr(Util::safeError($e, 900), 0, 1000), 'finished_at' => $this->clock->sql()]);

            throw $e;
        }

        return $state['phase'] === 'done';
    }

    // --- phases -------------------------------------------------------------------------------------------------------

    private function phaseInventory(array &$state): void
    {
        $last = $this->db->table('seo_crawl_runs')->where(['brand_code' => $this->brandCode, 'kind' => 'inventory'])->orderBy('id', 'DESC')->get()->getRowArray();
        $fresh = $last && $last['status'] === 'ok' && strtotime($last['started_at'] . ' UTC') > $this->clock->now()->getTimestamp() - 6 * 3600;
        if (! $fresh) {
            try {
                $this->inventory->run('crawl');
            } catch (Throwable $e) {
                $state['inventory_error'] = mb_substr($e->getMessage(), 0, 300); // reported as sitemap_unreadable in the site phase
            }
        }
        $limit = max(0, (int) $this->settings->get('auto_seo_geo.crawl.courses_per_run', 200));
        $tpl   = array_map('intval', array_column($this->db->query("SELECT id FROM seo_urls WHERE brand_code = ? AND status = 'active'
            AND url_type IN ('home', 'page', 'area', 'news') ORDER BY FIELD(url_type, 'home', 'page', 'area', 'news'), id LIMIT " . self::MAX_TEMPLATE_PAGES,
            [$this->brandCode])->getResultArray(), 'id'));
        $courses = $limit ? array_map('intval', array_column($this->db->query("SELECT id FROM seo_urls WHERE brand_code = ? AND status = 'active'
            AND url_type = 'course' ORDER BY last_crawled_at IS NOT NULL, last_crawled_at, id LIMIT {$limit}", [$this->brandCode])->getResultArray(), 'id')) : [];
        $state += ['queue' => [...$tpl, ...$courses], 'pages_total' => count($tpl) + count($courses), 'pages_done' => 0, 'requests' => 0,
            'by_status' => [], 'snapshots' => 0, 'links' => [], 'links_known_bad' => [], 'www_links' => [], 'titles' => [],
            'link_from' => [], 'link_queue' => [], 'link_results' => [], 'new_issues' => [], 'ttfb' => []];
        $state['phase'] = 'pages';
    }

    private function phasePage(array &$state, int $runId): void
    {
        $id = array_shift($state['queue']);
        if ($id === null) {
            $max = max(0, (int) $this->settings->get('auto_seo_geo.crawl.link_checks', 300));
            arsort($state['links']);
            $state['link_queue'] = array_slice(array_keys($state['links']), 0, $max);
            $state['phase']      = 'links';

            return;
        }
        $url = $this->db->table('seo_urls')->where(['id' => $id, 'brand_code' => $this->brandCode])->get()->getRowArray();
        if (! $url || $url['status'] !== 'active') {
            return;
        }
        $fetch = $this->fetchFollowing($url['path'], $state);
        $facts = null;
        if ($fetch['status'] === 200 && str_contains(strtolower($fetch['content_type'] ?? 'text/html'), 'html')) {
            $facts = PageParser::parse($fetch['body'], $this->origin . ($fetch['final_path'] ?? $url['path']), array_unique([$this->domain, $this->originHost()]));
        }
        $state['pages_done']++;
        $state['by_status'][(string) $fetch['status']] = ($state['by_status'][(string) $fetch['status']] ?? 0) + 1;
        if ($fetch['ttfb_ms'] > 0) {
            $state['ttfb'][$url['url_type']][] = $fetch['ttfb_ms'];
            $state['ttfb'][$url['url_type']] = array_slice($state['ttfb'][$url['url_type']], -500);
        }

        // Rules → issues for this URL (open / refresh, then close the ones not found any more).
        $found = PageRules::check($url, $fetch, $facts, $this->domain, $this->originHost());
        $rules = [];
        foreach ($found as [$rule, $ev]) {
            $rules[] = $rule;
            if ($this->issues->report($rule, (int) $url['id'], $ev) && in_array(PageRules::severity($rule), ['P0', 'P1'], true)) {
                $state['new_issues'][] = [$rule, $url['path']];
            }
        }
        $state['closed'] = ($state['closed'] ?? 0) + $this->issues->closeForUrl((int) $url['id'], $rules);

        // Snapshot only when something changed.
        $snap = $this->snapshotRow($url, $fetch, $facts, $runId);
        $prev = $url['last_snapshot_id'] ? $this->db->table('seo_page_snapshots')->select('content_hash')->where('id', $url['last_snapshot_id'])->get()->getRow('content_hash') : null;
        $snapId = $url['last_snapshot_id'];
        if ($prev !== $snap['content_hash']) {
            $this->db->table('seo_page_snapshots')->insert($snap);
            $snapId = (int) $this->db->insertID();
            $state['snapshots']++;
        }
        $this->db->table('seo_urls')->where('id', $url['id'])->update(['last_crawled_at' => $this->clock->sql(), 'last_status' => $fetch['status'], 'last_snapshot_id' => $snapId]);

        if ($facts) {
            $this->collectLinks($facts['links'], $url['path'], $state);
            if ($facts['title']) {
                $k = substr(sha1(mb_strtolower($facts['title'])), 0, 16);
                $state['titles'][$k] ??= ['t' => mb_substr($facts['title'], 0, 150), 'n' => 0, 'paths' => []];
                $state['titles'][$k]['n']++;
                if (count($state['titles'][$k]['paths']) < 5) {
                    $state['titles'][$k]['paths'][] = $url['path'];
                }
            }
        }
    }

    private function phaseLink(array &$state): void
    {
        $path = array_shift($state['link_queue']);
        if ($path === null) {
            $state['phase'] = 'site';

            return;
        }
        $this->pause($state);
        $r = $this->get($this->origin . $path, $state);
        $state['link_results'][$path] = ['status' => $r->status, 'location' => isset($r->headers['location']) ? mb_substr($r->headers['location'], 0, 300) : null];
    }

    private function phaseSite(array &$state, int $runId): void
    {
        $fps = [];
        $rep = function (string $rule, array $ev, string $scope) use (&$fps, &$state): void {
            $fps[] = IssueStore::fingerprint($rule, null, $scope);
            if ($this->issues->report($rule, null, $ev, $scope) && in_array(PageRules::severity($rule), ['P0', 'P1'], true)) {
                $state['new_issues'][] = [$rule, $scope];
            }
        };

        // Links found on crawled pages
        $broken = $redirect = [];
        foreach ($state['link_results'] as $path => $res) {
            $l = $state['links'][$path] ?? 0;
            $from = $state['link_from'][$path] ?? [];
            if (in_array($res['status'], [404, 410], true) || $res['status'] >= 500 || $res['status'] === 0) {
                $broken[$path] = ['status' => $res['status'], 'links' => $l, 'from' => $from];
            } elseif ($res['status'] >= 300 && $res['status'] < 400) {
                $redirect[$path] = ['to' => $res['location'], 'links' => $l, 'from' => $from];
            }
        }
        foreach ($state['links_known_bad'] as $path => $info) {
            $broken[$path] ??= $info;
        }
        uasort($broken, static fn ($a, $b) => $b['links'] <=> $a['links']);
        foreach (array_slice($broken, 0, 200, true) as $path => $info) {
            $rep('link_broken', ['target' => $path] + $info, 'link:' . $path);
        }
        if ($redirect) {
            uasort($redirect, static fn ($a, $b) => $b['links'] <=> $a['links']);
            $rep('link_redirect', ['targets' => count($redirect), 'links' => array_sum(array_column($redirect, 'links')),
                'examples' => array_slice($redirect, 0, 20, true)], 'site');
        }
        if ($state['www_links']) {
            arsort($state['www_links']);
            $rep('link_www', ['targets' => count($state['www_links']), 'examples' => array_slice($state['www_links'], 0, 20, true)], 'site');
        }

        // Sitemap (from the inventory)
        $inv = $this->db->table('seo_crawl_runs')->where(['brand_code' => $this->brandCode, 'kind' => 'inventory'])->orderBy('id', 'DESC')->get()->getRowArray();
        if (! empty($state['inventory_error']) || ($inv && $inv['status'] === 'failed')) {
            $rep('sitemap_unreadable', ['error' => $state['inventory_error'] ?? $inv['error']], 'site');
        } elseif ($inv) {
            $s       = json_decode((string) $inv['stats'], true) ?: [];
            $missing = $extra = [];
            foreach (['course', 'area', 'news'] as $t) {
                if ($n = (int) ($s['by_type'][$t]['db_only'] ?? 0)) {
                    $missing[$t] = $n;
                }
                if ($n = (int) ($s['by_type'][$t]['sitemap_only'] ?? 0)) {
                    $extra[$t] = $n;
                }
            }
            if ($missing) {
                $rep('sitemap_missing_urls', ['by_type' => $missing, 'examples' => array_column($this->inventory->examples('db_only', 10), 'path')], 'site');
            }
            if ($extra) {
                $rep('sitemap_extra_urls', ['by_type' => $extra, 'examples' => array_column($this->inventory->examples('sitemap_only', 10), 'path')], 'site');
            }
            if ($d = (int) ($s['sitemap']['duplicates'] ?? 0)) {
                $rep('sitemap_duplicates', ['duplicates' => $d], 'site');
            }
        }

        // robots.txt
        $this->pause($state);
        $r = $this->client->get($this->origin . '/robots.txt');
        $state['requests']++;
        if ($r->status !== 200) {
            $rep('robots_unreadable', ['status' => $r->status], 'site');
        } else {
            [$blocksAll, $hasSitemap] = self::robots($r->body);
            if ($blocksAll) {
                $rep('robots_blocks_all', [], 'site');
            }
            if (! $hasSitemap) {
                $rep('robots_no_sitemap', [], 'site');
            }
        }

        // www → apex (only meaningful when crawling the real domain)
        if ($this->originHost() === $this->domain) {
            $this->pause($state);
            $w = $this->client->get('https://www.' . $this->domain . '/');
            $state['requests']++;
            $to = strtolower((string) parse_url($w->headers['location'] ?? '', PHP_URL_HOST));
            if (! in_array($w->status, [301, 308], true) || $to !== $this->domain) {
                $rep('www_not_redirected', ['status' => $w->status, 'location' => $w->headers['location'] ?? null], 'site');
            }
        }

        // Duplicate titles among the pages checked in this run
        $dups = array_filter($state['titles'], static fn ($t) => $t['n'] > 1);
        uasort($dups, static fn ($a, $b) => $b['n'] <=> $a['n']);
        foreach (array_slice($dups, 0, 50, true) as $k => $t) {
            $rep('title_duplicate', ['title' => $t['t'], 'pages' => $t['n'], 'examples' => $t['paths']], 'title:' . $k);
        }

        $closed = $this->issues->closeScope(self::SITE_RULES, $fps);
        $this->finish($runId, $state, $closed);
        $state['phase'] = 'done';
    }

    // --- helpers ------------------------------------------------------------------------------------------------------

    /** GET with up to 5 redirects, staying on the brand's hosts. */
    private function fetchFollowing(string $path, array &$state): array
    {
        $hops = 0;
        $url  = $this->origin . $path;
        $host = $this->originHost();
        while (true) {
            $this->pause($state);
            $r   = $this->get($url, $state);
            $loc = $r->headers['location'] ?? null;
            if ($r->status >= 300 && $r->status < 400 && $loc && $hops < 5) {
                $next = PageParser::resolve($url, $loc);
                $nh   = strtolower((string) parse_url($next, PHP_URL_HOST));
                if (in_array($nh, [$host, $this->domain, 'www.' . $this->domain], true)) {
                    $hops++;
                    $url = $next;
                    continue;
                }
            }
            $final = (parse_url($url, PHP_URL_PATH) ?: '/') . (($q = parse_url($url, PHP_URL_QUERY)) ? '?' . $q : '');

            return ['status' => $r->status, 'redirects' => $hops, 'final_path' => $final, 'ttfb_ms' => $r->ttfbMs, 'error' => $r->error,
                'body' => $r->body, 'content_type' => $r->headers['content-type'] ?? null, 'bytes' => strlen($r->body)];
        }
    }

    /** One request; a server error or connection failure is retried once after 2 s, so a momentary blip (e.g. a PHP reload) is not reported. */
    private function get(string $url, array &$state): PageResponse
    {
        $r = $this->client->get($url);
        $state['requests']++;
        if ($r->status === 0 || $r->status >= 500) {
            ($this->sleep)(2000);
            $r = $this->client->get($url);
            $state['requests']++;
            $state['retries'] = ($state['retries'] ?? 0) + 1;
        }

        return $r;
    }

    /** Internal links: known published URLs are fine (or known bad), unknown targets are queued for one check. */
    private function collectLinks(array $links, string $from, array &$state): void
    {
        $paths = [];
        foreach ($links as $l) {
            if (str_starts_with($l, '//www.')) {
                $p = substr($l, strpos($l, '/', 2) ?: strlen($l)) ?: '/';
                $state['www_links'][$p] = ($state['www_links'][$p] ?? 0) + 1;
                continue;
            }
            if (preg_match(self::SKIP_LINKS, $l)) {
                continue; // files, staff pages, tracking, Cloudflare's /cdn-cgi/ helpers (e-mail protection) and per-date application forms are not SEO pages
            }
            $paths[$l] = sha1($l);
        }
        if (! $paths) {
            return;
        }
        $known = [];
        foreach (array_chunk(array_values($paths), 500) as $chunk) {
            foreach ($this->db->table('seo_urls')->select('path_hash, status, last_status')->where('brand_code', $this->brandCode)
                ->whereIn('path_hash', $chunk)->get()->getResultArray() as $k) {
                $known[$k['path_hash']] = $k;
            }
        }
        foreach ($paths as $p => $h) {
            $k = $known[$h] ?? null;
            if ($k && $k['status'] === 'active') {
                $ls = $k['last_status'] === null ? null : (int) $k['last_status'];
                if ($ls !== null && ($ls === 404 || $ls === 410 || $ls >= 500)) {
                    $state['links_known_bad'][$p] ??= ['status' => $ls, 'links' => 0, 'from' => []];
                    $state['links_known_bad'][$p]['links']++;
                }
                continue;
            }
            if (! isset($state['links'][$p]) && count($state['links']) >= self::MAX_LINKS_TRACKED) {
                continue;
            }
            $state['links'][$p] = ($state['links'][$p] ?? 0) + 1;
            $state['link_from'][$p] ??= [];
            if (count($state['link_from'][$p]) < 3 && ! in_array($from, $state['link_from'][$p], true)) {
                $state['link_from'][$p][] = $from;
            }
        }
    }

    /** @return array{0: bool, 1: bool} [blocks everything for "*", names a sitemap] */
    public static function robots(string $txt): array
    {
        $inStar = false;
        $prevWasAgent = false;
        $blocks = false;
        $sitemap = false;
        foreach (preg_split('/\r?\n/', $txt) as $line) {
            $line = trim(preg_replace('/#.*/', '', $line));
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode(':', $line, 2));
            $k = strtolower($k);
            if ($k === 'sitemap') {
                $sitemap = true;
            } elseif ($k === 'user-agent') {
                $inStar       = $prevWasAgent ? ($inStar || $v === '*') : $v === '*';
                $prevWasAgent = true;
                continue;
            } elseif ($k === 'disallow' && $inStar && $v === '/') {
                $blocks = true;
            }
            $prevWasAgent = false;
        }

        return [$blocks, $sitemap];
    }

    private function snapshotRow(array $url, array $fetch, ?array $facts, int $runId): array
    {
        $f   = $facts ?? [];
        $row = [
            'brand_code'       => $this->brandCode,
            'url_id'           => (int) $url['id'],
            'run_id'           => $runId,
            'fetched_at'       => $this->clock->sql(),
            'http_status'      => $fetch['status'],
            'final_path'       => $fetch['redirects'] ? mb_substr((string) $fetch['final_path'], 0, 1024) : null,
            'redirects'        => $fetch['redirects'],
            'canonical'        => isset($f['canonicals'][0]) ? mb_substr($f['canonicals'][0], 0, 1024) : null,
            'robots'           => $f ? mb_substr(implode(', ', $f['robots']), 0, 255) ?: null : null,
            'title'            => isset($f['title']) ? mb_substr((string) $f['title'], 0, 512) : null,
            'description_hash' => isset($f['descriptions'][0]) ? sha1($f['descriptions'][0]) : null,
            'description_len'  => isset($f['descriptions'][0]) ? mb_strlen($f['descriptions'][0]) : null,
            'h1'               => isset($f['h1'][0]) ? mb_substr($f['h1'][0], 0, 512) : null,
            'h1_count'         => $f ? min(127, count($f['h1'])) : null,
            'jsonld_types'     => $f ? Util::json($f['jsonld_types']) : null,
            'hreflang_count'   => $f ? count($f['hreflang']) : null,
            'links_internal'   => $f ? min(32767, count($f['links'])) : null,
            'links_external'   => $f ? min(32767, $f['links_external']) : null,
            'bytes'            => $fetch['bytes'] ?? null,
            'ttfb_ms'          => $fetch['ttfb_ms'] ?: null,
        ];
        // What counts as "changed": everything except timing, size and the run.
        $row['content_hash'] = sha1(Util::json(array_diff_key($row, array_flip(['run_id', 'fetched_at', 'ttfb_ms', 'bytes']))));

        return $row;
    }

    private function finish(int $runId, array $state, int $closed): void
    {
        $med = [];
        foreach ($state['ttfb'] as $t => $list) {
            sort($list);
            $med[$t] = $list ? $list[intdiv(count($list), 2)] : null;
        }
        $stats = ['pages' => $state['pages_done'], 'requests' => $state['requests'], 'by_status' => $state['by_status'], 'snapshots' => $state['snapshots'],
            'links_checked' => count($state['link_results']), 'new_issues' => count($state['new_issues']), 'closed_issues' => $closed + ($state['closed'] ?? 0),
            'ttfb_median_ms' => $med, 'open' => $this->issues->counts()];
        $this->db->table('seo_crawl_runs')->where('id', $runId)->update(['status' => 'ok', 'stats' => Util::json($stats),
            'state' => null, 'finished_at' => $this->clock->sql()]);

        $p0 = array_filter($state['new_issues'], static fn ($i) => PageRules::severity($i[0]) === 'P0');
        if ($p0 && $this->notifier) {
            $lines = [];
            foreach (array_slice($p0, 0, 15) as [$rule, $where]) {
                $lines[] = '- ' . PageRules::RULES[$rule][1] . ': ' . $where;
            }
            $this->notifier->notify('seo.p0', 'SEO: ' . count($p0) . ' new urgent problem(s) on ' . ($this->brandName ?: $this->brandCode),
                "The nightly SEO check found new urgent problems:\n" . implode("\n", $lines)
                . (count($p0) > 15 ? "\n… and " . (count($p0) - 15) . ' more.' : '') . "\n\nDetails: /admin/automation/seo/issues");
        }
    }

    private function pause(array &$state): void
    {
        if ($state['requests'] > 0) {
            ($this->sleep)(max(200, (int) $this->settings->get('auto_seo_geo.crawl.delay_ms', 1000)));
        }
    }

    private function originHost(): string
    {
        return strtolower((string) parse_url($this->origin, PHP_URL_HOST));
    }

    private function save(int $runId, array $state): void
    {
        if ($state['phase'] === 'done') {
            return;
        }
        $this->db->table('seo_crawl_runs')->where('id', $runId)->update(['state' => Util::json($state)]);
    }

    /** Latest crawl runs for the admin page. */
    public function runs(int $limit = 10): array
    {
        $rows = $this->db->table('seo_crawl_runs')->select('id, kind, status, trigger_by, stats, error, started_at, finished_at')
            ->where('brand_code', $this->brandCode)->where('kind', 'crawl')->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray();
        foreach ($rows as &$r) {
            $r['stats'] = json_decode((string) $r['stats'], true) ?: [];
        }

        return $rows;
    }
}
