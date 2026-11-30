<?php

namespace Datacrest\Automation\Modules\AutoSeo\Crawl;

/**
 * Deterministic checks of one fetched page (no AI). Severity: P0 = visibility at risk now, P1 = fix this week,
 * P2 = plan, P3 = minor. Each rule has a plain-language label and a hint for the admin page.
 */
final class PageRules
{
    /** rule => [severity, label, what to do] */
    public const RULES = [
        // page level
        'status_5xx'            => ['P0', 'Page returns a server error', 'Check the error log for this page.'],
        'status_404'            => ['P1', 'Published page returns 404/410', 'The page is published (or in the sitemap) but does not load: fix the route or unpublish it.'],
        'status_other'          => ['P1', 'Page returns an unexpected status', 'Expected 200.'],
        'fetch_failed'          => ['P1', 'Page could not be fetched', 'Timeout or connection error.'],
        'redirects'             => ['P1', 'Listed URL redirects', 'Published or sitemap URLs should load directly (200); list the final address instead.'],
        'noindex'               => ['P0', 'Published page tells search engines not to index it', 'Remove noindex from this page.'],
        'canonical_missing'     => ['P1', 'No canonical tag', 'Every public page should name its own canonical address.'],
        'canonical_multiple'    => ['P1', 'More than one canonical tag', 'Keep one.'],
        'canonical_host'        => ['P0', 'Canonical points to another host (e.g. www)', 'The canonical must use the main address without www.'],
        'canonical_other'       => ['P2', 'Canonical points to a different page', 'Fine for intended duplicates; otherwise make it self-referencing.'],
        'lang_invalid'          => ['P1', 'Invalid html lang', 'Use a valid code such as "en" or "en-ke".'],
        'title_missing'         => ['P1', 'No title', 'Add a page title.'],
        'title_long'            => ['P3', 'Title longer than 65 characters', 'Search engines cut it off.'],
        'description_missing'   => ['P2', 'No meta description', 'Add a description of 70–160 characters.'],
        'description_long'      => ['P3', 'Meta description longer than 165 characters', 'Shorten it.'],
        'description_multiple'  => ['P2', 'More than one meta description', 'Keep one.'],
        'h1_missing'            => ['P2', 'No H1 heading', 'Add one main heading.'],
        'h1_multiple'           => ['P3', 'More than one H1', 'Keep one main heading.'],
        'jsonld_invalid'        => ['P1', 'Broken structured data (JSON-LD)', 'A JSON-LD block does not parse; search engines ignore it.'],
        'course_jsonld_missing' => ['P2', 'Course page without Course structured data', 'The course template should output Course JSON-LD.'],
        'hreflang_invalid'      => ['P2', 'Invalid hreflang code or target', 'Use valid language/region codes and absolute URLs on the main host.'],
        'og_url_host'           => ['P2', 'og:url on another host', 'Share links should use the main address.'],
        'slow'                  => ['P3', 'Slow first byte (over 1.5 s)', 'Check caching for this page type.'],
        // links and site level (evaluated by CrawlService / SiteChecks)
        'link_broken'           => ['P0', 'Internal links to a page that does not exist', 'Fix the link in the template or menu that produces it.'],
        'link_redirect'         => ['P2', 'Internal links that redirect', 'Link straight to the final address.'],
        'link_www'              => ['P2', 'Internal links to the www address', 'Link to the main address.'],
        'sitemap_unreadable'    => ['P0', 'Sitemap cannot be read', 'Search engines cannot read it either.'],
        'sitemap_missing_urls'  => ['P1', 'Published pages missing from the sitemap', 'The sitemap should list every published course, area and news page.'],
        'sitemap_extra_urls'    => ['P2', 'Sitemap lists unpublished pages', 'Remove unpublished courses from the sitemap.'],
        'sitemap_duplicates'    => ['P2', 'Sitemap lists URLs twice', 'List each URL once.'],
        'robots_unreadable'     => ['P1', 'robots.txt cannot be read', 'It should return 200.'],
        'robots_blocks_all'     => ['P0', 'robots.txt blocks all crawling', 'Remove "Disallow: /" for all user agents.'],
        'robots_no_sitemap'     => ['P3', 'robots.txt does not name the sitemap', 'Add a Sitemap: line.'],
        'www_not_redirected'    => ['P0', 'The www address does not redirect to the main address', 'Add a 301 from www to the main host.'],
        'title_duplicate'       => ['P2', 'Same title on several pages', 'Each page should have its own title.'],
        'bot_errors'            => ['P1', 'Search engine crawler gets many errors', 'Over 5% of a search crawler\'s requests got 5xx yesterday.'],
    ];

    public static function severity(string $rule): string
    {
        return self::RULES[$rule][0] ?? 'P3';
    }

