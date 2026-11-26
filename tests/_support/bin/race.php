<?php

/**
 * Child process for ConcurrencyTest: a separate PHP process with its own DB connection, as a second worker or a
 * second staff click would be. Waits for a barrier file so all children start together, then prints JSON.
 *   race.php <barrier> budget <n> | claim | queue <recommendationId>
 */
[$self, $barrier, $mode] = $argv + [null, null, null];
require __DIR__ . '/../../bootstrap.php';

use Datacrest\Automation\Config\Automation;
use Datacrest\Automation\Foundation\Ai\AiRequest;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Tests\Support\FakeAiProvider;

$cfg            = new Automation();
$cfg->brandCode = 'SFA';
$cfg->brandName = 'Skills for Africa';
$cfg->timezone  = 'Africa/Nairobi';
$c = new Container(db_connect('tests', false), $cfg, new Datacrest\Automation\Foundation\Support\Clock(), new FakeAiProvider(),
    static fn () => true, static fn (int $id): bool => in_array($id, [1, 2], true));

for ($i = 0; ! is_file($barrier) && $i < 2000; $i++) {
    usleep(5000);
}

$out = [];
try {
    switch ($mode) {
        case 'budget':
            for ($n = 0; $n < (int) $argv[3]; $n++) {
                try {
                    $out[] = ['ok' => $c->budget()->reserve(new AiRequest('auto_course.generate', 'v1', 's', 'u', 'x', [], 32000), 'gpt-test')];
                } catch (Throwable $e) {
                    $out[] = ['error' => get_class($e), 'msg' => mb_substr($e->getMessage(), 0, 160)];
                }
            }
            break;
        case 'claim':
            while ($job = $c->queue()->claim('race-' . getmypid())) {
                $out[] = $job->id;
                usleep(2000);
                $c->queue()->complete($job, []);
            }
            break;
        case 'queue':
            $r     = AutoCourseServices::for($c)->recommendations()->queueGeneration([(int) $argv[3]], Actor::user(1));
            $out[] = ['queued' => $r['queued'], 'failed' => array_keys($r['failed'])];
            break;
    }
} catch (Throwable $e) {
    $out[] = ['fatal' => get_class($e) . ': ' . $e->getMessage()];
}
echo json_encode($out);
