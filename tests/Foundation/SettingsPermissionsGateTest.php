<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Foundation\Modules\ModuleUnavailableException;
use Datacrest\Automation\Foundation\Modules\PermissionDeniedException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use InvalidArgumentException;

final class SettingsPermissionsGateTest extends AutomationTestCase
{
    public function testDefaultsAreSafe(): void
    {
        $s = $this->c->settings();
        $this->assertFalse($s->bool('auto_course.enabled'));
        $this->assertSame('review', $s->get('auto_course.publishing_mode'));
        $this->assertNull($s->get('ai.budget.daily_usd'));
        $this->assertSame([], $s->get('ai.prices'));
    }

    public function testSetIsAuditedAndOverridesDefault(): void
    {
        $this->c->settings()->set('auto_course.publishing_mode', 'manual', Actor::user(1, '10.0.0.1'));
        $this->assertSame('manual', $this->c->settings()->get('auto_course.publishing_mode'));
        $this->seeInDatabase('automation_audit_logs', ['action' => 'setting.changed', 'entity_id' => 'auto_course.publishing_mode', 'user_id' => 1, 'ip' => '10.0.0.1']);

        $this->c->settings()->unset('auto_course.publishing_mode', Actor::cli());
        $this->assertSame('review', $this->c->settings()->get('auto_course.publishing_mode'));
    }

    public function testSystemKeysCannotBeSetByAdmins(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->c->settings()->set('system.worker_heartbeat', [], Actor::cli());
    }

    public function testAuditRedactsSecretLookingValues(): void
    {
        $this->c->audit()->log(Actor::cli(), 'x.test', 'thing', 1, null, ['api_key' => 'sk-abcdefghijklmnopqrstuvwx', 'note' => 'Bearer abc.def']);
        $row = $this->db->table('automation_audit_logs')->where('action', 'x.test')->get()->getRowArray();
        $this->assertStringNotContainsString('sk-abcdefghijklmnop', $row['after_json']);
        $this->assertStringNotContainsString('abc.def', $row['after_json']);
    }

    public function testBrandsAreIsolated(): void
    {
        $this->c->settings()->set('auto_course.enabled', true, Actor::cli());
        $da = $this->makeContainer('DA');
        $this->assertFalse($da->settings()->bool('auto_course.enabled'));
    }

    public function testOnlyStaffCanBeGrantedAndWildcardWorks(): void
    {
        $p = $this->c->permissions();
        $this->assertFalse($p->has(1, 'auto_course.view'));
        $this->assertTrue($p->grant(1, 'auto_course.view', Actor::cli()));
        $this->assertFalse($p->grant(1, 'auto_course.view', Actor::cli()), 'second grant is a no-op');
        $this->assertTrue($p->has(1, 'auto_course.view'));
        $this->assertFalse($p->has(1, 'auto_course.publish'));

        $p->grant(2, 'auto_course.*', Actor::cli());
        $this->assertTrue($p->has(2, 'auto_course.publish'));

        $this->assertTrue($p->revoke(1, 'auto_course.view', Actor::cli()));
        $this->assertFalse($p->has(1, 'auto_course.view'));
        $this->seeInDatabase('automation_audit_logs', ['action' => 'permission.revoked', 'entity_id' => '1']);

        $this->expectException(InvalidArgumentException::class);
        $p->grant(99, 'auto_course.view', Actor::cli()); // not staff
    }

    public function testUnknownPermissionRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->c->permissions()->grant(1, 'auto_seo.view', Actor::cli());
    }

    public function testGateLayers(): void
    {
        $g = $this->c->gate();
        $this->assertSame('AUTO_COURSE is not installed', $g->unavailableReason('AUTO_COURSE'));

        $this->c->registry()->register('AUTO_COURSE');
        $this->c->entitlements()->ensure('AUTO_COURSE');
        $this->assertSame('AUTO_COURSE is not enabled for this brand', $g->unavailableReason('AUTO_COURSE'));

        $this->c->entitlements()->setEnabled('AUTO_COURSE', true, Actor::cli());
        $this->assertSame('AUTO_COURSE feature flag is off', $g->unavailableReason('AUTO_COURSE'));

        $this->c->settings()->set('auto_course.enabled', true, Actor::cli());
        $this->assertTrue($g->isOperational('AUTO_COURSE'));

        $this->c->entitlements()->setPaused('AUTO_COURSE', true, Actor::cli());
        $this->assertTrue($g->isAvailable('AUTO_COURSE'), 'pages still visible while paused');
        $this->assertSame('AUTO_COURSE is paused', $g->pausedReason('AUTO_COURSE'));
        $this->c->entitlements()->setPaused('AUTO_COURSE', false, Actor::cli());

        $this->c->settings()->set('automation.paused', true, Actor::cli());
        $this->assertSame('automation is paused (emergency stop)', $g->pausedReason('AUTO_COURSE'));
        $this->assertNotNull($g->pausedReason('FOUNDATION'), 'emergency stop also stops foundation jobs');
    }

    public function testGatePermissionCheck(): void
    {
        $this->enableAll();
        $this->c->gate()->assert('AUTO_COURSE'); // system actor: no permission needed

        $this->expectException(PermissionDeniedException::class);
        $this->c->gate()->assert('AUTO_COURSE', 1, 'auto_course.generate');
    }

    public function testGateDisabledThrows(): void
    {
        $this->expectException(ModuleUnavailableException::class);
        $this->c->gate()->assertAvailable('AUTO_COURSE', 1, 'auto_course.view');
    }

    public function testOnlyCommissionedModulesCanRegister(): void
    {
        $this->assertSame('AUTO_SEO_GEO', $this->c->registry()->register('AUTO_SEO_GEO')['code'], 'Phase Two S1');
        $this->expectException(InvalidArgumentException::class);
        $this->c->registry()->register('AUTO_SOCIAL');
    }

    public function testBrandSyncValidatesConfig(): void
    {
        [$before, $after] = $this->c->brands()->syncFromConfig('sheet123');
        $this->assertNull($before);
        $this->assertSame('SFA', $this->c->brands()->current()->code);
        $this->assertSame('sheet123', $this->c->brands()->current()->sheetId);

        $this->c->config->scheduler = 'cron';
        $this->expectException(\RuntimeException::class);
        $this->c->brands()->syncFromConfig(null);
    }
}
