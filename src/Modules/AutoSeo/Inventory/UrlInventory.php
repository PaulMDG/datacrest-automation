<?php

namespace Datacrest\Automation\Modules\AutoSeo\Inventory;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Tx;
use Datacrest\Automation\Foundation\Support\Util;
use RuntimeException;
use Throwable;

/**
 * The URL inventory (milestone S1): every public URL of the brand, from two sources compared side by side.
 *  - the site's own tables (read-only): published course slugs, active training areas, published news, and the home page;
 *  - the site's sitemap, read over HTTP.
 * Each URL is upserted into seo_urls with in_db / in_sitemap flags; URLs in neither source any more become "gone".
 *
 * Read-only towards the site. Writes only seo_urls and seo_crawl_runs. One run per brand at a time (MySQL named lock).
 */
final class UrlInventory
{
    public const BATCH = 500;
    public const TYPES = ['home', 'page', 'area', 'course', 'news'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly SitemapReader $reader,
        private readonly string $origin,
        private readonly array $hosts,
    ) {
    }

    /** URL type from the path pattern (the same patterns the sites' routes and sitemaps use). */
    public static function classify(string $path): string
    {
        return match (true) {
            $path === '/'                      => 'home',
            str_starts_with($path, '/course/')   => 'course',
            str_starts_with($path, '/category/') => 'area',
            str_starts_with($path, '/news/')     => 'news',
            default                            => 'page',
        };
    }

    /**
     * What the database says should be public: path => [type, ref_id].
     *
     * @return array<string, array{0: string, 1: ?int}>
     */
    public function expected(): array
    {
        $out = ['/' => ['home', null]];
        foreach ($this->db->query("SELECT slug, MIN(courseID) AS id FROM courses WHERE status = 1 AND slug <> '' GROUP BY slug")->getResultArray() as $r) {
            $out['/course/' . $r['slug']] = ['course', (int) $r['id']];
        }
        if ($this->db->fieldExists('slug', 'faculties') && $this->db->fieldExists('facultyStatus', 'faculties')) {
            foreach ($this->db->query("SELECT facultyID AS id, slug FROM faculties WHERE facultyStatus = 1 AND slug <> ''")->getResultArray() as $r) {
                $out['/category/' . $r['slug']] = ['area', (int) $r['id']];
            }
        }
        if ($this->db->tableExists('news', false)) {
            $idCol = $this->db->fieldExists('newsID', 'news') ? 'newsID' : ($this->db->fieldExists('id', 'news') ? 'id' : null);
            $rows  = $this->db->query('SELECT ' . ($idCol ? "{$idCol} AS id, " : 'NULL AS id, ') . "slug FROM news WHERE status = 1 AND slug <> ''")->getResultArray();
            foreach ($rows as $r) {
                $out['/news/' . $r['slug']] = ['news', $r['id'] === null ? null : (int) $r['id']];
            }
        }

        return $out;
    }

    /**
     * Runs the inventory. With $dryRun nothing is written; the counts are returned only.
     *
     * @return array{run_id: ?int, stats: array<string, mixed>}
     */
    public function run(string $trigger, bool $dryRun = false): array
    {
        $lock = 'dc_seo_inventory_' . $this->brandCode;
        if ((int) ($this->db->query('SELECT GET_LOCK(?, 0) AS l', [$lock])->getRow()->l ?? 0) !== 1) {
            throw new RuntimeException('A URL inventory is already running for this brand.');
        }
        $runId = null;
        $t0    = microtime(true);
        try {
            if (! $dryRun) {
                $this->db->table('seo_crawl_runs')->insert(['brand_code' => $this->brandCode, 'kind' => 'inventory', 'status' => 'running',
                    'trigger_by' => mb_substr($trigger, 0, 32), 'started_at' => $this->clock->sql()]);
                $runId = (int) $this->db->insertID();
            }
            try {
                $sitemap  = $this->reader->read($this->origin, $this->hosts);
                $expected = $this->expected();
                $stats    = $this->compare($expected, $sitemap);
                if (! $dryRun) {
                    $stats += $this->write($runId, $expected, $sitemap['paths']);
                }
                $stats['seconds'] = round(microtime(true) - $t0, 1);
                if (! $dryRun) {
                    $this->db->table('seo_crawl_runs')->where('id', $runId)
                        ->update(['status' => 'ok', 'stats' => Util::json($stats), 'finished_at' => $this->clock->sql()]);
                }
            } catch (Throwable $e) {
                if ($runId !== null) {
                    $this->db->table('seo_crawl_runs')->where('id', $runId)
                        ->update(['status' => 'failed', 'error' => mb_substr(Util::safeError($e, 900), 0, 1000), 'finished_at' => $this->clock->sql()]);
                }

                throw $e;
            }
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }

        return ['run_id' => $runId, 'stats' => $stats];
    }

