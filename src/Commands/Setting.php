<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Support\Actor;
use Throwable;

/** View and change automation settings for this brand (audited). Values are JSON: true, 2.5, "text", ["a"], {"k":1}. */
class Setting extends AutomationCommand
{
    protected $name        = 'automation:setting';
    protected $description = 'List, get, set or reset automation settings (values as JSON).';
    protected $usage       = "automation:setting list | get <key> | set <key> '<json>' | reset <key>";

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $s      = $this->c()->settings();
        $action = $params[0] ?? 'list';
        $key    = (string) ($params[1] ?? '');

        try {
            switch ($action) {
                case 'list':
                    foreach ($s->all() as $k => $v) {
                        CLI::write(str_pad($k, 42) . json_encode($v['value'], JSON_UNESCAPED_SLASHES) . ($v['source'] === 'saved' ? '' : '  (default)'));
                    }

                    return EXIT_SUCCESS;

                case 'get':
                    CLI::write(json_encode($s->get($key), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                    return EXIT_SUCCESS;

                case 'set':
                    $raw = $params[2] ?? null;
                    if ($key === '' || $raw === null) {
                        return $this->fail($this->usage);
                    }
                    $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                    $s->set($key, $value, Actor::cli());
                    CLI::write("{$key} = " . json_encode($value, JSON_UNESCAPED_SLASHES), 'green');

                    return EXIT_SUCCESS;

                case 'reset':
                    $s->unset($key, Actor::cli());
                    CLI::write("{$key} reset to default", 'green');

                    return EXIT_SUCCESS;
            }
        } catch (\JsonException) {
            return $this->fail('The value must be valid JSON, e.g. true, 2.5, "text", ["a@b.com"] — quote it for the shell.');
        } catch (Throwable $e) {
            return $this->fail($e->getMessage());
        }

        return $this->fail($this->usage);
    }
}
