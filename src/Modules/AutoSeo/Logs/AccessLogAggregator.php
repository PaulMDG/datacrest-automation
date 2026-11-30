<?php

namespace Datacrest\Automation\Modules\AutoSeo\Logs;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Modules\AutoSeo\Crawl\IssueStore;
use Datacrest\Automation\Foundation\Support\Tx;
use RuntimeException;

/**
 * Daily crawler statistics from the web server's access log (Apache "combined" format, plain or .gz).
 * Counts only: hits per day × bot × status class × URL type into seo_crawler_daily. No IP addresses, user agents or
 * full URLs are stored. Bots are recognised by user agent (as in the audit; not verified by DNS).
 * Re-running a day replaces that day's rows.
 */
final class AccessLogAggregator
{
    /** name => user-agent pattern, checked in order (first match wins) */
    public const BOTS = [
        'Googlebot' => 'Googlebot', 'Bingbot' => 'bingbot', 'OAI-SearchBot' => 'OAI-SearchBot', 'ChatGPT-User' => 'ChatGPT-User',
        'GPTBot' => 'GPTBot', 'PerplexityBot' => 'PerplexityBot', 'Perplexity-User' => 'Perplexity-User', 'ClaudeBot' => 'ClaudeBot',
        'Claude-SearchBot' => 'Claude-SearchBot', 'Claude-User' => 'Claude-User', 'Applebot' => 'Applebot', 'YandexBot' => 'YandexBot',
        'DuckDuckBot' => 'DuckDuckBot', 'Amazonbot' => 'Amazonbot', 'AhrefsBot' => 'AhrefsBot', 'SemrushBot' => 'SemrushBot',
        'meta-externalagent' => 'meta-externalagent', 'Bytespider' => 'Bytespider',
    ];
    /** Search crawlers whose error rate raises an issue. */
    public const WATCHED = ['Googlebot', 'Bingbot', 'OAI-SearchBot'];

    private const LINE = '#^\S+ \S+ \S+ \[(\d{2})/(\w{3})/(\d{4}):[^\]]+\] "\S+ (\S+)[^"]*" (\d{3}) \S+ "[^"]*" "([^"]*)"#';

    public function __construct(private readonly BaseConnection $db, private readonly string $brandCode, private readonly ?IssueStore $issues = null)
    {
    }

    /** URL type of a request path (coarser than the inventory: also redirects, apply pages, tracking, files). */
    public static function urlType(string $path): string
    {
        $p = strtok($path, '?') ?: '/';

        return match (true) {
            $p === '/'                                        => 'home',
            str_starts_with($p, '/course/')                   => 'course',
            str_starts_with($p, '/category/')                 => 'area',
            str_starts_with($p, '/news/')                     => 'news',
            (bool) preg_match('#^/[a-z]{2}/(course|category)/#', $p) => 'cc_prefixed',
            str_starts_with($p, '/default/')                  => 'default',
            (bool) preg_match('#^/(applyonline|applycourse|[a-z]{2}/apply)#', $p) => 'apply',
            str_starts_with($p, '/analytics/')                => 'analytics',
            in_array($p, ['/robots.txt', '/sitemap.xml', '/llms.txt'], true) || str_starts_with($p, '/sitemap-') => 'robots_sitemap',
            (bool) preg_match('#^/(assets|public|uploads|faculties)/|\.(css|js|png|jpe?g|webp|gif|svg|ico|woff2?)$#i', $p) => 'asset',
            default                                           => 'page',
        };
    }

