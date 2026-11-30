<?php

namespace Datacrest\Automation\Tests\AutoSeo;

use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Crawl\CrawlService;
use Datacrest\Automation\Modules\AutoSeo\Crawl\IssueStore;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageClient;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageParser;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageResponse;
use Datacrest\Automation\Modules\AutoSeo\Crawl\PageRules;
use Datacrest\Automation\Modules\AutoSeo\Logs\AccessLogAggregator;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\FakeTransport;

/** Scripted website: path => response (or callable). Anything else is a 404. */
final class FakeSite implements PageClient
{
    /** @var array<string, PageResponse|callable> */
    public array $pages = [];

    /** @var list<string> */
    public array $requests = [];

    public function get(string $url): PageResponse
    {
        $this->requests[] = $url;
        $u = parse_url($url);
        $key = ($u['host'] === 'www.skillsforafrica.org' ? '//www' : '') . ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        $p = $this->pages[$key] ?? new PageResponse(404, '<html><title>Not found</title></html>', ['content-type' => 'text/html']);

        return is_callable($p) ? $p() : $p;
    }

    public static function html(string $title, string $path, string $extra = '', string $body = ''): PageResponse
    {
        return new PageResponse(200, '<!doctype html><html lang="en-ke"><head><title>' . $title . '</title>'
            . '<link rel="canonical" href="https://skillsforafrica.org' . $path . '"><meta name="description" content="A description of ' . $title . ' that is long enough.">'
            . $extra . '</head><body><h1>' . $title . '</h1>' . $body . '</body></html>', ['content-type' => 'text/html; charset=UTF-8'], 120);
    }
}

