<?php

namespace Datacrest\Automation\Modules\AutoSeo\Crawl;

use DOMDocument;
use DOMXPath;

/**
 * Extracts the SEO facts of one HTML page. Pure function of the HTML (no network); tolerant of broken markup.
 * Link targets are returned as paths on the brand's hosts (other hosts are only counted).
 */
final class PageParser
{
    /**
     * @param string       $pageUrl absolute URL of the page (to resolve relative links)
     * @param list<string> $hosts   the brand's hosts (apex + origin); www counts as internal so links to it are seen
     *
     * @return array<string, mixed>
     */
    public static function parse(string $html, string $pageUrl, array $hosts): array
    {
        $f = ['lang' => null, 'title' => null, 'titles' => 0, 'canonicals' => [], 'robots' => [], 'descriptions' => [], 'h1' => [],
            'hreflang' => [], 'jsonld_types' => [], 'jsonld_invalid' => 0, 'og_url' => null, 'links' => [], 'links_external' => 0,
            'img' => 0, 'img_no_alt' => 0];
        if (trim($html) === '') {
            return $f;
        }
        $doc  = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $x = new DOMXPath($doc);

        $f['lang'] = ($h = $x->query('//html')->item(0)) ? ($h->getAttribute('lang') ?: null) : null;
        $titles     = $x->query('//head/title|//title');
        $f['titles'] = $titles->length;
        $f['title']  = $titles->length ? self::clean($titles->item(0)->textContent) : null;
        foreach ($x->query('//link[@rel]') as $l) {
            $rel = strtolower(trim($l->getAttribute('rel')));
            if ($rel === 'canonical') {
                $f['canonicals'][] = trim($l->getAttribute('href'));
            } elseif ($rel === 'alternate' && $l->getAttribute('hreflang') !== '') {
                $f['hreflang'][] = [strtolower(trim($l->getAttribute('hreflang'))), trim($l->getAttribute('href'))];
            }
        }
        foreach ($x->query('//meta') as $m) {
            $n = strtolower($m->getAttribute('name') ?: $m->getAttribute('property'));
            $c = $m->getAttribute('content');
            match ($n) {
                'robots', 'googlebot' => $f['robots'][] = strtolower(trim($c)),
                'description'         => $f['descriptions'][] = self::clean($c),
                'og:url'              => $f['og_url'] = trim($c),
                default               => null,
            };
        }
        foreach ($x->query('//h1') as $h1) {
            $f['h1'][] = mb_substr(self::clean($h1->textContent), 0, 300);
        }
        foreach ($x->query('//script[@type="application/ld+json"]') as $s) {
            $j = json_decode(trim($s->textContent), true);
            if (! is_array($j)) {
                $f['jsonld_invalid']++;
                continue;
            }
            foreach (array_is_list($j) ? $j : ($j['@graph'] ?? [$j]) as $item) {
                if (is_array($item) && isset($item['@type'])) {
                    foreach ((array) $item['@type'] as $t) {
                        $f['jsonld_types'][] = (string) $t;
                    }
                }
            }
        }
        $f['jsonld_types'] = array_values(array_unique($f['jsonld_types']));

        $all = [...$hosts, ...array_map(static fn ($h) => 'www.' . $h, $hosts)];
        foreach ($x->query('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '' || $href[0] === '#' || preg_match('/^(mailto|tel|javascript|whatsapp|sms|data):/i', $href)) {
                continue;
            }
            $abs  = self::resolve($pageUrl, $href);
            $host = strtolower((string) parse_url($abs, PHP_URL_HOST));
            if ($host === '' || ! in_array($host, $all, true)) {
                $f['links_external']++;
                continue;
            }
            $p = (parse_url($abs, PHP_URL_PATH) ?: '/');
            $q = parse_url($abs, PHP_URL_QUERY);
            $key = (str_starts_with($host, 'www.') ? '//' . $host : '') . $p . ($q ? '?' . $q : '');
            $f['links'][$key] = true;
        }
        $f['links'] = array_keys($f['links']);
        foreach ($x->query('//img') as $img) {
            $f['img']++;
            if (trim($img->getAttribute('alt')) === '' && ! $img->hasAttribute('role')) {
                $f['img_no_alt']++;
            }
        }

        return $f;
    }

    /** Resolves a link against the page URL (enough for real-world hrefs: absolute, protocol-relative, root-relative, relative). */
    public static function resolve(string $base, string $href): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($href, '//')) {
            return ($b['scheme'] ?? 'https') . ':' . $href;
        }
        if ($href[0] === '/') {
            return $origin . $href;
        }
        if ($href[0] === '?') {
            return $origin . ($b['path'] ?? '/') . $href;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');

        return $origin . $dir . $href;
    }

    private static function clean(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s));
    }
}