    /**
     * @param string $day Y-m-d (the server's local date in the log lines)
     *
     * @return array{lines: int, matched: int, bots: array<string, int>, rows: int}
     */
    public function aggregate(string $file, string $day): array
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            throw new RuntimeException('Day must be YYYY-MM-DD.');
        }
        if (! is_readable($file)) {
            throw new RuntimeException('Cannot read the access log ' . basename($file) . ' (the worker user needs read access).');
        }
        $want = date('d/M/Y', strtotime($day . ' 12:00:00'));
        $fh   = str_ends_with($file, '.gz') ? gzopen($file, 'rb') : fopen($file, 'rb');
        if (! $fh) {
            throw new RuntimeException('Cannot open the access log.');
        }
        $counts = [];
        $lines = $matched = 0;
        $read   = str_ends_with($file, '.gz') ? 'gzgets' : 'fgets';
        while (($line = $read($fh, 16384)) !== false) {
            $lines++;
            if (! str_contains($line, $want)) {
                continue;
            }
            $bot = null;
            foreach (self::BOTS as $name => $needle) {
                if (stripos($line, $needle) !== false) {
                    $bot = $name;
                    break;
                }
            }
            if ($bot === null || ! preg_match(self::LINE, $line, $m) || stripos($m[6], self::BOTS[$bot]) === false) {
                continue;
            }
            $matched++;
            $k = $bot . '|' . $m[5][0] . 'xx|' . self::urlType($m[4]);
            $counts[$k] = ($counts[$k] ?? 0) + 1;
        }
        str_ends_with($file, '.gz') ? gzclose($fh) : fclose($fh);

        Tx::begin($this->db);
        try {
        $this->db->table('seo_crawler_daily')->where(['brand_code' => $this->brandCode, 'day' => $day])->delete();
        $rows = [];
        foreach ($counts as $k => $n) {
            [$bot, $sc, $type] = explode('|', $k);
            $rows[] = ['brand_code' => $this->brandCode, 'day' => $day, 'bot' => $bot, 'status_class' => $sc, 'url_type' => $type, 'hits' => $n];
        }
        foreach (array_chunk($rows, 500) as $c) {
            $this->db->table('seo_crawler_daily')->insertBatch($c);
        }
            Tx::commit($this->db);
        } catch (\Throwable $e) {
            Tx::rollback($this->db);

            throw $e;
        }

        $bots = [];
        foreach ($rows as $r) {
            $bots[$r['bot']] = ($bots[$r['bot']] ?? 0) + $r['hits'];
        }
        arsort($bots);
        $this->checkErrors($day);

        return ['lines' => $lines, 'matched' => $matched, 'bots' => $bots, 'rows' => count($rows)];
    }

    /** Opens bot_errors for a watched crawler with > 5% server errors (and at least 100 hits) that day; closes it otherwise. */
    private function checkErrors(string $day): void
    {
        if (! $this->issues) {
            return;
        }
        $found = [];
        foreach ($this->db->query("SELECT bot, SUM(hits) AS total, SUM(IF(status_class = '5xx', hits, 0)) AS err FROM seo_crawler_daily
                WHERE brand_code = ? AND day = ? GROUP BY bot", [$this->brandCode, $day])->getResultArray() as $r) {
            if (in_array($r['bot'], self::WATCHED, true) && (int) $r['total'] >= 100 && $r['err'] / $r['total'] > 0.05) {
                $this->issues->report('bot_errors', null, ['bot' => $r['bot'], 'day' => $day, 'hits' => (int) $r['total'], 'errors_5xx' => (int) $r['err']], 'bot:' . $r['bot']);
                $found[] = IssueStore::fingerprint('bot_errors', null, 'bot:' . $r['bot']);
            }
        }
        $this->issues->closeScope(['bot_errors'], $found);
    }

    /** Daily totals per bot for the last $days days (for the admin page). */
    public function summary(int $days = 14): array
    {
        $rows = $this->db->query('SELECT day, bot, status_class, url_type, SUM(hits) AS hits FROM seo_crawler_daily
            WHERE brand_code = ? AND day >= DATE_SUB((SELECT MAX(day) FROM seo_crawler_daily WHERE brand_code = ?), INTERVAL ? DAY)
            GROUP BY day, bot, status_class, url_type', [$this->brandCode, $this->brandCode, $days - 1])->getResultArray();
        $out = [];
        foreach ($rows as $r) {
            $b = &$out[$r['day']][$r['bot']];
            $b ??= ['hits' => 0, 'status' => [], 'types' => []];
            $b['hits'] += (int) $r['hits'];
            $b['status'][$r['status_class']] = ($b['status'][$r['status_class']] ?? 0) + (int) $r['hits'];
            $b['types'][$r['url_type']] = ($b['types'][$r['url_type']] ?? 0) + (int) $r['hits'];
            unset($b);
        }
        krsort($out);

        return $out;
    }
}
