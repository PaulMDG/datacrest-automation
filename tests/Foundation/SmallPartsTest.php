<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Foundation\Ai\JsonSchemaValidator;
use Datacrest\Automation\Foundation\Health\HealthCheck;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use InvalidArgumentException;

/** Validator, outbox, notifier, redaction, health. */
final class SmallPartsTest extends AutomationTestCase
{
    public function testSchemaValidator(): void
    {
        $v      = new JsonSchemaValidator();
        $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['days', 'level', 'note'],
            'properties' => [
                'days'  => ['type' => 'integer', 'enum' => [5, 10]],
                'level' => ['type' => 'string', 'pattern' => '^(intro|advanced)$'],
                'note'  => ['type' => ['string', 'null'], 'maxLength' => 5],
                'tags'  => ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string']],
            ]];
        $this->assertSame([], $v->validate(['days' => 5, 'level' => 'intro', 'note' => null, 'tags' => ['a']], $schema));
        $errors = $v->validate(['days' => 7, 'level' => 'expert', 'note' => 'too long', 'tags' => ['a', 'b', 3], 'x' => 1], $schema);
        $this->assertCount(6, $errors, implode("\n", $errors));
        $this->assertNotSame([], $v->validate(['level' => 'intro', 'note' => null], $schema), 'missing required');
        $this->assertNotSame([], $v->validate(['a'], $schema), 'list is not an object');
    }

    public function testOutboxIsTransactional(): void
    {
        $ob = $this->c->outbox();
        $this->db->transBegin();
        $ob->record('CourseRecommendationCreated', ['recommendation_id' => 1]);
        $this->db->transRollback();
        $this->seeNumRecords(0, 'automation_event_outbox', []);

        $this->db->transBegin();
        $id = $ob->record('CourseRecommendationCreated', ['recommendation_id' => 1], 'corr-1');
        $this->db->transCommit();
        $this->seeInDatabase('automation_event_outbox', ['event_id' => $id, 'brand_code' => 'SFA', 'correlation_id' => 'corr-1']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);

        $this->clock->advance(91 * 86400);
        $this->assertSame(1, $ob->purgeOld());

        $this->expectException(InvalidArgumentException::class);
        $ob->record('bad type!', []);
    }

    public function testNotifierSendsOncePerTypePerHour(): void
    {
        $n = $this->c->notifier();
        $this->assertSame('no_recipients', $n->notify('job_dead', 'x', 'y'));

        $this->c->settings()->set('notify.recipients', ['a@example.org', 'not-an-email'], Actor::cli());
        $this->assertSame('sent', $n->notify('job_dead', 'Job failed', 'details <b>'));
        $this->assertSame('suppressed', $n->notify('job_dead', 'Job failed', 'again'));
        $this->assertSame('suppressed', $n->notify('job_dead', 'Job failed', 'again'));
        $this->assertSame('sent', $n->notify('other_type', 'Other', 'z'));
        $this->assertCount(2, $this->mails);
        $this->assertSame('a@example.org', $this->mails[0]['to']);
        $this->assertStringContainsString('details &lt;b&gt;', $this->mails[0]['html'], 'text is escaped');

        $this->clock->advance(3600);
        $this->assertSame('sent', $n->notify('job_dead', 'Job failed', 'later'));
        $this->assertStringContainsString('2 similar notice(s)', end($this->mails)['html']);
    }

    public function testRedaction(): void
    {
        $out = Util::redact(['password' => 'p', 'nested' => ['client_secret' => 's', 'ok' => 'Bearer abc.def sk-0123456789abcdefghij']]);
        $this->assertSame('***', $out['password']);
        $this->assertSame('***', $out['nested']['client_secret']);
        $this->assertSame('Bearer *** sk-***', $out['nested']['ok']);
    }

    public function testHealthBeforeAndAfterInstall(): void
    {
        $r = $this->c->health()->run();
        $this->assertSame('fail', HealthCheck::worst($r), 'brand not installed yet');

        $this->enableAll();
        $r      = $this->c->health()->run();
        $checks = array_column($r, 'status', 'check');
        $this->assertSame('ok', $checks['tables']);
        $this->assertSame('ok', $checks['brand']);
        $this->assertSame('ok', $checks['module AUTO_COURSE']);
        $this->assertSame('ok', $checks['ai config']);
        $this->assertSame('warn', $checks['worker'], 'never ran');

        $this->c->worker()->run(1, 1);
        $checks = array_column($this->c->health()->run(), 'status', 'check');
        $this->assertSame('ok', $checks['worker']);
    }
}
