<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Throwable;

/**
 * AUTO_SEO_GEO (Phase Two) from the command line.
 *   automation:seo                       status and URL counts
 *   automation:seo inventory             refresh the URL list now (module must be on and not paused)
 *   automation:seo inventory --dry-run   read the sitemap and tables, print the counts, write nothing (works while off)
 *   automation:seo inventory --scheduled for cron: runs only when "auto_seo_geo.inventory.schedule" is on
 *   automation:seo examples db_only|sitemap_only|gone
 *   automation:seo crawl [--scheduled]   nightly technical check (S2), run to the end in this process
 *   automation:seo logs [--file F] [--day Y-m-d]  crawler statistics from the access log (default: yesterday's rotated file)
 *   automation:seo issues [rule]         open issues by rule, or the URLs of one rule
 *   automation:seo duplicates [--scheduled]  duplicate-course search (S7): same address, same meaning; then counts
 */
class Seo extends AutomationCommand
{
    protected $name        = 'automation:seo';
    protected $description = 'AUTO_SEO_GEO: status, URL inventory and examples.';
    protected $usage       = 'automation:seo [status | inventory [--dry-run|--scheduled] | crawl [--scheduled] | logs [--file F] [--day D] | issues [rule] | duplicates [--scheduled] | bulk | changes [list | check ID | undo ID [--note T]] | examples db_only|sitemap_only|gone]';
    protected $options     = ['--dry-run' => 'Count only, write nothing', '--scheduled' => 'Cron mode: skip unless the nightly setting is on',
        '--file' => 'Access log to read (plain or .gz)', '--day' => 'Day to count (YYYY-MM-DD, server local date)'];

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $c   = $this->c();
        $inv = AutoSeoServices::for($c)->inventory();

