<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use Datacrest\Automation\Foundation\Settings\SettingsSchema;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use InvalidArgumentException;

/** Milestone 5: overview, pipeline, published history, AI costs, audit, settings validation, digest. */
final class ReportsTest extends AutomationTestCase
{
    private AutoCourseServices $s;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableAll(2.0, 20.0);
        $this->s = AutoCourseServices::for($this->c);
    }

    private function gen(string $status, string $updated = '2026-11-26 08:00:00', array $over = []): int
    {
        $this->n++;
        $this->db->table('course_generations')->insert($over + ['gen_uid' => sprintf('00000000-0000-0000-0000-%012d', $this->n), 'brand_code' => 'SFA',
            'source' => 'direct', 'status' => $status, 'title' => "Course {$this->n}", 'norm_title' => "course {$this->n}", 'fingerprint' => sha1((string) $this->n),
            'area_id' => 10, 'duration' => 5, 'idempotency_key' => 'k' . $this->n, 'cost_usd' => 0.02, 'quality_score' => 90,
            'created_at' => $updated, 'updated_at' => $updated]);

        return (int) $this->db->insertID();
    }

    private function publish(int $genId, string $at, string $state = 'published'): void
    {
        $this->db->table('course_publications')->insert(['generation_id' => $genId, 'brand_code' => 'SFA', 'state' => $state, 'upload_mode' => 'service_account',
            'folder_id' => 'F', 'version_no' => 1, 'content_hash' => str_repeat('a', 40), 'course_id' => 1000 + $genId, 'published_url' => 'https://x/ke/course/c' . $genId,
            'published_at' => $at, 'checks_ok' => $state === 'published' ? 1 : 0, 'schedule_dates' => 3, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function usage(string $at, float $usd, string $status = 'ok', string $task = 'auto_course.generate'): void
    {
        $this->db->table('ai_usage_logs')->insert(['brand_code' => 'SFA', 'module_code' => 'AUTO_COURSE', 'task' => $task, 'model' => 'gpt-test', 'prompt_version' => 'v1',
            'status' => $status, 'tokens_in' => 1000, 'tokens_out' => 500, 'reserved_usd' => $status === 'reserved' ? $usd : 0, 'cost_usd' => $status === 'reserved' ? 0 : $usd,
            'created_at' => $at, 'updated_at' => $at]);
    }

    public function testOverviewListsWhatIsWaitingAndThePauseState(): void
    {
        $this->gen('needs_review');
        $this->gen('needs_review');
        $this->gen('import_problem');
        $p = $this->gen('published');
        $this->publish($p, '2026-11-25 10:00:00');
        $this->c->settings()->set('auto_course.paused', true, Actor::cli());

        $o = $this->s->insights()->overview();
        $this->assertSame(['Courses awaiting content approval' => 2, 'Import problem' => 1], array_column($o['actions'], 'count', 'label'));
        $this->assertSame(1, $o['published_7']);
        $this->assertSame('AUTO_COURSE is paused', $o['module']['paused']);
        $this->assertTrue($o['module']['module_paused']);
        $this->assertSame(2.0, $o['budget']['daily_cap']);
    }

    public function testPipelineGroupsStagesAndFlagsStuckItems(): void
    {
        $old   = $this->gen('needs_review', '2026-11-20 08:00:00'); // 6 days in review (limit 3)
        $fresh = $this->gen('needs_review', '2026-11-26 07:00:00');
        $this->gen('upload_failed');
        $p = $this->s->insights()->pipeline();
        $this->assertSame(2, $p['review']['count']);
        $this->assertSame($old, (int) $p['review']['items'][0]['id'], 'oldest first');
        $this->assertTrue($p['review']['items'][0]['stuck']);
        $this->assertFalse($p['review']['items'][1]['stuck']);
        $this->assertSame($fresh, (int) $p['review']['items'][1]['id']);
        $this->assertSame(1, $p['attention']['count']);
        $this->assertTrue($p['attention']['items'][0]['stuck'], 'anything needing attention is highlighted');
        $this->assertSame('Upload failed', $p['attention']['items'][0]['status_label']);
    }

    public function testPublishedHistoryUsesLocalDatesAndValidatesTheRange(): void
    {
        $a = $this->gen('published');
        $b = $this->gen('publish_problem');
        $c = $this->gen('published');
        $this->publish($a, '2026-11-25 21:30:00');        // 26 Nov 00:30 in Nairobi
        $this->publish($b, '2026-11-24 12:00:00', 'publish_problem');
        $this->publish($c, '2026-10-01 12:00:00');

        $r = $this->s->insights()->published(['from' => '2026-11-26', 'to' => '2026-11-26']);
        $this->assertSame(1, $r['total']);
        $this->assertSame($a, (int) $r['rows'][0]['id']);
        $r = $this->s->insights()->published(['from' => '2026-11-20', 'to' => '2026-11-26']);
        $this->assertSame(2, $r['total'], 'needs-attention courses are part of the history');
        $this->assertEqualsWithDelta(0.04, $r['cost'], 0.0001);
        $this->assertSame(3, $this->s->insights()->published([])['total'], 'default range = the last 90 days');

        foreach ([['2026-11-26', '2026-11-01', 'after the end'], ['2025-01-01', '2026-11-26', 'at most 366']] as [$f, $t, $msg]) {
            try {
                $this->s->insights()->published(['from' => $f, 'to' => $t]);
                $this->fail('range accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
    }

    public function testCostsByLocalDayTaskAndPerPublishedCourse(): void
    {
        $this->usage('2026-11-25 22:30:00', 0.10);                       // 26 Nov local
        $this->usage('2026-11-25 20:00:00', 0.05);                       // 25 Nov local
        $this->usage('2026-11-26 08:00:00', 0.02, 'reserved');           // in flight: counted at its reservation, like the budget
        $this->usage('2026-11-26 08:10:00', 0.00, 'error', 'auto_course.review');
        $g = $this->gen('published', '2026-11-26 08:00:00', ['cost_usd' => 0.17]);
        $this->publish($g, '2026-11-26 08:30:00');

        $r = $this->s->insights()->costs('2026-11-25', '2026-11-26');
        $this->assertSame([['2026-11-25', 0.05], ['2026-11-26', 0.12]], array_map(static fn ($d) => [$d['day'], round((float) $d['usd'], 2)], $r['by_day']));
        $this->assertEqualsWithDelta(0.17, $r['totals']['usd'], 0.000001);
        $this->assertSame(4, $r['totals']['calls']);
        $this->assertSame(1, $r['totals']['errors']);
        $this->assertSame('auto_course.generate', $r['by_task'][0]['task']);
        $this->assertSame(1, $r['published']);
        $this->assertSame(0.17, $r['per_course']);
    }

    public function testAuditFiltersAndPaging(): void
    {
        $this->c->settings()->set('notify.digest', 'daily', Actor::user(1));
        $this->c->settings()->set('auto_course.quality.threshold', 90, Actor::user(2));
        $all = $this->s->insights()->audit(['action' => 'setting.']);
        $this->assertGreaterThanOrEqual(2, $all['total']);
        $one = $this->s->insights()->audit(['action' => 'setting.changed', 'user_id' => 2]);
        $this->assertSame(1, $one['total']);
        $this->assertSame('auto_course.quality.threshold', $one['rows'][0]['entity_id']);
        $this->assertSame($this->s->insights()->audit([])['total'], $this->s->insights()->audit(['action' => "x' OR 1=1 --"])['total'],
            'an invalid action filter is ignored, never put into SQL');
        $this->assertContains('setting.changed', $this->s->insights()->auditActions());
    }

    public function testSettingsAreValidatedBeforeSaving(): void
    {
        $ok = [
            ['auto_course.quality.threshold', '88', 88],
            ['ai.budget.daily_usd', '2.5', 2.5],
            ['auto_course.publishing.enabled', '1', true],
            ['auto_course.publishing.enabled', null, false],
            ['auto_course.publishing_mode', 'controlled_auto', 'controlled_auto'],
            ['notify.recipients', "ops@example.com\n\nops@example.com\nboss@example.org", ['ops@example.com', 'boss@example.org']],
            ['auto_course.durations', ['10', '5'], [5, 10]],
            ['auto_course.priority_areas', ['10', '20'], [10, 20]],
            ['auto_course.quality.weights', ['relevance' => 30, 'structure' => 20, 'practical' => 20, 'originality' => 10, 'writing' => 10, 'seo' => 10],
                ['relevance' => 30, 'structure' => 20, 'practical' => 20, 'originality' => 10, 'writing' => 10, 'seo' => 10]],
            ['ai.models', ['default' => 'gpt-4o-mini', 'auto_course.generate' => 'gpt-4.1', 'auto_course.review' => ''], ['default' => 'gpt-4o-mini', 'auto_course.generate' => 'gpt-4.1']],
            ['ai.prices', [['model' => 'gpt-4o-mini', 'input_per_1m' => '0.15', 'output_per_1m' => '0.6'], ['model' => '', 'input_per_1m' => '', 'output_per_1m' => '']],
                ['gpt-4o-mini' => ['input_per_1m' => 0.15, 'output_per_1m' => 0.6]]],
            ['auto_course.brand.writing_guidelines', 'Plain <b>English</b>', 'Plain English'],
        ];
        foreach ($ok as [$k, $raw, $want]) {
            $this->assertSame($want, SettingsSchema::parse($k, $raw, [10, 20, 30]), $k);
        }
        $style = SettingsSchema::parse('auto_course.content.style', ['objectives_label' => 'Course Objectives', 'objectives_lead' => 'By the end, you will:', 'modules_5' => '10', 'modules_10' => '18', 'intro_heading' => '1']);
        $this->assertSame(['5' => [10, 10], '10' => [18, 18]], $style['modules']);
        $this->assertFalse($style['include_outcomes']);
        $this->assertArrayNotHasKey('topics_per_module', $style, 'a rule missing from the form is not reset (the page keeps the current value)');
        $style = SettingsSchema::parse('auto_course.content.style', ['objectives_label' => 'Objectives', 'objectives_lead' => 'By the end:', 'modules_5' => '10', 'modules_10' => '18',
            'topics_per_module_min' => '5', 'topics_per_module_max' => '5', 'audience_items_min' => '11', 'audience_items_max' => '11', 'intro_words_min' => '170', 'intro_words_max' => '230']);
        $this->assertSame([[5, 5], [11, 11], [170, 230]], [$style['topics_per_module'], $style['audience_items'], $style['intro_words']]);

        $bad = [
            ['auto_course.quality.threshold', '30', 'between 50 and 100'],
            ['auto_course.quality.threshold', '88.5', 'whole number'],
            ['ai.budget.daily_usd', 'lots', 'enter a number'],
            ['auto_course.publishing_mode', 'yolo', 'choose one'],
            ['notify.recipients', "ops@example.com\nnot-an-email", 'not an e-mail'],
            ['auto_course.durations', ['7'], 'choose at least one'],
            ['auto_course.priority_areas', ['999'], 'unknown training area'],
            ['auto_course.quality.weights', ['relevance' => 50, 'structure' => 20, 'practical' => 20, 'originality' => 10, 'writing' => 10, 'seo' => 10], 'add up to 100'],
            ['ai.models', ['auto_course.generate' => 'gpt-4.1'], 'default model'],
            ['ai.models', ['default' => 'gpt 4; drop'], 'not a model name'],
            ['ai.prices', [['model' => 'gpt-x', 'input_per_1m' => '-1', 'output_per_1m' => '1']], 'enter both prices'],
            ['auto_course.brand.audiences', "<script>x</script>", 'plain text'],
            ['auto_course.content.style', ['objectives_label' => 'Goals', 'objectives_lead' => 'x', 'modules_5' => 10, 'modules_10' => 18], 'objectives heading'],
            ['auto_course.content.style', ['objectives_label' => 'Objectives', 'objectives_lead' => 'x', 'modules_5' => 10, 'modules_10' => 18, 'topics_per_module_min' => 6, 'topics_per_module_max' => 5], 'Topics per module'],
            ['automation.paused', '1', 'cannot be changed here'],
            ['automation.generatedFolderId', 'X', 'cannot be changed here'],
        ];
        foreach ($bad as [$k, $raw, $msg]) {
            try {
                SettingsSchema::parse($k, $raw, [10, 20, 30]);
                $this->fail("{$k} accepted " . json_encode($raw));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($msg, $e->getMessage(), $k);
            }
        }
        foreach (array_keys(SettingsSchema::FIELDS) as $k) {
            $this->assertArrayHasKey($k, $this->c->config->defaults, "{$k} has a default");
        }
    }

    public function testDigestIsSentOncePerPeriodOnlyWhenSwitchedOn(): void
    {
        $this->c->settings()->set('notify.recipients', ['ops@example.com'], Actor::cli());
        $d = $this->s->digest();
        $this->assertSame('off', $d->runIfDue()['status']);

        $this->gen('needs_review');
        $p = $this->gen('published');
        $this->publish($p, '2026-11-26 07:00:00');
        $this->usage('2026-11-26 06:00:00', 0.30);
        $this->c->settings()->set('notify.digest', 'daily', Actor::cli());
        $this->assertSame(['status' => 'sent', 'period' => '2026-11-26'], $d->runIfDue());
        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0];
        $this->assertStringContainsString('Daily summary: 1 published, 1 waiting', $mail['subject']);
        $this->assertStringContainsString('1 × Courses awaiting content approval', $mail['html']);
        $this->assertStringContainsString('AI cost in this period: $0.30', $mail['html']);
        $this->assertStringContainsString('https://skillsforafrica.org/admin/automation', $mail['html']);
        $this->assertSame('already_sent', $d->runIfDue()['status']);
        $this->assertCount(1, $this->mails);

        $this->c->settings()->set('notify.digest', 'weekly', Actor::cli());
        $this->assertSame('not_due', $d->runIfDue()['status'], '26 Nov 2026 is a Thursday');
        $this->clock->advance(4 * 86400); // Monday 30 Nov
        $this->assertSame(['status' => 'sent', 'period' => '2026-W49'], $d->runIfDue());
        $this->assertStringContainsString('Weekly summary', $this->mails[1]['subject']);
    }

    public function testDigestWithoutRecipientsReportsIt(): void
    {
        $this->c->settings()->set('notify.digest', 'daily', Actor::cli());
        $this->assertSame('no_recipients', $this->s->digest()->runIfDue()['status']);
        $this->assertNull($this->c->settings()->getSystem('digest_last'), 'it will try again next run');
    }
}
