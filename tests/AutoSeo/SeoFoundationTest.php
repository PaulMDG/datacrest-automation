<?php

namespace Datacrest\Automation\Tests\AutoSeo;

use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Datacrest\Automation\Modules\AutoSeo\Inventory\SitemapReader;
use Datacrest\Automation\Modules\AutoSeo\Inventory\UrlInventory;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\FakeTransport;
use RuntimeException;

/** Phase Two milestone S1: module registration, permissions, URL inventory (sitemap + DB), job and gating. */
final class SeoFoundationTest extends AutomationTestCase
{
    private FakeTransport $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeTransport();
        // Stand-in site tables in the TEST database only.
        $this->dropSite();
        $this->db->query('CREATE TABLE courses (courseID INT PRIMARY KEY, slug VARCHAR(250), status INT)');
        $this->db->query('CREATE TABLE faculties (facultyID INT PRIMARY KEY, slug VARCHAR(250), facultyStatus INT)');
        $this->db->query('CREATE TABLE news (newsID INT PRIMARY KEY, slug VARCHAR(250), status INT)');
        $this->db->query("INSERT INTO courses VALUES (1,'m-and-e',1),(2,'m-and-e',1),(3,'gis',1),(4,'old',0),(5,'',1),(6,'new-course',1)");
        $this->db->query("INSERT INTO faculties VALUES (10,'monitoring',1),(20,'hidden',0)");
        $this->db->query("INSERT INTO news VALUES (7,'launch',1)");
    }

    protected function tearDown(): void
    {
        $this->dropSite();
        parent::tearDown();
    }

    private function dropSite(): void
    {
        foreach (['courses', 'faculties', 'news'] as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }

    private function inv(): UrlInventory
    {
        return AutoSeoServices::for($this->c, $this->http)->inventory();
    }

    private static function urlset(array $locs): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($locs as $l => $lm) {
            $x .= '<url><loc>' . htmlspecialchars(is_int($l) ? $lm : $l) . '</loc>' . (is_int($l) ? '' : "<lastmod>{$lm}</lastmod>") . '</url>';
        }

        return $x . '</urlset>';
    }

    private function pushIndexSitemap(): void
    {
        $h = 'https://skillsforafrica.org';
        $this->http->push(200, '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . "<sitemap><loc>{$h}/sitemap-pages.xml</loc></sitemap><sitemap><loc>{$h}/sitemap-courses-1.xml</loc></sitemap></sitemapindex>");
        $this->http->push(200, self::urlset(["{$h}/", "{$h}/allcourses", "{$h}/category/monitoring", "{$h}/news/launch"]));
        $this->http->push(200, self::urlset(["{$h}/course/m-and-e" => '2026-11-20', "{$h}/course/gis" => '2026-11-21', "{$h}/course/gis",
            "{$h}/course/deleted-one", 'https://www.skillsforafrica.org/course/www-copy']));
    }

    private function enableSeo(): void
    {
        $this->c->brands()->syncFromConfig('sheet123');
        $this->c->registry()->register('AUTO_SEO_GEO');
        $this->c->entitlements()->setEnabled('AUTO_SEO_GEO', true, Actor::cli());
        $this->c->settings()->set('auto_seo_geo.enabled', true, Actor::cli());
    }

    public function testModuleIsRegisteredOffAndHasItsOwnPermissions(): void
    {
        $this->c->registry()->register('AUTO_SEO_GEO');
        $this->c->entitlements()->ensure('AUTO_SEO_GEO');
        $this->assertSame('auto_seo_geo', ModuleGate::flagPrefix('AUTO_SEO_GEO'));
        $this->assertFalse($this->c->gate()->isAvailable('AUTO_SEO_GEO'), 'off until enabled for the brand');

        $this->enableSeo();
        $this->assertTrue($this->c->gate()->isOperational('AUTO_SEO_GEO'));
        $this->c->settings()->set('auto_seo_geo.paused', true, Actor::cli());
        $this->assertFalse($this->c->gate()->isOperational('AUTO_SEO_GEO'));
        $this->assertTrue($this->c->gate()->isAvailable('AUTO_SEO_GEO'), 'paused pages stay readable');

        $p = $this->c->permissions();
        $p->grant(1, 'auto_course.*', Actor::cli());
        $this->assertFalse($p->has(1, 'auto_seo_geo.view'), 'AI course rights do not include SEO');
        $p->grant(2, 'auto_seo_geo.*', Actor::cli());
        $this->assertTrue($p->has(2, 'auto_seo_geo.manage'));
        $this->assertFalse($p->has(2, 'auto_course.view'));
        $this->expectException(\InvalidArgumentException::class);
        $p->grant(2, 'auto_seo_geo.delete_everything', Actor::cli());
    }

    public function testClassifyAndPathOf(): void
    {
        $this->assertSame('home', UrlInventory::classify('/'));
        $this->assertSame('course', UrlInventory::classify('/course/x'));
        $this->assertSame('area', UrlInventory::classify('/category/x'));
        $this->assertSame('news', UrlInventory::classify('/news/x'));
        $this->assertSame('page', UrlInventory::classify('/contact-us'));
        $hosts = ['skillsforafrica.org'];
        $this->assertSame('/', SitemapReader::pathOf('https://skillsforafrica.org', $hosts));
        $this->assertSame('/a?b=1', SitemapReader::pathOf('https://SKILLSFORAFRICA.org/a?b=1', $hosts));
        $this->assertNull(SitemapReader::pathOf('https://www.skillsforafrica.org/a', $hosts), 'www is a different host');
    }

    public function testInventoryComparesDatabaseWithSitemapIndex(): void
    {
        $this->pushIndexSitemap();
        $r = $this->inv()->run('cli');
        $s = $r['stats'];

        $this->assertSame(['files' => 2, 'locs' => 9, 'urls' => 7, 'duplicates' => 1, 'foreign_host' => 1], $s['sitemap']);
        $this->assertSame(['both' => 2, 'db_only' => 1, 'sitemap_only' => 1], $s['by_type']['course'], 'm-and-e + gis listed; new-course missing; deleted-one extra');
        $this->assertSame(['both' => 1, 'db_only' => 0, 'sitemap_only' => 0], $s['by_type']['area'], 'hidden area not expected');
        $this->assertSame(['both' => 0, 'db_only' => 0, 'sitemap_only' => 1], $s['by_type']['page']);
        $this->assertSame(8, $s['total'], '6 from the database + allcourses + deleted-one');
        $this->assertSame(8, $s['new']);
        $this->assertSame(0, $s['gone']);
        $this->assertSame('/sitemap.xml', parse_url($this->http->requests[0]['url'], PHP_URL_PATH));
        $this->assertStringContainsString('DatacrestSEO', implode("\n", $this->http->requests[0]['headers']));

        $row = $this->db->table('seo_urls')->where('path', '/course/m-and-e')->get()->getRowArray();
        $this->assertSame(['course', '1', '1', '1', '2026-11-20', 'active'], [$row['url_type'], $row['ref_id'], $row['in_db'], $row['in_sitemap'], $row['sitemap_lastmod'], $row['status']],
            'ref = first courseID of the slug');
        $run = $this->db->table('seo_crawl_runs')->get()->getRowArray();
        $this->assertSame(['inventory', 'ok', 'cli'], [$run['kind'], $run['status'], $run['trigger_by']]);

        $this->assertSame(['/course/new-course'], array_column($this->inv()->examples('db_only'), 'path'));
        $this->assertSame(['/course/deleted-one'], array_column($this->inv()->examples('sitemap_only'), 'path'), 'main pages are not flagged');
        $sum = $this->inv()->summary();
        $this->assertSame(4, $sum['by_type']['course']['total']);
    }

    public function testSecondRunMarksGoneThenBack(): void
    {
        $this->pushIndexSitemap();
        $this->inv()->run('cli');
        $first = $this->db->table('seo_urls')->where('path', '/course/gis')->get()->getRowArray()['first_seen_at'];

        // gis unpublished and dropped from the sitemap; new-course now listed
        $this->db->query('UPDATE courses SET status = 0 WHERE courseID = 3');
        $h = 'https://skillsforafrica.org';
        $this->http->push(200, self::urlset(["{$h}/", "{$h}/course/m-and-e", "{$h}/course/new-course"]));
        $this->clock->advance(86400);
        $s = $this->inv()->run('job')['stats'];
        $this->assertSame(0, $s['new']);
        $this->assertSame(3, $s['gone'], 'gis, deleted-one, allcourses; the area and news are still published, so they stay active');

        $gis = $this->db->table('seo_urls')->where('path', '/course/gis')->get()->getRowArray();
        $this->assertSame(['gone', '0', '0'], [$gis['status'], $gis['in_db'], $gis['in_sitemap']]);
        $area = $this->db->table('seo_urls')->where('path', '/category/monitoring')->get()->getRowArray();
        $this->assertSame(['active', '1', '0'], [$area['status'], $area['in_db'], $area['in_sitemap']], 'still published, now missing from the sitemap');

        $this->db->query('UPDATE courses SET status = 1 WHERE courseID = 3');
        $this->http->push(200, self::urlset(["{$h}/course/gis"]));
        $this->inv()->run('cli');
        $gis = $this->db->table('seo_urls')->where('path', '/course/gis')->get()->getRowArray();
        $this->assertSame(['active', null, $first], [$gis['status'], $gis['gone_at'], $gis['first_seen_at']], 'back again keeps its first-seen date');
    }

    public function testUnreadableSitemapFailsTheRunAndWritesNoUrls(): void
    {
        $this->http->push(200, '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://skillsforafrica.org/a.xml</loc></sitemap></sitemapindex>');
        $this->http->push(503, 'busy');
        try {
            $this->inv()->run('cli');
            $this->fail('expected an exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('/a.xml: 503', $e->getMessage());
        }
        $this->assertSame(0, $this->db->table('seo_urls')->countAllResults());
        $run = $this->db->table('seo_crawl_runs')->get()->getRowArray();
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString('503', $run['error']);

        $this->http->push(200, '<html>not xml');
        $this->expectExceptionMessage('parse');
        $this->inv()->run('cli');
    }

    public function testDryRunCountsButWritesNothing(): void
    {
        $this->http->push(200, self::urlset(['https://skillsforafrica.org/course/gis']));
        $r = $this->inv()->run('cli', true);
        $this->assertNull($r['run_id']);
        $this->assertSame(1, $r['stats']['by_type']['course']['both']);
        $this->assertSame(0, $this->db->table('seo_urls')->countAllResults());
        $this->assertSame(0, $this->db->table('seo_crawl_runs')->countAllResults());
    }

    public function testOnlyOneRunAtATime(): void
    {
        $other = db_connect($this->DBGroup, false);
        $other->query("SELECT GET_LOCK('dc_seo_inventory_SFA', 0)");
        try {
            $this->expectExceptionMessage('already running');
            $this->inv()->run('cli');
        } finally {
            $other->query("SELECT RELEASE_LOCK('dc_seo_inventory_SFA')");
            $other->close();
        }
    }

    public function testJobRunsOnlyWhenModuleIsOperational(): void
    {
        $this->inv(); // binds the fake network to this container
        $this->c->brands()->syncFromConfig('sheet123');
        $this->c->registry()->register('AUTO_SEO_GEO');
        $job = $this->c->queue()->enqueue('AUTO_SEO_GEO', 'auto_seo_geo.inventory', []);
        $this->c->worker()->run(5, 5);
        $this->assertSame('queued', $this->c->queue()->get($job['id'])['status'], 'module off: job waits');
        $this->assertSame(0, $this->db->table('seo_crawl_runs')->countAllResults());

        $this->enableSeo();
        $this->http->push(200, self::urlset(['https://skillsforafrica.org/course/gis']));
        $this->clock->advance(3600);
        $this->c->worker()->run(5, 5);
        $j = $this->c->queue()->get($job['id']);
        $this->assertSame('done', $j['status']);
        $this->assertSame('job', $this->db->table('seo_crawl_runs')->get()->getRowArray()['trigger_by']);
    }
}