/** Phase Two milestone S2: parser, rules, issues lifecycle, resumable crawl, link checks, site checks, alerts, log statistics. */
final class MonitorTest extends AutomationTestCase
{
    private FakeTransport $http;
    private FakeSite $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeTransport();
        $this->site = new FakeSite();
        $this->dropSite();
        $this->db->query('CREATE TABLE courses (courseID INT PRIMARY KEY, slug VARCHAR(250), status INT)');
        $this->db->query('CREATE TABLE faculties (facultyID INT PRIMARY KEY, slug VARCHAR(250), facultyStatus INT)');
        $this->db->query("INSERT INTO courses VALUES (1,'good',1),(2,'broken',1)");
        $this->db->query("INSERT INTO faculties VALUES (10,'monitoring',1)");
        $this->c->brands()->syncFromConfig('sheet123');
        $this->c->registry()->register('AUTO_SEO_GEO');
        $this->c->entitlements()->setEnabled('AUTO_SEO_GEO', true, Actor::cli());
        $this->c->settings()->set('auto_seo_geo.enabled', true, Actor::cli());
        $this->c->settings()->set('notify.recipients', ['ops@example.org'], Actor::cli());
    }

    protected function tearDown(): void
    {
        $this->dropSite();
        parent::tearDown();
    }

    private function dropSite(): void
    {
        foreach (['courses', 'faculties'] as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }

    private function s(): AutoSeoServices
    {
        return AutoSeoServices::for($this->c, $this->http, $this->site);
    }

    private function sitemap(): void
    {
        $h = 'https://skillsforafrica.org';
        $x = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach (['/', '/course/good', '/course/broken', '/category/monitoring'] as $p) {
            $x .= "<url><loc>{$h}{$p}</loc></url>";
        }
        $this->http->push(200, $x . '</urlset>');
    }

    /** A site with: a good course, a course that errors, an area page whose menu links to /default/about (404), a country-prefixed link and a www link. */
    private function buildSite(bool $fixed = false): void
    {
        $course = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Course","name":"Good"}</script>';
        $this->site->pages = [
            '/'                   => FakeSite::html('Home', '/', '', '<a href="/course/good">Good</a><a href="/category/monitoring">Area</a>'),
            '/course/good'        => FakeSite::html('Good course', '/course/good', $course, '<a href="/">Home</a><a href="https://facebook.com/x">fb</a>'),
            '/course/broken'      => $fixed ? FakeSite::html('Broken course fixed', '/course/broken', $course) : new PageResponse(500, 'oops'),
            '/category/monitoring' => FakeSite::html('Monitoring', '/category/monitoring', '',
                $fixed ? '<a href="/about-us">About</a>' : '<a href="/default/about-us">About</a><a href="/ke/course/good">Good</a><a href="https://www.skillsforafrica.org/contact-us">C</a><a href="/about-us">About</a>'),
            '/about-us'           => FakeSite::html('About', '/about-us'),
            '/ke/course/good'     => new PageResponse(301, '', ['location' => 'https://skillsforafrica.org/course/good']),
            '/robots.txt'         => new PageResponse(200, "User-agent: *\nDisallow: /admin/\nSitemap: https://skillsforafrica.org/sitemap.xml\n"),
            '//www/'              => new PageResponse(301, '', ['location' => 'https://skillsforafrica.org/']),
        ];
    }

    private function crawl(int $stepSeconds = 30): array
    {
        $cr  = $this->s()->crawler();
        $run = $cr->start('cli');
        $steps = 0;
        while (! $cr->step($run, $stepSeconds)) {
            $steps++;
            $this->assertLessThan(500, $steps, 'crawl does not finish');
        }

        return ['run' => $run, 'steps' => $steps + 1, 'stats' => $cr->runs(1)[0]['stats']];
    }

    private function open(string $rule): array
    {
        return $this->s()->issues()->list($rule);
    }

    public function testParserExtractsFacts(): void
    {
        $html = '<html lang="en-default"><head><title> A  title </title><link rel="canonical" href="https://www.skillsforafrica.org/x">'
            . '<link rel="alternate" hreflang="en-ke" href="https://skillsforafrica.org/x"><meta name="robots" content="NOINDEX">'
            . '<meta property="og:url" content="https://skillsforafrica.org/x"><script type="application/ld+json">{"@graph":[{"@type":"Course"},{"@type":["Organization"]}]}</script>'
            . '<script type="application/ld+json">{broken</script></head><body><h1>One</h1><h1>Two</h1>'
            . '<a href="/y">y</a><a href="z?a=1">z</a><a href="//www.skillsforafrica.org/w">w</a><a href="mailto:a@b.c">m</a><a href="https://other.org">o</a><a href="#top">t</a>'
            . '<img src="a.png"><img src="b.png" alt="B"></body></html>';
        $f = PageParser::parse($html, 'https://skillsforafrica.org/course/x', ['skillsforafrica.org']);
        $this->assertSame('en-default', $f['lang']);
        $this->assertSame('A title', $f['title']);
        $this->assertSame(['https://www.skillsforafrica.org/x'], $f['canonicals']);
        $this->assertSame(['noindex'], $f['robots']);
        $this->assertSame(['One', 'Two'], $f['h1']);
        $this->assertSame(['Course', 'Organization'], $f['jsonld_types']);
        $this->assertSame(1, $f['jsonld_invalid']);
        $this->assertSame(['/y', '/course/z?a=1', '//www.skillsforafrica.org/w'], $f['links']);
        $this->assertSame(1, $f['links_external']);
        $this->assertSame([2, 1], [$f['img'], $f['img_no_alt']]);
    }

    public function testRulesFlagWhatTheAuditFound(): void
    {
        $f = PageParser::parse('<html lang="en-default"><head><link rel="canonical" href="https://www.skillsforafrica.org/course/x"><meta name="robots" content="noindex">'
            . '<script type="application/ld+json">{x</script></head><body></body></html>', 'https://skillsforafrica.org/course/x', ['skillsforafrica.org']);
        $url   = ['path' => '/course/x', 'url_type' => 'course', 'in_db' => 1, 'in_sitemap' => 1];
        $fetch = ['status' => 200, 'final_path' => '/course/x', 'redirects' => 0, 'ttfb_ms' => 2000, 'error' => null];
        $rules = array_column(PageRules::check($url, $fetch, $f, 'skillsforafrica.org', 'skillsforafrica.org'), 0);
        sort($rules);
        $this->assertSame(['canonical_host', 'course_jsonld_missing', 'description_missing', 'h1_missing', 'jsonld_invalid', 'lang_invalid', 'noindex', 'slow', 'title_missing'], $rules);

        $this->assertSame([['fetch_failed', ['error' => 'timeout']]], PageRules::check($url, ['status' => 0, 'error' => 'timeout', 'redirects' => 0] + $fetch, null, 'skillsforafrica.org', 'skillsforafrica.org'));
        $r = PageRules::check($url, ['status' => 404, 'redirects' => 1, 'final_path' => '/course/y'] + $fetch, null, 'skillsforafrica.org', 'skillsforafrica.org');
        $this->assertSame(['redirects', 'status_404'], array_column($r, 0));
        foreach (array_keys(PageRules::RULES) as $rule) {
            $this->assertMatchesRegularExpression('/^P[0-3]$/', PageRules::severity($rule));
        }
    }

    public function testRobotsParsing(): void
    {
        $this->assertSame([false, true], CrawlService::robots("User-agent: *\nDisallow: /admin/\nSitemap: https://x/sitemap.xml"));
        $this->assertSame([true, false], CrawlService::robots("User-agent: Googlebot\nDisallow:\n\nUser-agent: *\nDisallow: /"));
        $this->assertSame([false, false], CrawlService::robots("User-agent: AhrefsBot\nDisallow: /\n# Sitemap: commented out"));
        $this->assertSame([true, false], CrawlService::robots("User-agent: AhrefsBot\nUser-agent: *\nDisallow: /"), 'grouped agents');
    }

    public function testIssueLifecycle(): void
    {
        $is = $this->s()->issues();
        $this->assertTrue($is->report('title_missing', 5, []), 'new');
        $this->assertFalse($is->report('title_missing', 5, []), 'seen again');
        $this->assertSame(1, $is->closeForUrl(5, []));
        $this->assertTrue($is->report('title_missing', 5, []), 'reopened');
        $row = $this->db->table('seo_issues')->get()->getRowArray();
        $this->assertSame(['open', '1', 'P1'], [$row['status'], $row['occurrences'], $row['severity']]);
        $this->assertTrue($is->setStatus((int) $row['id'], 'ignored'));
        $this->assertFalse($is->report('title_missing', 5, []));
        $this->assertSame('ignored', $this->db->table('seo_issues')->get()->getRow('status'), 'ignored stays ignored');
        $this->assertSame(0, $is->closeForUrl(5, []), 'ignored issues are not closed');
        $this->assertFalse($is->setStatus((int) $row['id'], 'closed'), 'people can only ignore or reopen');
    }

    public function testCrawlFindsProblemsAlertsAndClosesThemWhenFixed(): void
    {
        $this->sitemap();
        $this->buildSite();
        $r = $this->crawl();

        $this->assertSame(4, $r['stats']['pages']);
        $this->assertSame(['200' => 3, '500' => 1], $r['stats']['by_status']);
        $this->assertSame(4, $r['stats']['snapshots']);
        $this->assertSame(['/default/about-us', '/ke/course/good', '/about-us'], array_slice(array_map(static fn ($u) => (string) parse_url($u, PHP_URL_PATH),
            array_values(array_filter($this->site->requests, static fn ($u) => preg_match('#/(default|ke|about)#', $u)))), 0, 3), 'unknown link targets checked once each');

        $this->assertSame(['/course/broken'], array_column($this->open('status_5xx'), 'path'));
        $broken = $this->open('link_broken');
        $this->assertCount(1, $broken);
        $this->assertSame(['/default/about-us', 404, ['/category/monitoring']], [$broken[0]['evidence']['target'], $broken[0]['evidence']['status'], $broken[0]['evidence']['from']]);
        $this->assertSame('P0', $broken[0]['severity']);
        $this->assertSame(1, $this->open('link_redirect')[0]['evidence']['targets']);
        $this->assertArrayHasKey('/contact-us', $this->open('link_www')[0]['evidence']['examples']);
        $this->assertSame([], $this->open('robots_no_sitemap'));
        $this->assertSame([], $this->open('www_not_redirected'), 'www redirects to the main host');
        $this->assertSame([], $this->open('sitemap_missing_urls'));

        $this->assertCount(1, $this->mails, 'one alert for the new P0 problems');
        $this->assertStringContainsString('/default/about-us', $this->mails[0]['html']);
        $this->assertSame(1, $this->db->table('seo_urls')->where('last_crawled_at IS NOT NULL', null, false)->where('url_type', 'course')->where('last_status', 500)->countAllResults());

        // Fixed: the next check closes the issues; unchanged pages get no new snapshot.
        $this->buildSite(true);
        $this->clock->advance(86400);
        $this->sitemap(); // the inventory is older than 6 hours → refreshed
        $r2 = $this->crawl();
        $this->assertSame([], $this->open('status_5xx'));
        $this->assertSame([], $this->open('link_broken'));
        $this->assertSame([], $this->open('link_redirect'));
        $this->assertGreaterThanOrEqual(4, $r2['stats']['closed_issues']);
        $this->assertSame(2, $r2['stats']['snapshots'], 'only the fixed course and the changed area page');
        $this->assertCount(1, $this->mails, 'nothing new to alert');
    }

    public function testCrawlResumesInSmallSteps(): void
    {
        $this->sitemap();
        $this->buildSite();
        $r = $this->crawl(0); // one unit of work per step
        $this->assertGreaterThan(8, $r['steps']);
        $this->assertSame(4, $r['stats']['pages']);
        $this->assertCount(1, $this->open('link_broken'));
        $this->assertNull($this->db->table('seo_crawl_runs')->where('kind', 'crawl')->get()->getRow('state'), 'work list cleared when finished');
    }

    public function testSiteChecksOnTheRealDomain(): void
    {
        $this->sitemap();
        $this->buildSite();
        $this->site->pages['/robots.txt'] = new PageResponse(200, "User-agent: *\nDisallow: /\n");
        $this->site->pages['//www/']      = new PageResponse(200, '<html>www copy</html>');
        $this->db->query("INSERT INTO courses VALUES (3,'unlisted',1)");
        $this->crawl();
        $this->assertCount(1, $this->open('robots_blocks_all'));
        $this->assertCount(1, $this->open('robots_no_sitemap'));
        $this->assertCount(1, $this->open('www_not_redirected'));
        $this->assertSame(['course' => 1], $this->open('sitemap_missing_urls')[0]['evidence']['by_type']);
    }

    public function testUnreadableSitemapIsAnIssueNotACrash(): void
    {
        $this->http->push(503, 'down');
        $this->buildSite();
        $this->crawl();
        $this->assertCount(1, $this->open('sitemap_unreadable'));
    }

    public function testCrawlJobChainsItsSteps(): void
    {
        $this->s();
        $this->sitemap();
        $this->buildSite();
        $this->c->queue()->enqueue('AUTO_SEO_GEO', 'auto_seo_geo.crawl', ['trigger' => 'user:1']);
        $this->c->worker()->run(30, 20);
        $run = $this->db->table('seo_crawl_runs')->where('kind', 'crawl')->get()->getRowArray();
        $this->assertSame(['ok', 'user:1'], [$run['status'], $run['trigger_by']]);
        $this->assertSame(0, $this->db->table('automation_jobs')->where('type', 'auto_seo_geo.crawl')->whereIn('status', ['queued', 'running', 'dead'])->countAllResults());
    }

    public function testCrawlerStatisticsFromTheAccessLog(): void
    {
        $f   = tempnam(sys_get_temp_dir(), 'seolog');
        $ln  = static fn (string $day, string $path, int $st, string $ua) => "203.0.113.9 - - [{$day}:10:00:00 +0300] \"GET {$path} HTTP/1.1\" {$st} 512 \"-\" \"{$ua}\"\n";
        $gb  = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $out = '';
        for ($i = 0; $i < 90; $i++) {
            $out .= $ln('29/Nov/2026', '/course/x', 200, $gb);
        }
        for ($i = 0; $i < 10; $i++) {
            $out .= $ln('29/Nov/2026', '/analytics/track', 503, $gb);
        }
        $out .= $ln('29/Nov/2026', '/ke/course/x', 301, 'Mozilla/5.0 (compatible; bingbot/2.0)');
        $out .= $ln('29/Nov/2026', '/course/x', 200, 'Mozilla/5.0 Safari human');
        $out .= $ln('28/Nov/2026', '/course/x', 200, $gb);
        $out .= "garbage line\n";
        file_put_contents($f, $out);
        try {
            $agg = $this->s()->logs();
            $r   = $agg->aggregate($f, '2026-11-29');
            $this->assertSame(['Googlebot' => 100, 'Bingbot' => 1], $r['bots']);
            $this->assertSame(104, $r['lines']);
            $rows = $this->db->table('seo_crawler_daily')->orderBy('bot')->orderBy('url_type')->get()->getResultArray();
            $this->assertSame([['Bingbot', '3xx', 'cc_prefixed', '1'], ['Googlebot', '5xx', 'analytics', '10'], ['Googlebot', '2xx', 'course', '90']],
                array_map(static fn ($x) => [$x['bot'], $x['status_class'], $x['url_type'], $x['hits']], $rows));
            $this->assertSame('Googlebot', $this->open('bot_errors')[0]['evidence']['bot'], '10% server errors');

            $agg->aggregate($f, '2026-11-29');
            $this->assertSame(3, $this->db->table('seo_crawler_daily')->countAllResults(), 're-running a day replaces it');
            $this->assertSame(101, array_sum(array_column($agg->summary()['2026-11-29'], 'hits')));

            file_put_contents($f, $ln('29/Nov/2026', '/course/x', 200, $gb));
            $agg->aggregate($f, '2026-11-29');
            $this->assertSame([], $this->open('bot_errors'), 'closed when the errors are gone');
            $this->assertSame('cc_prefixed', AccessLogAggregator::urlType('/ng/category/x'));
            $this->assertSame('robots_sitemap', AccessLogAggregator::urlType('/sitemap-courses-2.xml'));
        } finally {
            @unlink($f);
        }
        $this->expectExceptionMessage('Cannot read');
        $this->s()->logs()->aggregate('/nonexistent/access.log', '2026-11-29');
    }

    public function testMomentaryServerErrorsAreRetriedOnce(): void
    {
        $this->sitemap();
        $this->buildSite(true);
        $n = 0;
        $this->site->pages['/about-us'] = function () use (&$n) {
            return ++$n === 1 ? new PageResponse(503, 'reloading') : FakeSite::html('About', '/about-us');
        };
        $this->site->pages['/course/broken'] = new PageResponse(500, 'still broken');
        $this->crawl();
        $this->assertSame([], $this->open('link_broken'), 'a single 503 is not a broken link');
        $this->assertSame(2, $n);
        $this->assertCount(1, $this->open('status_5xx'), 'a page that keeps failing is still reported');
        $this->assertSame(2, count(array_filter($this->site->requests, static fn ($u) => str_ends_with($u, '/course/broken'))), 'retried once');
    }

    public function testNonSeoLinksAreNotChecked(): void
    {
        foreach (['/applyonline/x/12', '/applycourse/x/3', '/ke/apply/x', '/admin/login', '/analytics/track?x=1', '/files/a.pdf', '/img/a.webp?v=2', '/cdn-cgi/l/email-protection'] as $l) {
            $this->assertMatchesRegularExpression(CrawlService::SKIP_LINKS, $l, $l);
        }
        foreach (['/about-us', '/applications-guide', '/ke/course/x', '/category/admin-courses'] as $l) {
            $this->assertDoesNotMatchRegularExpression(CrawlService::SKIP_LINKS, $l, $l);
        }
    }

    public function testFingerprintsSeparateUrlsAndScopes(): void
    {
        $this->assertNotSame(IssueStore::fingerprint('link_broken', null, 'link:/a'), IssueStore::fingerprint('link_broken', null, 'link:/b'));
        $this->assertNotSame(IssueStore::fingerprint('title_missing', 1), IssueStore::fingerprint('title_missing', 2));
    }
}
