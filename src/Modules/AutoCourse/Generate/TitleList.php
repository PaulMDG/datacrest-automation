<?php

namespace Datacrest\Automation\Modules\AutoCourse\Generate;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Foundation\Audit\AuditLogger;
use Datacrest\Automation\Foundation\Modules\ModuleGate;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Clock;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoCourse\Text\TitleText;
use InvalidArgumentException;
use Throwable;

/**
 * Title list: staff paste course titles they want written (client requests, experience in the industry).
 * Each title is checked when it is added (same checks as "Write a specific course", except the daily limit), then waits.
 * feed() turns waiting titles into ordinary generated courses while today's generation limit has room (the background
 * worker calls it every minute), oldest first.
 * A title already on the list is recorded as "duplicate" (shown apart, with where the original is), and sending the same list
 * again within REPEAT_SECONDS (a second click while the first one is still being checked) is refused as a whole.
 */
final class TitleList
{
    public const SOURCES  = ['client_request' => 'Client request', 'industry' => 'Experience in the industry', 'other' => 'Other'];
    public const MAX_LINES = 1000;
    public const REPEAT_SECONDS = 180;

    /** Seconds one "Add" may spend on full checks; titles beyond it are fully checked when they start (the proxy cuts at ~100 s). */
    public float $checkBudget = 40.0;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
        private readonly string $brandCode,
        private readonly GenerationService $generations,
        private readonly AuditLogger $audit,
        private readonly ModuleGate $gate,
        private readonly bool $enabled = true,
    ) {
    }

    /**
     * "Data analysis with Power BI" → "Data Analysis with Power BI Training Course". The wording is kept; only a trailing
     * "Course", "Training" or "Training Course" is replaced by " Training Course", and a list number or bullet is dropped.
     */
    public static function cleanTitle(string $line): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', strip_tags($line)));
        $t = trim((string) preg_replace('/^(\d{1,3}\s*[.)\-:]\s*|[-–•*·]\s*)/u', '', $t));
        $t = trim($t, " \t\"'“”;,.");
        if ($t === '') {
            return '';
        }
        $t = trim((string) preg_replace('/\s*\b(training\s+course|training\s+courses|course|courses|training)\s*$/iu', '', $t));

        return $t === '' ? '' : $t . ' Training Course';
    }

    /**
     * Parse pasted lines. A line may end with "| 5" or "| 10" to set its own duration.
     *
     * @return list<array{line: string, title: string, duration: int}>
     */
    public static function parse(string $text, int $duration): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $d = $duration;
            if (preg_match('/^(.*)\|\s*(\d{1,2})\s*(days?)?\s*$/iu', $line, $m)) {
                [$line, $d] = [$m[1], (int) $m[2]];
            }
            $out[] = ['line' => mb_substr(trim($line), 0, 200), 'title' => self::cleanTitle($line), 'duration' => $d];
        }

        return $out;
    }

    /**
     * @return array{added: int, skipped: list<array{title: string, reason: string}>, duplicates: int, queued: int, unchecked: int}
     */
    public function add(string $text, int $areaId, int $duration, string $source, string $note, Actor $actor): array
    {
        $source = isset(self::SOURCES[$source]) ? $source : 'other';
        $note   = mb_substr(trim(strip_tags($note)), 0, 1000);
        $lines  = self::parse($text, $duration);
        if ($lines === []) {
            throw new InvalidArgumentException('Paste at least one course title, one per line.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new InvalidArgumentException('At most ' . number_format(self::MAX_LINES) . ' titles at a time.');
        }

        $this->assertNotRepeated($lines, $areaId, $actor);

        $batch   = Util::uuid();
        $now     = $this->clock->sql();
        $seen    = [];
        $added   = 0;
        $skipped   = [];
        $duplicates = 0;
        $unchecked = 0;
        $deadline  = microtime(true) + $this->checkBudget;
        foreach ($lines as $l) {
            $title  = $l['title'];
            $norm   = mb_substr(TitleText::normalise($title), 0, 255);
            $reason = null;
            $orig   = null;
            if ($title === '' || mb_strlen($title) > 150) {
                $reason = $title === '' ? 'not a title' : 'title longer than 150 characters';
            } elseif (isset($seen[$norm])) {
                $reason = 'twice in this list';
            } elseif (($orig = $this->original($norm)) !== null) {
                $reason = 'already in the title list (#' . $orig . ')';
            } elseif (microtime(true) < $deadline || $unchecked === 0 && $added === 0 && $skipped === []) {
                $chk = $this->generations->checkDirect(['title' => $title, 'area_id' => $areaId, 'duration' => $l['duration'],
                    'audience' => '', 'instructions' => $note], false);
                if (! $chk['ok']) {
                    $reason = implode('; ', $chk['problems']);
                }
            } else {
                $unchecked++; // waits; the same checks run when it starts (createDirect), and a failing title is marked "Not added" then
            }
            $seen[$norm] = true;
            $this->db->table('course_title_requests')->insert([
                'brand_code' => $this->brandCode, 'title' => mb_substr($title !== '' ? $title : $l['line'], 0, 255), 'norm_title' => $norm,
                'area_id' => $areaId, 'duration' => $l['duration'], 'source' => $source, 'note' => $note !== '' ? $note : null,
                'status' => $reason === null ? 'waiting' : ($orig !== null ? 'duplicate' : 'skipped'), 'reason' => $reason === null ? null : mb_substr($reason, 0, 500),
                'batch_uid' => $batch, 'created_by' => $actor->userId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($reason === null) {
                $added++;
            } elseif ($orig !== null) {
                $duplicates++;
            } else {
                $skipped[] = ['title' => $title !== '' ? $title : $l['line'], 'reason' => $reason];
            }
        }
        $this->audit->log($actor, 'generation.title_list_added', 'title_list', null, null,
            ['batch' => $batch, 'added' => $added, 'skipped' => count($skipped), 'duplicates' => $duplicates, 'unchecked' => $unchecked, 'area_id' => $areaId, 'source' => $source]);

        // Start the first titles now only when the checks finished within the time limit; otherwise the worker starts them within a minute.
        $queued = $added > 0 && $unchecked === 0 && microtime(true) < $deadline ? $this->feed()['queued'] : 0;

        return ['added' => $added, 'skipped' => $skipped, 'duplicates' => $duplicates, 'queued' => $queued, 'unchecked' => $unchecked];
    }

    /**
     * Start waiting titles while today's generation limit has room. Safe to call often (the worker does, every minute).
     *
     * @return array{queued: int, skipped: int, waiting: int}
     */
    public function feed(int $max = 50): array
    {
        $queued = $skipped = 0;
        if (! $this->enabled || ! $this->gate->isOperational(GenerationService::MODULE)) {
            return ['queued' => 0, 'skipped' => 0, 'waiting' => $this->count('waiting')];
        }
        while ($max-- > 0 && $this->generations->roomToday() > 0) {
            $row = $this->db->table('course_title_requests')->where(['brand_code' => $this->brandCode, 'status' => 'waiting'])
                ->orderBy('id')->limit(1)->get()->getRowArray();
            if (! $row) {
                break;
            }
            // Claim it first, so two runs never start the same title.
            $this->db->table('course_title_requests')->where(['id' => $row['id'], 'status' => 'waiting'])
                ->update(['status' => 'starting', 'updated_at' => $this->clock->sql()]);
            if ($this->db->affectedRows() !== 1) {
                continue;
            }
            $actor = $row['created_by'] ? Actor::user((int) $row['created_by']) : Actor::system();
            try {
                $id = $this->generations->createDirect(['title' => $row['title'], 'area_id' => (int) $row['area_id'], 'duration' => (int) $row['duration'],
                    'audience' => '', 'instructions' => (string) $row['note']], $actor, 'list');
                $this->mark((int) $row['id'], 'queued', null, $id);
                $queued++;
            } catch (Throwable $e) {
                if (str_contains($e->getMessage(), 'Daily generation limit') || str_contains($e->getMessage(), 'paused')) {
                    $this->mark((int) $row['id'], 'waiting', null, null); // try again later

                    break;
                }
                $this->mark((int) $row['id'], 'skipped', Util::safeError($e, 500), null);
                $skipped++;
            }
        }

        return ['queued' => $queued, 'skipped' => $skipped, 'waiting' => $this->count('waiting')];
    }

    public const FIXABLE = ['waiting', 'skipped', 'duplicate', 'removed'];

    /**
     * Correct one title (wording, duration, area) and check it again. A title that now passes waits to be started; one that still
     * fails keeps "Not added" with the new reason. $full = false runs only the quick checks (the full ones run when it starts).
     *
     * @return array{status: string, reason: ?string}
     */
    public function fix(int $id, ?string $title, ?int $duration, ?int $areaId, Actor $actor, bool $full = true): array
    {
        $this->gate->assert(GenerationService::MODULE, $actor->userId, 'auto_course.generate');
        $row = $this->db->table('course_title_requests')->where(['id' => $id, 'brand_code' => $this->brandCode])->get()->getRowArray()
            ?? throw new InvalidArgumentException("Title #{$id} not found.");
        if (! in_array($row['status'], self::FIXABLE, true)) {
            throw new InvalidArgumentException('This title has already been started; open its course instead.');
        }
        $title    = $title !== null && trim($title) !== '' ? self::cleanTitle($title) : self::cleanTitle((string) $row['title']);
        $duration = $duration ?: (int) $row['duration'];
        $areaId   = $areaId ?: (int) $row['area_id'];
        $norm     = mb_substr(TitleText::normalise($title), 0, 255);
        $reason   = null;
        $orig     = null;
        if ($title === '' || mb_strlen($title) > 150) {
            $reason = $title === '' ? 'not a title' : 'title longer than 150 characters (' . mb_strlen($title) . ')';
        } elseif (($orig = $this->original($norm, $id)) !== null) {
            $reason = 'already in the title list (#' . $orig . ')';
        } elseif ($full) {
            $chk = $this->generations->checkDirect(['title' => $title, 'area_id' => $areaId, 'duration' => $duration, 'audience' => '', 'instructions' => (string) $row['note']], false);
            if (! $chk['ok']) {
                $reason = implode('; ', $chk['problems']);
            }
        }
        $status = $reason === null ? 'waiting' : ($orig !== null ? 'duplicate' : 'skipped');
        $this->db->table('course_title_requests')->where('id', $id)->update(['title' => mb_substr($title !== '' ? $title : (string) $row['title'], 0, 255),
            'norm_title' => $norm, 'duration' => $duration, 'area_id' => $areaId, 'status' => $status,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 500), 'updated_at' => $this->clock->sql()]);
        if ($title !== $row['title'] || $duration !== (int) $row['duration'] || $areaId !== (int) $row['area_id'] || $status !== $row['status']) {
            $this->audit->log($actor, 'generation.title_list_fixed', 'title_list', $id, ['title' => $row['title'], 'status' => $row['status']],
                ['title' => $title, 'duration' => $duration, 'area_id' => $areaId, 'status' => $status]);
        }

        return ['status' => $status, 'reason' => $reason];
    }

    /**
     * Bulk correction of ticked titles: check again, remove, set duration or area (then check again).
     *
     * @param list<int> $ids
     * @return array{waiting: int, not_added: int, removed: int, ignored: int}
     */
    public function bulk(array $ids, string $action, ?int $areaId, Actor $actor): array
    {
        $this->gate->assert(GenerationService::MODULE, $actor->userId, 'auto_course.generate');
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, self::MAX_LINES);
        if ($ids === []) {
            throw new InvalidArgumentException('Tick at least one title.');
        }
        if (! in_array($action, ['retry', 'remove', 'duration5', 'duration10', 'area'], true)) {
            throw new InvalidArgumentException('Choose what to do with the ticked titles.');
        }
        if ($action === 'area' && ! $areaId) {
            throw new InvalidArgumentException('Choose the training area to move the ticked titles to.');
        }
        $out      = ['waiting' => 0, 'not_added' => 0, 'removed' => 0, 'ignored' => 0];
        $deadline = microtime(true) + $this->checkBudget;
        foreach ($ids as $id) {
            if ($action === 'remove') {
                $this->db->table('course_title_requests')->where(['id' => $id, 'brand_code' => $this->brandCode])->whereIn('status', ['waiting', 'skipped', 'duplicate'])
                    ->update(['status' => 'removed', 'reason' => 'removed by staff', 'updated_at' => $this->clock->sql()]);
                $this->db->affectedRows() === 1 ? $out['removed']++ : $out['ignored']++;

                continue;
            }
            try {
                $r = $this->fix($id, null, match ($action) { 'duration5' => 5, 'duration10' => 10, default => null }, $action === 'area' ? $areaId : null,
                    $actor, microtime(true) < $deadline);
                $r['status'] === 'waiting' ? $out['waiting']++ : $out['not_added']++;
            } catch (InvalidArgumentException) {
                $out['ignored']++;
            }
        }
        $this->audit->log($actor, 'generation.title_list_bulk', 'title_list', null, null, ['action' => $action, 'count' => count($ids)] + $out);

        return $out;
    }

    /** "Already in the list" rows are records only: clearing them moves them to "Removed". @return int rows cleared */
    public function clearDuplicates(Actor $actor): int
    {
        $this->gate->assert(GenerationService::MODULE, $actor->userId, 'auto_course.generate');
        $this->db->table('course_title_requests')->where(['brand_code' => $this->brandCode, 'status' => 'duplicate'])
            ->update(['status' => 'removed', 'reason' => 'duplicate cleared by staff', 'updated_at' => $this->clock->sql()]);
        $n = $this->db->affectedRows();
        $this->audit->log($actor, 'generation.title_list_duplicates_cleared', 'title_list', null, null, ['count' => $n]);

        return $n;
    }

    public function remove(int $id, Actor $actor): void
    {
        $this->db->table('course_title_requests')->where(['id' => $id, 'brand_code' => $this->brandCode, 'status' => 'waiting'])
            ->update(['status' => 'removed', 'reason' => 'removed by staff', 'updated_at' => $this->clock->sql()]);
        if ($this->db->affectedRows() !== 1) {
            throw new InvalidArgumentException('Only a title that is still waiting can be removed.');
        }
        $this->audit->log($actor, 'generation.title_list_removed', 'title_list', $id, null, null);
    }

    public function hasWaiting(): bool
    {
        return $this->db->table('course_title_requests')->select('id')->where(['brand_code' => $this->brandCode, 'status' => 'waiting'])
            ->limit(1)->get()->getRowArray() !== null;
    }

    /** @return list<array> newest first, with the generated course's status; a duplicate also carries its original ("orig") */
    public const SORTS = ['' => 'Newest first', 'oldest' => 'Oldest first', 'title' => 'Title A–Z', 'title_desc' => 'Title Z–A', 'status' => 'Status', 'reason' => 'Reason'];

    public function rows(string $status = '', int $limit = 50, int $offset = 0, string $sort = '', string $q = ''): array
    {
        $b = $this->db->table('course_title_requests t')
            ->select('t.*, g.status AS gen_status, g.course_id')
            ->join('course_generations g', 'g.id = t.generation_id', 'left')
            ->where('t.brand_code', $this->brandCode);
        if ($status !== '') {
            $b->where('t.status', $status);
        }
        if (($q = trim($q)) !== '') {
            $b->like('t.title', mb_substr($q, 0, 100));
        }
        [$col, $dir] = match ($sort) {
            'oldest' => ['t.id', 'ASC'], 'title' => ['t.title', 'ASC'], 'title_desc' => ['t.title', 'DESC'], 'status' => ['t.status', 'ASC'], 'reason' => ['t.reason', 'ASC'],
            default => ['t.id', 'DESC'],
        };
        $rows = $b->orderBy($col, $dir)->orderBy('t.id', 'DESC')->limit($limit, $offset)->get()->getResultArray();

        // The original of each duplicate: the earliest row with the same title that was accepted.
        $norms = array_values(array_unique(array_column(array_filter($rows, static fn ($r) => $r['status'] === 'duplicate'), 'norm_title')));
        if ($norms !== []) {
            $orig = [];
            foreach ($this->db->table('course_title_requests t')->select('t.id, t.norm_title, t.status, t.generation_id, g.status AS gen_status, g.course_id')
                ->join('course_generations g', 'g.id = t.generation_id', 'left')
                ->where('t.brand_code', $this->brandCode)->whereIn('t.norm_title', $norms)->whereIn('t.status', ['waiting', 'starting', 'queued', 'removed'])
                ->orderBy('t.id')->get()->getResultArray() as $o) {
                $orig[$o['norm_title']] ??= $o;
            }
            foreach ($rows as &$r) {
                $r['orig'] = $r['status'] === 'duplicate' ? ($orig[$r['norm_title']] ?? null) : null;
            }
            unset($r);
        }

        return $rows;
    }

    public function countFor(string $status, string $q): int
    {
        $b = $this->db->table('course_title_requests')->where('brand_code', $this->brandCode);
        if ($status !== '') {
            $b->where('status', $status);
        }

        return $b->like('title', mb_substr(trim($q), 0, 100))->countAllResults();
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $out = ['waiting' => 0, 'queued' => 0, 'skipped' => 0, 'duplicate' => 0, 'removed' => 0];
        foreach ($this->db->table('course_title_requests')->select('status, COUNT(*) n')->where('brand_code', $this->brandCode)
            ->groupBy('status')->get()->getResultArray() as $r) {
            $out[$r['status']] = (int) $r['n'];
        }

        return $out;
    }

    private function count(string $status): int
    {
        return $this->db->table('course_title_requests')->where(['brand_code' => $this->brandCode, 'status' => $status])->countAllResults();
    }

    /**
     * The row this title would repeat: still waiting or starting, or started and its course not rejected or failed (those may be
     * asked for again). Null when the title is new.
     */
    private function original(string $norm, int $exceptId = 0): ?int
    {
        $row = $this->db->table('course_title_requests t')->select('t.id')
            ->join('course_generations g', 'g.id = t.generation_id', 'left')
            ->where(['t.brand_code' => $this->brandCode, 't.norm_title' => $norm, 't.id <>' => $exceptId])
            ->groupStart()
                ->whereIn('t.status', ['waiting', 'starting'])
                ->orGroupStart()->where('t.status', 'queued')->groupStart()->where('g.id IS NULL')->orWhereNotIn('g.status', ['rejected', 'failed'])->groupEnd()->groupEnd()
            ->groupEnd()
            ->orderBy('t.id')->limit(1)->get()->getRowArray();

        return $row ? (int) $row['id'] : null;
    }

    /**
     * The same person sending the same list again within a few minutes (a second click while the first is still being checked,
     * which can take up to a minute for a long list): refused as a whole, so nothing shows up twice.
     *
     * @param list<array{title: string}> $lines
     */
    private function assertNotRepeated(array $lines, int $areaId, Actor $actor): void
    {
        $last = $this->db->table('course_title_requests')->select('batch_uid, MIN(id) AS first_id, MIN(created_at) AS at')
            ->where(['brand_code' => $this->brandCode, 'created_by' => $actor->userId, 'area_id' => $areaId])
            ->where('created_at >=', $this->clock->sql(-self::REPEAT_SECONDS))
            ->groupBy('batch_uid')->orderBy('first_id', 'DESC')->limit(1)->get()->getRowArray();
        if (! $last) {
            return;
        }
        $before = array_column($this->db->table('course_title_requests')->select('norm_title')->where('batch_uid', $last['batch_uid'])
            ->orderBy('id')->get()->getResultArray(), 'norm_title');
        $now = array_map(static fn ($l) => mb_substr(TitleText::normalise($l['title']), 0, 255), $lines);
        // The earlier list may still be being saved: it is a repeat when what was saved so far starts this list.
        if ($before !== [] && count($before) <= count($now) && array_slice($now, 0, count($before)) === $before) {
            throw new InvalidArgumentException('This list was already added at ' . substr((string) $last['at'], 11, 8) . ' UTC'
                . ' (a long list takes up to a minute to check). Nothing was added twice; see the list on the right.');
        }
    }

    private function mark(int $id, string $status, ?string $reason, ?int $generationId): void
    {
        $this->db->table('course_title_requests')->where('id', $id)->update(['status' => $status,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 500), 'generation_id' => $generationId, 'updated_at' => $this->clock->sql()]);
    }
}
