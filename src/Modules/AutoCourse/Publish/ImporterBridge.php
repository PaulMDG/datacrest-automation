<?php

namespace Datacrest\Automation\Modules\AutoCourse\Publish;

use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Everything AUTO_COURSE needs to know about the site's existing Google Sheet importer, read from the importer
 * itself (its config, column list, status texts and title/area rules) so the two can never drift apart.
 * Read-only: nothing here changes the importer, its sheet or its folders.
 */
final class ImporterBridge
{
    /**
     * @param list<string> $scannedFolders every Drive folder the importer reads (main folder + extraFolderIds)
     */
    public function __construct(
        private readonly BaseConnection $db,
        public readonly string $spreadsheetId,
        public readonly array $scannedFolders,
        public readonly bool $autoPost,
        private readonly string $importerClass = 'App\Libraries\CourseImporter',
    ) {
    }

    /** From the site's Config\CourseImport (trusted configuration). */
    public static function fromSite(BaseConnection $db): self
    {
        $cfg = class_exists(\Config\CourseImport::class) ? config('CourseImport') : null;
        if ($cfg === null) {
            return new self($db, '', [], false);
        }
        $folders = array_merge([(string) ($cfg->docsFolderId ?? '')], array_map('strval', (array) ($cfg->extraFolderIds ?? [])));

        return new self($db, (string) ($cfg->spreadsheetId ?? ''), array_values(array_unique(array_filter($folders))), (bool) ($cfg->autoPost ?? false));
    }

    public function available(): bool
    {
        return class_exists($this->importerClass) && defined($this->importerClass . '::COLUMNS');
    }

    public function scans(string $folderId): bool
    {
        return $folderId !== '' && in_array($folderId, $this->scannedFolders, true);
    }

    /** @return array<int, string> facultyID => name, decoded exactly as the import command does */
    public function areas(): array
    {
        $out = [];
        foreach ($this->db->table('faculties')->select('facultyID, facultyName')->orderBy('facultyName')->get()->getResultArray() as $a) {
            $out[(int) $a['facultyID']] = trim(html_entity_decode((string) $a['facultyName'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $out;
    }

    public function matchArea(string $heading): string
    {
        return ($this->importerClass)::matchArea($heading, $this->areas());
    }

    /** The importer's own duplicate rule (same normalised title or same slug). Returns the existing courseID. */
    public function existingCourse(string $title): ?int
    {
        $c    = $this->importerClass;
        $norm = $c::normalise($title);
        $slug = $c::slug($title);
        $hit  = $this->db->table('courses')->select('courseID')->groupStart()->where('slug', $slug)->orWhere('courseName', $title)->groupEnd()->get()->getRow();
        if ($hit) {
            return (int) $hit->courseID;
        }
        foreach ($this->db->table('courses')->select('courseID, courseName')->get()->getResultArray() as $r) {
            if ($c::normalise((string) $r['courseName']) === $norm) {
                return (int) $r['courseID'];
            }
        }

        return null;
    }

    /** @return list<string> the importer's blocking title/duration rules */
    public function titleProblems(string $title, int $days): array
    {
        $c = $this->importerClass;
        $p = $c::blockingIssues([], $title);
        if (! in_array($days, [5, 10], true)) {
            $p[] = 'the importer only accepts 5 or 10 day courses';
        }

        return $p;
    }

    public function courseFee(int $days): ?int
    {
        try {
            return (int) ($this->importerClass)::courseFee($days);
        } catch (Throwable) {
            return null;
        }
    }

    public function sheetRange(): string
    {
        $c = $this->importerClass;

        return $c::TAB . '!A1:' . $c::colLetter(count($c::COLUMNS) - 1);
    }

    /**
     * Checks the header row is exactly the importer's layout (compatibility check before any row is trusted) and
     * returns the rows keyed by the importer's column names.
     *
     * @param list<list<string>> $values
     *
     * @return array{ok: bool, error: ?string, rows: list<array<string, string>>}
     */
    public function parseSheet(array $values): array
    {
        $c    = $this->importerClass;
        $keys = array_keys($c::COLUMNS);
        $want = array_values($c::COLUMNS);
        $head = array_map(static fn ($v): string => trim((string) $v), $values[0] ?? []);
        if (! in_array($head[0] ?? '', ['Hold', 'Approve'], true)) {
            return ['ok' => false, 'error' => 'The import sheet header does not start with Hold/Approve; the layout may have changed.', 'rows' => []];
        }
        for ($i = 1, $n = count($want); $i < $n; $i++) {
            if (($head[$i] ?? '') !== $want[$i]) {
                return ['ok' => false, 'error' => sprintf('Import sheet column %s is "%s", expected "%s"; not reading it until the layout is checked.',
                    $c::colLetter($i), mb_substr($head[$i] ?? '', 0, 40), $want[$i]), 'rows' => []];
            }
        }
        $rows = [];
        foreach (array_slice($values, 1) as $v) {
            $row = [];
            foreach ($keys as $i => $k) {
                $row[$k] = trim((string) ($v[$i] ?? ''));
            }
            if ($row['key'] !== '') {
                $rows[] = $row;
            }
        }

        return ['ok' => true, 'error' => null, 'rows' => $rows];
    }

    /**
     * What a sheet row means for an uploaded course.
     *
     * @return array{state: string, label: string}  state: added | waiting | held | needs_tick | problem
     */
    public function interpret(array $row): array
    {
        $c       = $this->importerClass;
        $status  = $row['status'];
        $ticked  = in_array(strtoupper($row['approve']), ['TRUE', '1', 'YES'], true);
        $label   = $status . ($row['notes'] !== '' ? ' — ' . $row['notes'] : '');

        return match (true) {
            $status === $c::ST_ADDED && (int) $row['courseId'] > 0 => ['state' => 'added', 'label' => $label],
            $status === $c::ST_NEW_AUTO && $ticked                  => ['state' => 'held', 'label' => 'Held in the sheet (Hold is ticked)'],
            $status === $c::ST_NEW_AUTO                             => ['state' => 'waiting', 'label' => $label],
            $status === $c::ST_NEW && ! $ticked                     => ['state' => 'needs_tick', 'label' => 'Waiting for someone to tick Approve in the import sheet'],
            $status === $c::ST_NEW                                  => ['state' => 'waiting', 'label' => $label],
            default                                                  => ['state' => 'problem', 'label' => $label],
        };
    }
}
