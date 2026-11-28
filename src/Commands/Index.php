<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Throwable;

/** Refreshes the catalogue index (reads courses/faculties only). Nightly: --full. */
class Index extends AutomationCommand
{
    protected $name        = 'automation:index';
    protected $description = 'Refresh the AUTO_COURSE catalogue index from the courses table (read-only on courses).';
    protected $usage       = 'automation:index [--full] [--areas] | --check "<title>" --area <facultyID>';
    protected $options     = ['--full' => 'Re-read every course and drop index rows of removed courses', '--areas' => 'Print the area coverage table',
        '--check' => 'Only show existing courses similar to this title (no refresh)', '--area' => 'Area for --check'];

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $s = AutoCourseServices::for($this->c());
        if (($title = CLI::getOption('check')) !== null) {
            $t = microtime(true);
            $r = $s->duplicates()->check((string) $title, (int) (CLI::getOption('area') ?? 0));
            CLI::write(sprintf('Verdict: %s (closest own-brand match %.0f%%, meaning check %s, %.2f s)', $r['verdict'], $r['max'], $r['meaning'], microtime(true) - $t), 'yellow');
            foreach ($r['matches'] as $m) {
                CLI::write(sprintf('  %3.0f%%  %-18s #%-6d %s  — %s', $m['score'], $m['source'], $m['id'], $m['title'], $m['reason']));
            }

            return EXIT_SUCCESS;
        }
        try {
            $t   = microtime(true);
            $res = $s->index()->refresh(CLI::getOption('full') !== null);
            foreach ($res as $brand => $r) {
                CLI::write(sprintf('%s: %d indexed, %d removed', $brand, $r['indexed'], $r['removed']), 'green');
            }
            $st = $s->index()->stats();
            CLI::write(sprintf('Index now: %d own courses, %d other-brand titles (%.1f s)', $st['own'], $st['other'], microtime(true) - $t));
            // Title vectors for the "same meaning" check (only new or renamed courses are sent to the AI).
            if ($s->embeddings()->enabled()) {
                $t = microtime(true);
                $e = $s->embeddings()->sync();
                CLI::write(sprintf('Meaning index: %d titles embedded in %d call(s), %d removed, $%.4f, %d left for the next run (%.1f s)',
                    $e['embedded'], $e['calls'], $e['removed'], $e['cost'], $e['remaining'], microtime(true) - $t), 'green');
            } else {
                CLI::write('Meaning index: off (setting auto_course.embeddings, and a price for ' . $s->embeddings()->model() . ' in ai.prices).');
            }
            if (CLI::getOption('areas') !== null) {
                foreach ($s->analysis()->areas() as $a) {
                    CLI::write(sprintf('%5d  %-60s %5d  (5d %d / 10d %d)', $a['area_id'], mb_substr($a['area'], 0, 60), $a['courses'], $a['d5'], $a['d10']));
                }
            }
        } catch (Throwable $e) {
            return $this->fail('Index failed: ' . $e->getMessage());
        }

        return EXIT_SUCCESS;
    }
}
