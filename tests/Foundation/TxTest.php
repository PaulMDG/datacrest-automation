<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Foundation\Support\Tx;
use Datacrest\Automation\Tests\Support\AutomationTestCase;

/** CodeIgniter does not throw inside transactions by default; Tx makes automation transactions all-or-nothing. */
final class TxTest extends AutomationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->query('DROP TABLE IF EXISTS tx_probe');
        $this->db->query('CREATE TABLE tx_probe (id INT PRIMARY KEY, v VARCHAR(10), UNIQUE KEY uq_v (v))');
    }

    protected function tearDown(): void
    {
        $this->db->query('DROP TABLE IF EXISTS tx_probe');
        parent::tearDown();
    }

    public function testAFailedStepRollsBackEverythingAndThrows(): void
    {
        $this->db->table('tx_probe')->insert(['id' => 1, 'v' => 'a']);
        Tx::begin($this->db);
        try {
            $this->db->table('tx_probe')->insert(['id' => 2, 'v' => 'b']);
            $this->db->table('tx_probe')->insert(['id' => 3, 'v' => 'a']); // duplicate
            Tx::commit($this->db);
            $this->fail('no exception');
        } catch (\Throwable $e) {
            Tx::rollback($this->db);
            $this->assertStringContainsString('Duplicate entry', $e->getMessage());
        }
        $this->assertSame(1, $this->db->table('tx_probe')->countAllResults(), 'row 2 was rolled back');
        $this->assertSame(0, $this->db->transDepth);
    }

    public function testNestedFailureRollsBackTheOuterTransactionToo(): void
    {
        Tx::begin($this->db);
        try {
            $this->db->table('tx_probe')->insert(['id' => 1, 'v' => 'a']);
            Tx::begin($this->db);
            try {
                $this->db->table('tx_probe')->insert(['id' => 1, 'v' => 'z']);
                Tx::commit($this->db);
            } catch (\Throwable $e) {
                Tx::rollback($this->db);

                throw $e;
            }
            Tx::commit($this->db);
        } catch (\Throwable) {
            Tx::rollback($this->db);
        }
        $this->assertSame(0, $this->db->table('tx_probe')->countAllResults());
    }

    public function testTheSitesDefaultBehaviourIsRestoredAfterwards(): void
    {
        Tx::begin($this->db);
        $this->db->table('tx_probe')->insert(['id' => 1, 'v' => 'a']);
        Tx::commit($this->db);

        // Plain CodeIgniter transaction (as the site's own code uses): no exception, transStatus false.
        $this->db->transBegin();
        $r = $this->db->table('tx_probe')->insert(['id' => 1, 'v' => 'a']);
        $this->assertFalse($r);
        $this->assertFalse($this->db->transStatus());
        $this->db->transRollback();
    }
}