    /**
     * @param array{path: string, url_type: string, in_db: int|string, in_sitemap: int|string} $url
     * @param array{status: int, final_path: ?string, redirects: int, ttfb_ms: int, error: ?string} $fetch
     * @param array<string, mixed>|null $facts PageParser::parse() of the final 200 page, or null
     * @param string $domain apex host, e.g. skillsforafrica.org
     * @param string $originHost host the crawl ran against (the domain on live, 127.0.0.1 on staging)
     *
     * @return list<array{0: string, 1: array<string, mixed>}> [rule, evidence]
     */
    public static function check(array $url, array $fetch, ?array $facts, string $domain, string $originHost): array
    {
        $out = [];
        $st  = $fetch['status'];
        if ($st === 0) {
            return [['fetch_failed', ['error' => mb_substr((string) $fetch['error'], 0, 200)]]];
        }
        if ($fetch['redirects'] > 0) {
            $out[] = ['redirects', ['to' => $fetch['final_path'], 'hops' => $fetch['redirects'], 'final_status' => $st]];
        }
        if ($st >= 500) {
            return [...$out, ['status_5xx', ['status' => $st]]];
        }
        if (in_array($st, [404, 410], true)) {
            return [...$out, ['status_404', ['status' => $st]]];
        }
        if ($st !== 200) {
            return [...$out, ['status_other', ['status' => $st]]];
        }
        if ($facts === null) {
            return $out;
        }

        $hosts = array_unique([$domain, $originHost]);
        if (array_filter($facts['robots'], static fn ($r) => str_contains($r, 'noindex'))) {
            $out[] = ['noindex', ['robots' => $facts['robots']]];
        }
        $canon = $facts['canonicals'];
        if (! $canon) {
            $out[] = ['canonical_missing', []];
        } else {
            if (count(array_unique($canon)) > 1) {
                $out[] = ['canonical_multiple', ['canonicals' => array_slice($canon, 0, 3)]];
            }
            $ch = strtolower((string) parse_url($canon[0], PHP_URL_HOST));
            $cp = parse_url($canon[0], PHP_URL_PATH) ?: '/';
            if ($ch !== '' && ! in_array($ch, $hosts, true)) {
                $out[] = ['canonical_host', ['canonical' => $canon[0]]];
            } elseif ($cp !== ($fetch['final_path'] ?? $url['path']) && rtrim($cp, '/') !== rtrim((string) ($fetch['final_path'] ?? $url['path']), '/')) {
                $out[] = ['canonical_other', ['canonical' => $canon[0]]];
            }
        }
        if ($facts['lang'] !== null && ! preg_match('/^[a-z]{2,3}(-[a-z]{2}|-[0-9]{3})?$/i', $facts['lang'])) {
            $out[] = ['lang_invalid', ['lang' => mb_substr($facts['lang'], 0, 40)]];
        }
        $t = (string) $facts['title'];
        if ($t === '') {
            $out[] = ['title_missing', []];
        } elseif (mb_strlen($t) > 65) {
            $out[] = ['title_long', ['length' => mb_strlen($t), 'title' => mb_substr($t, 0, 120)]];
        }
        $d = $facts['descriptions'];
        if (! $d || trim((string) $d[0]) === '') {
            $out[] = ['description_missing', []];
        } else {
            if (count($d) > 1) {
                $out[] = ['description_multiple', ['count' => count($d)]];
            }
            if (mb_strlen($d[0]) > 165) {
                $out[] = ['description_long', ['length' => mb_strlen($d[0])]];
            }
        }
        if (! $facts['h1']) {
            $out[] = ['h1_missing', []];
        } elseif (count($facts['h1']) > 1) {
            $out[] = ['h1_multiple', ['h1' => array_slice($facts['h1'], 0, 3)]];
        }
        if ($facts['jsonld_invalid'] > 0) {
            $out[] = ['jsonld_invalid', ['blocks' => $facts['jsonld_invalid']]];
        }
        if ($url['url_type'] === 'course' && ! in_array('Course', $facts['jsonld_types'], true)) {
            $out[] = ['course_jsonld_missing', ['types' => $facts['jsonld_types']]];
        }
        foreach ($facts['hreflang'] as [$code, $href]) {
            $hh = strtolower((string) parse_url($href, PHP_URL_HOST));
            if (! preg_match('/^(x-default|[a-z]{2,3}(-[a-z]{2}|-[0-9]{3})?)$/', $code) || $hh === '' || ! in_array($hh, $hosts, true)) {
                $out[] = ['hreflang_invalid', ['hreflang' => $code, 'href' => mb_substr($href, 0, 200)]];
                break;
            }
        }
        if ($facts['og_url']) {
            $oh = strtolower((string) parse_url($facts['og_url'], PHP_URL_HOST));
            if ($oh !== '' && ! in_array($oh, $hosts, true)) {
                $out[] = ['og_url_host', ['og_url' => mb_substr($facts['og_url'], 0, 200)]];
            }
        }
        if ($fetch['ttfb_ms'] > 1500) {
            $out[] = ['slow', ['ttfb_ms' => $fetch['ttfb_ms']]];
        }

        return $out;
    }
}
