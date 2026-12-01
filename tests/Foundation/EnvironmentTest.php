<?php

namespace Datacrest\Automation\Tests\Foundation;

use CodeIgniter\Test\CIUnitTestCase;

/** Proves the test harness runs and only ever talks to the dedicated test database. */
final class EnvironmentTest extends CIUnitTestCase
{
    public function testRunsAgainstTheTestDatabaseOnly(): void
    {
        $db = db_connect('tests');
        $name = $db->query('SELECT DATABASE() AS d')->getRow()->d;

        // 'auto_test' here; other servers may suffix it (Macskills: 'auto_test_msk').
        $this->assertMatchesRegularExpression('/^auto_test(_[a-z0-9]+)?$/', $name);
        $this->assertNotContains($name, ['skills_connect', 'dataafrique_db', 'macskills', 'macskills_org']);
    }

    public function testRealIntegrationsAreDisabled(): void
    {
        $this->assertSame('0', getenv('AUTOMATION_ALLOW_REAL_INTEGRATIONS'));
    }
}
