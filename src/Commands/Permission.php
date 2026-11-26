<?php

namespace Datacrest\Automation\Commands;

use CodeIgniter\CLI\CLI;
use Datacrest\Automation\Foundation\Auth\PermissionService;
use Datacrest\Automation\Foundation\Support\Actor;
use Throwable;

/** Grant/revoke/list automation permissions (audited). Only staff accounts (userType 1/4) can be granted. */
class Permission extends AutomationCommand
{
    protected $name        = 'automation:permission';
    protected $description = 'List, grant or revoke automation permissions for staff users.';
    protected $usage       = 'automation:permission list | grant <userID> <permission> | revoke <userID> <permission> | known';

    public function run(array $params)
    {
        if (! $this->brandOrFail()) {
            return EXIT_ERROR;
        }
        $p      = $this->c()->permissions();
        $action = $params[0] ?? 'list';

        try {
            switch ($action) {
                case 'known':
                    foreach (PermissionService::PERMISSIONS as $k => $d) {
                        CLI::write(str_pad($k, 38) . $d);
                    }
                    CLI::write(str_pad('auto_course.*', 38) . 'All of the above');

                    return EXIT_SUCCESS;

                case 'list':
                    $rows = $p->holders();
                    if (! $rows) {
                        CLI::write('Nobody has an automation permission yet.');
                    }
                    foreach ($rows as $r) {
                        CLI::write("user {$r['user_id']}: {$r['permission']} (since {$r['created_at']} UTC)");
                    }

                    return EXIT_SUCCESS;

                case 'grant':
                case 'revoke':
                    $user = (int) ($params[1] ?? 0);
                    $perm = (string) ($params[2] ?? '');
                    if ($user <= 0 || $perm === '') {
                        return $this->fail("Usage: automation:permission {$action} <userID> <permission>");
                    }
                    $changed = $action === 'grant' ? $p->grant($user, $perm, Actor::cli()) : $p->revoke($user, $perm, Actor::cli());
                    CLI::write($changed ? ucfirst($action) . "ed {$perm} for user {$user}." : 'No change (already so).', 'green');

                    return EXIT_SUCCESS;
            }
        } catch (Throwable $e) {
            return $this->fail($e->getMessage());
        }

        return $this->fail($this->usage);
    }
}
