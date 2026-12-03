<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Database\Migrations\CreateAutomationFoundation;
use Datacrest\Automation\Tests\Support\AutomationTestCase;

final class MigrationTest extends AutomationTestCase
{
    public function testCreatesAllFoundationTables(): void
    {
        foreach (CreateAutomationFoundation::TABLES as $t) {
            $this->assertTrue($this->db->tableExists($t, false), "{$t} missing");
        }
    }

    public function testRollbackDropsOnlyItsOwnTables(): void
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS legacy_canary (id INT PRIMARY KEY)');
        try {
            (new CreateAutomationFoundation())->down();
            foreach (CreateAutomationFoundation::TABLES as $t) {
                $this->assertFalse($this->db->tableExists($t, false));
            }
            $this->assertTrue($this->db->tableExists('legacy_canary', false), 'a non-automation table was dropped');
        } finally {
            $this->db->query('DROP TABLE IF EXISTS legacy_canary');
            (new CreateAutomationFoundation())->up();
        }
    }

    public function testUninstallerUndoesOnlyModuleMigrationsNewestFirst(): void
    {
        // A site migration recorded in a LATER batch than ours: migrate:rollback would undo it first.
        $this->db->query('CREATE TABLE IF NOT EXISTS site_canary (id INT PRIMARY KEY)');
        $this->db->table('migrations')->insert(['version' => '2027-01-01-000001', 'class' => 'App\\Database\\Migrations\\SiteCanary', 'group' => 'tests',
            'namespace' => 'App', 'time' => time(), 'batch' => 99]);
        $u = new \Datacrest\Automation\Foundation\Support\Uninstaller($this->db);
        try {
            $this->assertCount(11, $u->installed());
            $this->assertSame(['Datacrest\\Automation\\Database\\Migrations\\CreateAutoCourseLiveEdits'], $u->rollback(1));
            $this->assertFalse($this->db->tableExists('course_live_edits', false), 'live edits table removed');
            $this->assertSame(['Datacrest\\Automation\\Database\\Migrations\\CreateAutoCourseTitleList'], $u->rollback(1));
            $this->assertFalse($this->db->tableExists('course_title_requests', false), 'title list table removed');
            $this->assertSame(['Datacrest\\Automation\\Database\\Migrations\\CreateAutoSeoChangeManagement'], $u->rollback(1));
            foreach (\Datacrest\Automation\Foundation\Support\Schema::AUTO_SEO_S4_TABLES as $t) {
                $this->assertFalse($this->db->tableExists($t, false), "{$t} still there");
            }
            $this->assertTrue($this->db->tableExists('seo_dup_groups', false), 'only the newest step');
            $this->assertSame(['Datacrest\\Automation\\Database\\Migrations\\CreateAutoSeoCatalogueTools'], $u->rollback(1));
            foreach (\Datacrest\Automation\Foundation\Support\Schema::AUTO_SEO_S7_TABLES as $t) {
                $this->assertFalse($this->db->tableExists($t, false), "{$t} still there");
            }
            $this->assertSame(['Datacrest\\Automation\\Database\\Migrations\\ExtendAutoSeoForMonitor'], $u->rollback(1));
            $this->assertFalse($this->db->fieldExists('last_crawled_at', 'seo_urls'), 'S2 columns removed');
            $this->assertTrue($this->db->tableExists('seo_urls', false), 'only the newest step');
            $this->assertSame(['Datacrest\\Automation\\Database\\Migrations\\CreateAutoSeoFoundation'], $u->rollback(1));
            foreach (\Datacrest\Automation\Foundation\Support\Schema::AUTO_SEO_S1_TABLES as $t) {
                $this->assertFalse($this->db->tableExists($t, false), "{$t} still there");
            }
            $this->assertTrue($this->db->tableExists('course_title_embeddings', false), 'only the newest step');
            $u->rollback();
            foreach (\Datacrest\Automation\Foundation\Support\Schema::all() as $t) {
                $this->assertFalse($this->db->tableExists($t, false), "{$t} still there");
            }
            $this->assertSame([], $u->installed());
            $this->assertTrue($this->db->tableExists('site_canary', false), 'site table untouched');
            $this->assertSame(1, $this->db->table('migrations')->where('namespace', 'App')->countAllResults(), 'site migration record untouched');
        } finally {
            $this->db->query('DROP TABLE IF EXISTS site_canary');
            $this->db->table('migrations')->where('namespace', 'App')->delete();
        }
    }

    public function testAllTablesAreUtf8mb4InnoDb(): void
    {
        $rows = $this->db->query("SELECT table_name AS t, engine AS e, table_collation AS c FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name IN ('" . implode("','", CreateAutomationFoundation::TABLES) . "')")->getResultArray();
        $this->assertCount(count(CreateAutomationFoundation::TABLES), $rows);
        foreach ($rows as $r) {
            $this->assertSame('InnoDB', $r['e']);
            $this->assertStringStartsWith('utf8mb4', $r['c']);
        }
    }
}