        try {
            switch ($params[0] ?? 'status') {
                case 'inventory':
                    $dry = CLI::getOption('dry-run') !== null;
                    if (CLI::getOption('scheduled') !== null && ! $c->settings()->bool('auto_seo_geo.inventory.schedule')) {
                        return EXIT_SUCCESS; // nightly refresh is off: nothing to do, nothing to log
                    }
                    if (! $dry && ($why = $c->gate()->pausedReason(AutoSeoServices::MODULE))) {
                        return $this->fail("Not run: {$why}. Use --dry-run to only count.");
                    }
                    $r = $inv->run('cli', $dry);
                    $this->printStats($r['stats'], $dry);
                    if ($r['run_id']) {
                        CLI::write("Run #{$r['run_id']} saved.", 'green');
                    }

                    return EXIT_SUCCESS;

                case 'crawl':
                    if (CLI::getOption('scheduled') !== null && ! $c->settings()->bool('auto_seo_geo.crawl.schedule')) {
                        return EXIT_SUCCESS;
                    }
                    if ($why = $c->gate()->pausedReason(AutoSeoServices::MODULE)) {
                        return $this->fail("Not run: {$why}.");
                    }
                    $cr  = AutoSeoServices::for($c)->crawler();
                    $run = $cr->start('cli');
                    CLI::write("Crawl run #{$run} …");
                    while (! $cr->step($run, 60)) {
                        if ($c->gate()->pausedReason(AutoSeoServices::MODULE)) {
                            return $this->fail('Paused: the run stops here and continues with the next crawl.');
                        }
                        $st = json_decode((string) $c->db->table('seo_crawl_runs')->select('state')->where('id', $run)->get()->getRow('state'), true) ?: [];
                        CLI::write(sprintf('  %s: %d/%d pages, %d requests', $st['phase'] ?? '?', $st['pages_done'] ?? 0, $st['pages_total'] ?? 0, $st['requests'] ?? 0));
                    }
                    $r = $cr->runs(1)[0]['stats'] ?? [];
                    CLI::write(sprintf('Done: %d pages, %d requests, %d snapshots, %d links checked, %d new P0/P1 issues, %d closed.',
                        $r['pages'] ?? 0, $r['requests'] ?? 0, $r['snapshots'] ?? 0, $r['links_checked'] ?? 0, $r['new_issues'] ?? 0, $r['closed_issues'] ?? 0), 'green');
                    CLI::write('Open issues: ' . implode(', ', array_map(static fn ($k, $v) => "{$k} {$v}", array_keys($r['open'] ?? []), $r['open'] ?? [])));

                    return EXIT_SUCCESS;

                case 'logs':
                    $file = (string) (CLI::getOption('file') ?? '');
                    if ($file === '') {
                        $base = AutoSeoServices::for($c)->accessLog();
                        if ($base === '') {
                            return $this->fail('automation.seoAccessLog is not set in .env (crawler statistics are off).');
                        }
                        $file = is_file($base . '.1') ? $base . '.1' : $base . '.1.gz';
                    }
                    $day = (string) (CLI::getOption('day') ?? date('Y-m-d', strtotime('yesterday')));
                    $r   = AutoSeoServices::for($c)->logs()->aggregate($file, $day);
                    CLI::write("{$day}: {$r['lines']} lines read, {$r['matched']} crawler requests, {$r['rows']} rows saved.", 'green');
                    foreach (array_slice($r['bots'], 0, 12, true) as $b => $n) {
                        CLI::write(sprintf('  %-18s %8d', $b, $n));
                    }

                    return EXIT_SUCCESS;

                case 'duplicates':
                    if (CLI::getOption('scheduled') !== null && ! $c->settings()->bool('auto_seo_geo.duplicates.schedule')) {
                        return EXIT_SUCCESS;
                    }
                    if ($why = $c->gate()->pausedReason(AutoSeoServices::MODULE)) {
                        return $this->fail("Not run: {$why}.");
                    }
                    $df  = AutoSeoServices::for($c)->duplicates();
                    $run = $df->start('cli');
                    $t0  = microtime(true);
                    while (! $df->step($run, 60)) {
                        $st = json_decode((string) $c->db->table('seo_crawl_runs')->select('state')->where('id', $run)->get()->getRow('state'), true) ?: [];
                        CLI::write(sprintf('  %s: %d areas left, %d pairs so far', $st['phase'] ?? '?', count($st['areas'] ?? []), $st['pairs'] ?? 0));
                    }
                    $s = $df->runs(1)[0]['stats'] ?? [];
                    CLI::write(sprintf('Done in %.0f s: %d same-address groups, %d same-meaning groups (%d pairs ≥ %.2f among %d courses; %d of %d pairs needed the full comparison), %d gone.',
                        microtime(true) - $t0, $s['slug_groups'] ?? 0, $s['meaning_groups'] ?? 0, $s['pairs'] ?? 0, $s['threshold'] ?? 0, $s['courses'] ?? 0,
                        $s['full_comparisons'] ?? 0, $s['compared'] ?? 0, $s['gone'] ?? 0), 'green');
                    foreach (AutoSeoServices::for($c)->decisions()->counts() as $kind => $by) {
                        CLI::write("  {$kind}: " . implode(', ', array_map(static fn ($k, $v) => "{$k} {$v['groups']} ({$v['courses']} courses)", array_keys($by), $by)));
                    }

                    return EXIT_SUCCESS;

                case 'bulk':
                    // Read-only preview of the bulk steps for safe same-address groups (acting is done in the admin).
                    $b = AutoSeoServices::for($c)->bulk();
                    foreach (['decide', 'approve', 'apply'] as $step) {
                        $r = $b->review($step);
                        CLI::write(sprintf('%-8s %5d safe group(s), %5d hidden course(s) to unpublish, %4d left for a person', $step, count($r['safe']), $r['courses'], count($r['skipped'])));
                        $why = array_count_values(array_column($r['skipped'], 'reason'));
                        arsort($why);
                        foreach (array_slice($why, 0, 6, true) as $reason => $n) {
                            CLI::write(sprintf('           %4d × %s', $n, $reason));
                        }
                    }
                    CLI::write('Room today: ' . AutoSeoServices::for($c)->changes()->roomToday() . ' course(s).');

                    return EXIT_SUCCESS;

                case 'changes':
                    $s  = AutoSeoServices::for($c);
                    $ch = $s->changes();
                    $id = (int) ($params[2] ?? 0);
                    switch ($params[1] ?? 'list') {
                        case 'check':
                            foreach ($ch->check($id, $s->pageClient(), $s->origin()) as $r) {
                                CLI::write(sprintf('%s  %-60s expected %-40s got %s', $r['ok'] ? 'OK ' : 'BAD', $r['path'], $r['expect'], $r['got']), $r['ok'] ? 'green' : 'red');
                            }

                            return EXIT_SUCCESS;
                        case 'undo':
                            $r = $ch->undo($id, (string) (CLI::getOption('note') ?? 'undone from the command line'), \Datacrest\Automation\Foundation\Support\Actor::cli());
                            CLI::write("Change #{$r['id']} undone: " . count($r['versions']) . ' step(s) reverted.', 'green');

                            return EXIT_SUCCESS;
                        default:
                            $n = $ch->counts();
                            CLI::write("{$n['applied']} applied, {$n['reverted']} undone, {$n['rules']} active address rules, {$n['unpublished_today']} unpublished today.");
                            foreach ($ch->list('', 1, 30)['rows'] as $r) {
                                CLI::write(sprintf('#%-5d %-8s %s  %s', $r['id'], $r['status'], substr((string) $r['applied_at'], 0, 16), $r['summary']));
                            }

                            return EXIT_SUCCESS;
                    }
                    // no break
                case 'issues':
                    $is = AutoSeoServices::for($c)->issues();
                    if (isset($params[1])) {
                        foreach ($is->list((string) $params[1], 'open', 50) as $i) {
                            CLI::write(sprintf('%s  %s  %s', $i['severity'], $i['path'] ?? ($i['evidence']['scope'] ?? 'site'), mb_substr(json_encode($i['evidence'], JSON_UNESCAPED_SLASHES), 0, 160)));
                        }

                        return EXIT_SUCCESS;
                    }
                    foreach ($is->groups() as $g) {
                        CLI::write(sprintf('%s %5d  %-22s %s', $g['severity'], $g['n'], $g['rule'], \Datacrest\Automation\Modules\AutoSeo\Crawl\PageRules::RULES[$g['rule']][1] ?? ''));
                    }

                    return EXIT_SUCCESS;

                case 'examples':
                    $gap = (string) ($params[1] ?? 'db_only');
                    if (! in_array($gap, ['db_only', 'sitemap_only', 'gone'], true)) {
                        return $this->fail('Choose db_only, sitemap_only or gone.');
                    }
                    foreach ($inv->examples($gap, 50) as $u) {
                        CLI::write(sprintf('%-7s %-8s %s', $u['url_type'], $u['ref_id'] ?? '', $u['path']));
                    }

                    return EXIT_SUCCESS;

                case 'status':
                    $why = $c->gate()->pausedReason(AutoSeoServices::MODULE);
                    CLI::write('AUTO_SEO_GEO: ' . ($why ?? 'ON and running'), $why ? 'yellow' : 'green');
                    $s = $inv->summary();
                    CLI::write(sprintf('%-8s %8s %8s %10s %13s', 'type', 'total', 'both', 'db only', 'sitemap only'));
                    foreach ($s['by_type'] as $t => $n) {
                        CLI::write(sprintf('%-8s %8d %8d %10d %13d', $t, $n['total'], $n['both'], $n['db_only'], $n['sitemap_only']));
                    }
                    CLI::write("Gone (no longer listed or published): {$s['gone']}");
                    foreach (array_slice($s['runs'], 0, 3) as $r) {
                        CLI::write("Run #{$r['id']} {$r['status']} {$r['started_at']} UTC ({$r['trigger_by']})" . ($r['error'] ? ' — ' . $r['error'] : ''));
                    }

                    return EXIT_SUCCESS;

                default:
                    return $this->fail($this->usage);
            }
        } catch (Throwable $e) {
            return $this->fail('Failed: ' . \Datacrest\Automation\Foundation\Support\Util::safeError($e, 500));
        }
    }

    private function printStats(array $s, bool $dry): void
    {
        $m = $s['sitemap'];
        CLI::write(($dry ? 'DRY RUN (nothing written). ' : '') . "Sitemap: {$m['files']} file(s), {$m['urls']} URLs, {$m['duplicates']} duplicates, {$m['foreign_host']} on another host.");
        CLI::write(sprintf('%-8s %8s %10s %13s', 'type', 'both', 'db only', 'sitemap only'));
        foreach ($s['by_type'] as $t => $n) {
            CLI::write(sprintf('%-8s %8d %10d %13d', $t, $n['both'], $n['db_only'], $n['sitemap_only']));
        }
        CLI::write("Total URLs: {$s['total']}" . (isset($s['new']) ? ", new {$s['new']}, gone {$s['gone']}" : '') . " ({$s['seconds']} s)");
    }
}