    /** Counts that do not need the database written (also used for --dry-run). */
    private function compare(array $expected, array $sitemap): array
    {
        $paths = $sitemap['paths'];
        $s     = ['sitemap' => ['files' => $sitemap['files'], 'locs' => $sitemap['locs'], 'urls' => count($paths),
            'duplicates' => $sitemap['duplicates'], 'foreign_host' => $sitemap['foreign']], 'by_type' => []];
        foreach (self::TYPES as $t) {
            $s['by_type'][$t] = ['both' => 0, 'db_only' => 0, 'sitemap_only' => 0];
        }
        foreach ($expected as $p => [$type]) {
            $s['by_type'][$type][array_key_exists($p, $paths) ? 'both' : 'db_only']++;
        }
        foreach ($paths as $p => $_) {
            if (! array_key_exists($p, $expected)) {
                $s['by_type'][self::classify($p)]['sitemap_only']++;
            }
        }
        $s['total'] = count($expected + $paths);

        return $s;
    }

    /** Upserts every URL, then marks URLs not seen in this run as gone. */
    private function write(int $runId, array $expected, array $paths): array
    {
        $now    = $this->clock->sql();
        $before = (int) $this->db->table('seo_urls')->where('brand_code', $this->brandCode)->countAllResults();
        $rows   = [];
        // array_key_exists, not isset: a sitemap entry without <lastmod> has the value null.
        foreach ($expected + $paths as $p => $_) {
            $p = (string) $p;
            [$type, $ref] = $expected[$p] ?? [self::classify($p), null];
            $rows[] = [$this->brandCode, sha1($p), mb_substr($p, 0, 1024), $type, $ref, array_key_exists($p, $paths) ? 1 : 0, array_key_exists($p, $expected) ? 1 : 0,
                $paths[$p] ?? null, $runId, $now, $now];
        }
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            Tx::begin($this->db);
            try {
                $this->db->query(
                    'INSERT INTO seo_urls (brand_code, path_hash, path, url_type, ref_id, in_sitemap, in_db, sitemap_lastmod, last_run_id, first_seen_at, last_seen_at)
                     VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?)')) . '
                     ON DUPLICATE KEY UPDATE url_type = VALUES(url_type), ref_id = VALUES(ref_id), in_sitemap = VALUES(in_sitemap), in_db = VALUES(in_db),
                        sitemap_lastmod = VALUES(sitemap_lastmod), last_run_id = VALUES(last_run_id), last_seen_at = VALUES(last_seen_at),
                        status = \'active\', gone_at = NULL',
                    array_merge(...$chunk)
                );
                Tx::commit($this->db);
            } catch (Throwable $e) {
                Tx::rollback($this->db);

                throw $e;
            }
        }
        $after = (int) $this->db->table('seo_urls')->where('brand_code', $this->brandCode)->countAllResults();
        $this->db->query("UPDATE seo_urls SET status = 'gone', gone_at = ?, in_sitemap = 0, in_db = 0
            WHERE brand_code = ? AND status = 'active' AND last_run_id <> ?", [$now, $this->brandCode, $runId]);
        $gone = $this->db->affectedRows();

        return ['new' => $after - $before, 'gone' => $gone];
    }

    /** Figures for the admin overview: active URLs by type and source, plus the latest runs. */
    public function summary(): array
    {
        $byType = [];
        foreach (self::TYPES as $t) {
            $byType[$t] = ['both' => 0, 'db_only' => 0, 'sitemap_only' => 0, 'total' => 0];
        }
        foreach ($this->db->query("SELECT url_type, in_db, in_sitemap, COUNT(*) AS n FROM seo_urls WHERE brand_code = ? AND status = 'active'
                GROUP BY url_type, in_db, in_sitemap", [$this->brandCode])->getResultArray() as $r) {
            $k = (int) $r['in_db'] && (int) $r['in_sitemap'] ? 'both' : ((int) $r['in_db'] ? 'db_only' : 'sitemap_only');
            $t = $r['url_type'];
            $byType[$t] ??= ['both' => 0, 'db_only' => 0, 'sitemap_only' => 0, 'total' => 0];
            $byType[$t][$k] += (int) $r['n'];
            $byType[$t]['total'] += (int) $r['n'];
        }
        $runs = $this->db->table('seo_crawl_runs')->where(['brand_code' => $this->brandCode, 'kind' => 'inventory'])
            ->orderBy('id', 'DESC')->limit(10)->get()->getResultArray();
        foreach ($runs as &$r) {
            $r['stats'] = json_decode((string) $r['stats'], true) ?: [];
        }

        return ['by_type' => $byType, 'runs' => $runs,
            'gone' => (int) $this->db->table('seo_urls')->where(['brand_code' => $this->brandCode, 'status' => 'gone'])->countAllResults()];
    }

    /**
     * Example URLs for one gap, newest first.
     *
     * @param 'db_only'|'sitemap_only'|'gone' $gap
     */
    public function examples(string $gap, int $limit = 25): array
    {
        $q = $this->db->table('seo_urls')->select('path, url_type, ref_id, first_seen_at, last_seen_at, gone_at')->where('brand_code', $this->brandCode);
        match ($gap) {
            'db_only'      => $q->where(['status' => 'active', 'in_db' => 1, 'in_sitemap' => 0]),
            'sitemap_only' => $q->where(['status' => 'active', 'in_db' => 0, 'in_sitemap' => 1])->whereIn('url_type', ['course', 'area', 'news']),
            'gone'         => $q->where('status', 'gone'),
        };

        return $q->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray();
    }
}
