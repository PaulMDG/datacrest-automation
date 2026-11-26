<?php

namespace Datacrest\Automation\Tests\Support;

use Datacrest\Automation\Foundation\Google\SheetGateway;

/** The import sheet as an in-memory grid ("Courses" tab only), read like Sheets' formatted values. */
final class FakeSheet implements SheetGateway
{
    /** @var array<int, array<int, mixed>> row index (0 = header) => column index => value */
    public array $grid = [];

    public ?\Throwable $failReads = null;

    public int $reads = 0;

    public function values(string $spreadsheetId, string $range): array
    {
        $this->reads++;
        if ($this->failReads) {
            throw $this->failReads;
        }
        ksort($this->grid);
        $out = [];
        $max = $this->grid ? max(array_keys($this->grid)) : -1;
        for ($r = 0; $r <= $max; $r++) {
            $row = $this->grid[$r] ?? [];
            ksort($row);
            $line = [];
            $last = $row ? max(array_keys($row)) : -1;
            for ($c = 0; $c <= $last; $c++) {
                $v      = $row[$c] ?? '';
                $line[] = is_bool($v) ? ($v ? 'TRUE' : 'FALSE') : (string) $v;
            }
            $out[] = $line;
        }

        return $out;
    }

    public function write(string $a1, array $rows): void
    {
        [$tab, $cell] = explode('!', $a1) + [1 => 'A1'];
        if ($tab !== 'Courses') {
            return;
        }
        preg_match('/^([A-Z]+)(\d+)/', $cell, $m);
        $col0 = self::colIndex($m[1]);
        $row0 = (int) $m[2] - 1;
        foreach (array_values($rows) as $i => $vals) {
            foreach (array_values($vals) as $j => $v) {
                $this->grid[$row0 + $i][$col0 + $j] = $v;
            }
        }
    }

    public function clear(string $a1): void
    {
        [$tab, $range] = explode('!', $a1);
        if ($tab !== 'Courses') {
            return;
        }
        preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d*)$/', $range, $m);
        [$c0, $r0, $c1] = [self::colIndex($m[1]), (int) $m[2] - 1, self::colIndex($m[3])];
        foreach ($this->grid as $r => &$row) {
            if ($r < $r0) {
                continue;
            }
            for ($c = $c0; $c <= $c1; $c++) {
                unset($row[$c]);
            }
        }
        unset($row);
        $this->grid = array_filter($this->grid);
    }

    /** Sets one cell of the row whose hidden Key starts with "<fileId>#". */
    public function setByFile(string $fileId, int $col, mixed $value): void
    {
        foreach ($this->grid as $r => $row) {
            if ($r > 0 && str_starts_with((string) ($row[13] ?? ''), $fileId . '#')) {
                $this->grid[$r][$col] = $value;
            }
        }
    }

    private static function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }
}
