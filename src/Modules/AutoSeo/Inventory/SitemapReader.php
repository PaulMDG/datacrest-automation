<?php

namespace Datacrest\Automation\Modules\AutoSeo\Inventory;

use Closure;
use Datacrest\Automation\Foundation\Ai\Http\HttpTransport;
use RuntimeException;

/**
 * Reads the site's own sitemap (an index with child files, or a single urlset) over HTTP and returns every listed path.
 *
 * Polite and bounded: one request at a time with a short pause, at most MAX_FILES child files, no redirects followed,
 * only <loc> entries on the brand's own host are kept (others are counted). Child files are fetched from the same
 * origin as the index, so a staging copy reads its own files even if their <loc> names the live host.
 */
final class SitemapReader
{
    public const MAX_FILES = 60;
    public const TIMEOUT   = 60;
    public const UA        = 'DatacrestSEO/1.0 (site owner URL inventory)';

    /** @param Closure(int): void|null $pause sleeps between requests (milliseconds); null in tests */
    public function __construct(private readonly HttpTransport $http, private readonly ?Closure $pause = null)
    {
    }

    /**
     * @param string       $origin e.g. https://skillsforafrica.org (no trailing slash)
     * @param list<string> $hosts  hosts accepted in <loc> (apex, plus the origin host when different)
     *
     * @return array{paths: array<string, ?string>, files: int, locs: int, duplicates: int, foreign: int}
     *               paths = path => lastmod (Y-m-d) or null
     *
     * @throws RuntimeException when the sitemap (or one of its files) cannot be read: a partial list would wrongly
     *                          show thousands of URLs as "not in the sitemap", so the whole run fails instead
     */
    public function read(string $origin, array $hosts, string $path = '/sitemap.xml'): array
    {
        $out  = ['paths' => [], 'files' => 0, 'locs' => 0, 'duplicates' => 0, 'foreign' => 0];
        $root = $this->fetch($origin . $path);
        if ($root->getName() === 'sitemapindex') {
            $children = [];
            foreach ($root->children() as $sm) {
                $children[] = (string) $sm->loc;
            }
            if (count($children) > self::MAX_FILES) {
                throw new RuntimeException('The sitemap index lists ' . count($children) . ' files (limit ' . self::MAX_FILES . ').');
            }
            foreach ($children as $loc) {
                $p = $this->pathOf($loc, $hosts);
                if ($p === null) {
                    $out['foreign']++;
                    continue;
                }
                $this->collect($this->fetch($origin . $p), $hosts, $out);
            }
        } elseif ($root->getName() === 'urlset') {
            $this->collect($root, $hosts, $out);
        } else {
            throw new RuntimeException('Not a sitemap (root element <' . $root->getName() . '>).');
        }

        return $out;
    }

    /** Path of an absolute URL on one of $hosts (query kept), or null for another host. */
    public static function pathOf(string $url, array $hosts): ?string
    {
        $u = parse_url(trim($url));
        if (! is_array($u) || ! isset($u['host']) || ! in_array(strtolower($u['host']), $hosts, true)) {
            return null;
        }
        $p = ($u['path'] ?? '') === '' ? '/' : $u['path'];

        return $p . (isset($u['query']) ? '?' . $u['query'] : '');
    }

    private function collect(\SimpleXMLElement $set, array $hosts, array &$out): void
    {
        if ($set->getName() !== 'urlset') {
            throw new RuntimeException('A sitemap file is not a <urlset>.');
        }
        $out['files']++;
        foreach ($set->children() as $u) {
            $out['locs']++;
            $p = self::pathOf((string) $u->loc, $hosts);
            if ($p === null) {
                $out['foreign']++;
                continue;
            }
            if (array_key_exists($p, $out['paths'])) {
                $out['duplicates']++;
                continue;
            }
            $lm               = substr(trim((string) $u->lastmod), 0, 10);
            $out['paths'][$p] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $lm) ? $lm : null;
        }
    }

    private function fetch(string $url): \SimpleXMLElement
    {
        if ($this->pause && $this->fetched++ > 0) {
            ($this->pause)(300);
        }
        $r = $this->http->request('GET', $url, ['User-Agent: ' . self::UA, 'Accept: application/xml'], null, self::TIMEOUT);
        if ($r->status !== 200) {
            throw new RuntimeException('Could not read ' . parse_url($url, PHP_URL_PATH) . ': ' . ($r->status ?: ($r->transportError ?? 'no response')) . '.');
        }
        $prev = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($r->body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        if ($xml === false) {
            throw new RuntimeException('Could not parse ' . parse_url($url, PHP_URL_PATH) . ' as XML.');
        }

        return $xml;
    }

    private int $fetched = 0;
}
