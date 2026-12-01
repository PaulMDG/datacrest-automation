<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Google\ServiceAccountAuth;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Foundation\Support\Util;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Publish\PublishService;
use Throwable;

/**
 * AUTO_COURSE publishing (Milestone 4):
 *   automation:publish --monitor              read the import sheet and move uploaded courses on (cron, every 15 min)
 *   automation:publish --check                configuration + read-only Google checks (folder access, sheet layout)
 *   automation:publish --send <id>            send an approved course (same checks as the button)
 *   automation:publish --recheck <id>         re-run the publication checks for one course
 *   automation:publish --setup-folder --yes   owner sign-in only: create the "AI generated courses" folder and
 *                                             share it (read-only) with the robot so the importer can read it
 */
class Publish extends AutomationCommand
{
    protected $name        = 'automation:publish';
    protected $description = 'AUTO_COURSE publishing: monitor imports, check the setup, send or re-check a course.';
    protected $usage       = 'automation:publish --monitor | --check | --send <id> | --recheck <id> | --setup-folder --yes';

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $svc = AutoCourseServices::for($this->c());
        $pub = $svc->publisher();
        try {
            if (CLI::getOption('monitor') !== null) {
                $r = $pub->monitor();
                if ($r['checked'] || $r['notes']) {
                    CLI::write(date('Y-m-d H:i:s') . " publish monitor: {$r['checked']} checked, {$r['published']} published, {$r['problems']} with problems, {$r['waiting']} waiting");
                    foreach ($r['notes'] as $n) {
                        CLI::write('  ' . $n);
                    }
                }

                return EXIT_SUCCESS;
            }
            if (($id = (int) (CLI::getOption('send') ?? 0)) > 0) {
                $pub->send($id, Actor::cli());
                CLI::write("Course #{$id} queued for upload. The worker (automation:work) uploads it.", 'green');

                return EXIT_SUCCESS;
            }
            if (($id = (int) (CLI::getOption('recheck') ?? 0)) > 0) {
                $ok     = $pub->recheck($id);
                $checks = json_decode((string) ($pub->currentPublication($id)['checks'] ?? ''), true);
                [$line, $failed] = self::recheckSummary($ok, is_array($checks) ? $checks : []);
                CLI::write("Course #{$id}: " . $line, $ok ? ($failed ? 'yellow' : 'green') : 'red');
                foreach ($failed as $f) {
                    CLI::write('  - ' . $f, 'yellow');
                }

                return EXIT_SUCCESS;
            }
            if (CLI::getOption('setup-folder') !== null) {
                return $this->setupFolder($svc);
            }
            if (CLI::getOption('check') !== null) {
                return $this->check($svc);
            }
        } catch (Throwable $e) {
            return $this->fail(Util::safeError($e, 400));
        }
        CLI::write('Usage: ' . $this->usage);

        return EXIT_ERROR;
    }

    /**
     * The --recheck result line plus one line per failed check. "Published" only needs the CRITICAL checks
     * (PublishService::CRITICAL), so the line never says "all checks pass" while an advisory one (fee, meta, FAQ,
     * page) has failed.
     *
     * @param list<array{key: string, label: string, ok: bool, detail: string}> $checks
     * @return array{0: string, 1: list<string>}
     */
    public static function recheckSummary(bool $ok, array $checks): array
    {
        $failed = [];
        foreach ($checks as $c) {
            if (! ($c['ok'] ?? false)) {
                $critical = in_array($c['key'] ?? '', PublishService::CRITICAL, true);
                $failed[] = ($critical ? 'CRITICAL ' : 'advisory ') . ($c['label'] ?? $c['key'] ?? '?') . ': ' . ($c['detail'] ?? '');
            }
        }
        $n = count($checks);
        if (! $ok) {
            return [$n ? 'not (yet) fully published, a critical check failed' : 'not (yet) fully published (no checks yet), see the course page', $failed];
        }
        if ($failed === []) {
            return ["published, all {$n} checks pass", []];
        }

        return ['published, all critical checks pass, but ' . count($failed) . ' advisory ' . (count($failed) === 1 ? 'check' : 'checks') . ' failed:', $failed];
    }

    private function check(AutoCourseServices $svc): int
    {
        $pub      = $svc->publisher();
        $problems = $pub->readiness();
        CLI::write('Upload method: ' . ($pub->uploadMode() ?: '(not set)') . '   folder: ' . ($pub->folderId() ?: '(not set)'));
        CLI::write('Importer scans: ' . (implode(', ', $svc->importer()->scannedFolders) ?: '(nothing configured)') . '   autoPost: ' . ($svc->importer()->autoPost ? 'on' : 'off'));
        foreach ($problems as $p) {
            CLI::write('  - ' . $p, 'yellow');
        }
        if ($drive = $pub->drive()) {
            try {
                $f = $drive->folder($pub->folderId());
                if ($f === null) {
                    CLI::write('  - Drive: the folder was not found or this account cannot see it.', 'red');
                } else {
                    CLI::write("  Drive: \"{$f['name']}\" " . ($f['driveId'] ? '(Shared Drive)' : '(My Drive)') . ', can add files: ' . ($f['canAddChildren'] ? 'yes' : 'NO'), $f['canAddChildren'] ? 'green' : 'red');
                }
            } catch (Throwable $e) {
                CLI::write('  - Drive: ' . Util::safeError($e, 200), 'red');
            }
        }
        $sheet = $pub->sheetRows();
        CLI::write($sheet['error'] === null ? '  Import sheet: layout matches the importer (' . count($sheet['byFile']) . ' files listed).' : '  - Import sheet: ' . $sheet['error'],
            $sheet['error'] === null ? 'green' : 'yellow');

        return $problems ? EXIT_ERROR : EXIT_SUCCESS;
    }

    private function setupFolder(AutoCourseServices $svc): int
    {
        $pub = $svc->publisher();
        if ($pub->uploadMode() !== 'oauth_owner') {
            return $this->fail('Only for automation.googleUploadMode = oauth_owner. In a Shared Drive, create the folder in Drive and add the robot as Content manager.');
        }
        if (CLI::getOption('yes') === null) {
            return $this->fail('This creates a folder in the owner\'s Drive and shares it with the robot (Viewer). Add --yes to go ahead.');
        }
        $drive = $pub->drive() ?? throw new \RuntimeException('The owner sign-in is not set up (bin/google-oauth-setup.php).');
        $robot = (new ServiceAccountAuth($svc->robotKeyFile(), [], new \Datacrest\Automation\Foundation\Ai\Http\CurlTransport()))->robotEmail();
        $name  = 'AI generated courses – ' . ($this->c()->config->brandName ?: $this->c()->brandCode());
        $f     = $drive->createFolder($name);
        $drive->share($f['id'], $robot, 'reader');
        CLI::write("Created \"{$f['name']}\" and shared it with the robot (Viewer).", 'green');
        CLI::write('Put this folder id in BOTH places, then run --check:');
        CLI::write("  .env:                        automation.generatedFolderId = {$f['id']}");
        CLI::write("  app/Config/CourseImport.php: public array \$extraFolderIds = ['{$f['id']}'];");

        return EXIT_SUCCESS;
    }
}
