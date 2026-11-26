<?php

namespace Datacrest\Automation\Tests\Foundation;

use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\CatalogueFixture;

/**
 * Real races: several separate PHP processes (own DB connections) released at the same moment, like parallel
 * workers or two staff clicking at once.
 */
final class ConcurrencyTest extends AutomationTestCase
{
    /** @return list<array> decoded output of each child */
    private function race(int $children, string ...$args): array
    {
        $barrier = sys_get_temp_dir() . '/dc-race-' . bin2hex(random_bytes(6));
        $procs   = [];
        for ($i = 0; $i < $children; $i++) {
            $cmd     = array_merge([PHP_BINARY, __DIR__ . '/../_support/bin/race.php', $barrier], $args);
            $procs[] = [$p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
        }
        usleep(1500000); // let every child boot and wait at the barrier
        touch($barrier);
        $out = [];
        foreach ($procs as [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            proc_close($p);
            $decoded = json_decode((string) $stdout, true);
            $this->assertIsArray($decoded, 'child failed: ' . mb_substr($stdout . $stderr, 0, 800));
            $out[] = $decoded;
        }
        @unlink($barrier);

        return $out;
    }

    public function testParallelWorkersNeverClaimTheSameJob(): void
    {
        $this->enableAll();
        for ($i = 0; $i < 40; $i++) {
            $this->c->queue()->enqueue('FOUNDATION', 'automation.ping', ['n' => $i]);
        }
        $claimed = array_merge(...$this->race(4, 'claim'));
        $this->assertCount(40, $claimed, 'every job claimed');
        $this->assertCount(40, array_unique($claimed), 'no job claimed twice');
        $this->assertSame(40, $this->db->table('automation_job_attempts')->countAllResults(), 'one attempt per job');
    }

    public function testParallelAiCallsNeverOverspendTheBudget(): void
    {
        $this->enableAll(0.25, 10.0); // each call reserves ~0.064 (32,000 output tokens at 2.00/1M) → exactly 3 fit in 0.25
        $results = array_merge(...$this->race(4, 'budget', '3'));
        $ok      = array_filter($results, static fn ($r) => isset($r['ok']));
        $this->assertCount(3, $ok, json_encode($results));
        $this->assertCount(9, array_filter($results, static fn ($r) => ($r['error'] ?? '') === 'Datacrest\Automation\Foundation\Ai\BudgetExceededException'));
        $reserved = (float) $this->db->query("SELECT SUM(reserved_usd) AS s FROM ai_usage_logs WHERE status = 'reserved'")->getRow()->s;
        $this->assertLessThanOrEqual(0.25, $reserved);
    }

    public function testTwoClicksOnGenerateCreateExactlyOneCourse(): void
    {
        $gen = '/var/www/auto-stg/sfa/core/app/Libraries/CourseDocParser.php';
        if (is_file($gen)) {
            require_once $gen;
        }
        CatalogueFixture::create($this->db);
        try {
            $this->enableAll(5.0, 50.0);
            $this->c->permissions()->grant(1, 'auto_course.*', Actor::cli());
            $s = AutoCourseServices::for($this->c);
            $s->index()->refresh(true);
            $this->ai->willReturn(['recommendations' => [[
                'title' => 'Outcome Harvesting Training Course', 'duration' => 5, 'level' => 'intermediate', 'target_audience' => 'M&E officers', 'industry' => 'NGOs',
                'concept' => 'Learn outcome harvesting.', 'outcomes' => ['a', 'b', 'c'], 'reason' => 'Gap.', 'gap' => 'None exists.',
                'ratings' => ['industry_relevance' => ['score' => 80, 'reason' => 'x'], 'professional_relevance' => ['score' => 80, 'reason' => 'x'], 'feasibility' => ['score' => 80, 'reason' => 'x']],
            ]]]);
            $s->recommendations()->request(['mode' => 'manual', 'area_id' => 10, 'count' => 1], Actor::user(1));
            $this->c->worker()->run(5, 5);
            $rec = (int) $this->db->table('course_recommendations')->get()->getRow()->id;
            $s->recommendations()->decide([$rec], 'approve', Actor::user(1));

            $results = array_merge(...$this->race(4, 'queue', (string) $rec));
            $this->assertCount(1, array_filter($results, static fn ($r) => ($r['queued'] ?? []) === [$rec]), json_encode($results));
            $this->assertSame(1, $this->db->table('course_generations')->where('recommendation_id', $rec)->countAllResults());
            $this->assertSame(1, $this->db->table('automation_jobs')->where('type', 'auto_course.generate')->countAllResults());
            $this->seeInDatabase('course_recommendations', ['id' => $rec, 'status' => 'queued_for_generation']);
        } finally {
            CatalogueFixture::drop($this->db);
        }
    }
}
