<?php

namespace Datacrest\Automation\Tests\AutoCourse;

use Datacrest\Automation\Foundation\Ai\AiException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Catalogue\TitleEmbeddings;
use Datacrest\Automation\Tests\Support\AutomationTestCase;
use Datacrest\Automation\Tests\Support\CatalogueFixture;

/** "Same meaning" duplicate layer (title embeddings). The AI is the deterministic fake (FakeAiProvider::embed). */
final class EmbeddingsTest extends AutomationTestCase
{
    private AutoCourseServices $s;

    protected function setUp(): void
    {
        parent::setUp();
        CatalogueFixture::create($this->db);
        $this->enableAll(5.0, 50.0);
        $this->s = AutoCourseServices::for($this->c);
        $this->s->index()->refresh(true);
    }

    protected function tearDown(): void
    {
        CatalogueFixture::drop($this->db);
        parent::tearDown();
    }

    private function switchOn(): void
    {
        $a = Actor::cli();
        $this->c->settings()->set('auto_course.embeddings', true, $a);
        $this->c->settings()->set('ai.prices', ['gpt-test' => ['input_per_1m' => 1.0, 'output_per_1m' => 2.0],
            'text-embedding-3-small' => ['input_per_1m' => 0.02, 'output_per_1m' => 0]], $a);
    }

    private function pfmId(): int
    {
        return (int) $this->db->query("SELECT courseID FROM courses WHERE courseName = 'Public Finance Management Training Course'")->getRow()->courseID;
    }

    public function testOffByDefaultAndWithoutAPrice(): void
    {
        $r = $this->s->duplicates()->check('Managing Government Money Training Course', 20);
        $this->assertSame('off', $r['meaning']);
        $this->assertSame([], $this->ai->embedCalls, 'no AI call while switched off');

        $this->c->settings()->set('auto_course.embeddings', true, Actor::cli());   // on, but the embedding model has no price
        $this->assertFalse($this->s->embeddings()->enabled());
        $this->assertSame('off', $this->s->duplicates()->check('Managing Government Money Training Course', 20)['meaning']);
        $this->assertSame([], $this->ai->embedCalls);
    }

    public function testRewordedTitleIsCaughtAsPossibleDuplicateButNeverBlocked(): void
    {
        $before = $this->s->duplicates()->check('Managing Government Money Training Course', 20);
        $this->assertSame('none', $before['verdict'], 'word matching alone misses the reworded title');

        $this->switchOn();
        $sync = $this->s->embeddings()->sync();
        $this->assertSame(11, $sync['embedded']);
        $this->assertSame(1, $sync['calls'], 'all titles in one batch');
        $this->assertSame('text-embedding-3-small', $this->ai->embedCalls[0]['model']);
        $this->assertSame(512, $this->ai->embedCalls[0]['dims']);
        $this->assertContains('public finance management', $this->ai->embedCalls[0]['inputs'], 'only the title is sent, without "Training Course"');

        $r = $this->s->duplicates()->check('Managing Government Money Training Course', 20);
        $this->assertSame('on', $r['meaning']);
        $this->assertSame('possible_duplicate', $r['verdict'], 'meaning alone is at most a possible duplicate');
        $m = $r['matches'][0];
        $this->assertSame('similar_meaning', $m['layer']);
        $this->assertSame($this->pfmId(), $m['id']);
        $this->assertLessThan(85, $m['score'], 'capped below the duplicate level');

        // Every embedding call is budgeted and logged like any AI call.
        $rows = $this->db->table('ai_usage_logs')->where('task', TitleEmbeddings::TASK)->get()->getResultArray();
        $this->assertCount(2, $rows, 'the sync batch + the checked title');
        $this->assertSame(['ok', 'ok'], array_column($rows, 'status'));
        $this->assertSame('embed.v1', $rows[0]['prompt_version']);

        // An unrelated title stays clear, and the exact word layers still decide real duplicates.
        $this->assertSame([], array_filter($this->s->duplicates()->check('Wildlife Photography Training Course', 30)['matches'], static fn ($x) => $x['layer'] === 'similar_meaning'));
        $this->assertSame('duplicate', $this->s->duplicates()->check('Public Finance Management', 20)['verdict']);
    }

    public function testSyncIsIncrementalAndFollowsRenamesAndRemovals(): void
    {
        $this->switchOn();
        $this->s->embeddings()->sync();
        $calls = count($this->ai->embedCalls);

        $again = $this->s->embeddings()->sync();
        $this->assertSame(0, $again['embedded']);
        $this->assertSame($calls, count($this->ai->embedCalls), 'unchanged titles are never sent again');

        $id = $this->pfmId();
        $this->db->query("UPDATE courses SET courseName = 'Public Financial Management Reform Training Course', dateModified = '2026-11-25 10:00:00' WHERE courseID = ?", [$id]);
        $this->db->query("DELETE FROM courses WHERE courseName = 'Public Debt Management Training Course'");
        $this->s->index()->refresh(true);
        // (the frozen test clock keeps the index's own clean-up from running, so remove its row the way --full would)
        $this->db->query("DELETE FROM course_catalogue_index WHERE title = 'Public Debt Management Training Course'");
        $r = $this->s->embeddings()->sync();
        $this->assertSame(1, $r['embedded'], 'only the renamed course');
        $this->assertSame(1, $r['removed'], 'the deleted course loses its vector (the course table itself is only read)');
        $this->assertSame(10, $this->s->embeddings()->stats()['courses']);
    }

    public function testAiProblemsFallBackToWordMatching(): void
    {
        $this->switchOn();
        $this->s->embeddings()->sync();
        $this->ai->embedError = new AiException('http_500', 'AI provider error: HTTP 500', true);

        $r = $this->s->duplicates()->check('Managing Government Money Training Course', 20);
        $this->assertSame('unavailable', $r['meaning']);
        $this->assertSame('none', $r['verdict'], 'the check still answers, from layers 1–4');
        $this->assertSame('duplicate', $this->s->duplicates()->check('Public Finance Management', 20)['verdict']);

        // Budget used up: refused before any call, check still works.
        $this->ai->embedError = null;
        $calls = count($this->ai->embedCalls);
        $this->c->settings()->set('ai.budget.daily_usd', 0.000001, Actor::cli());
        $this->assertSame('unavailable', AutoCourseServices::for($this->c)->duplicates()->check('Running State Fiscal Affairs', 20)['meaning']);
        $this->assertSame($calls, count($this->ai->embedCalls), 'no call beyond the budget');
    }

    public function testTextDropsGenericWords(): void
    {
        $this->assertSame('monitoring and evaluation for ngos', TitleEmbeddings::text('M&amp;E for NGOs Training Course'));
        $this->assertSame('public finance management', TitleEmbeddings::text('Public Finance Management Course'));
    }
}
