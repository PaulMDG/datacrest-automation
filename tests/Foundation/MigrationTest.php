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
