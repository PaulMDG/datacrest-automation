<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\Controller;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Health\HealthCheck;

/** Read-only status page: module state, health checks, queue and recent audit entries. */
class Status extends Controller
{
    public function index(): string
    {
        $c       = Container::shared();
        $results = $c->health()->run(false);
        $userId  = (int) session()->get('userId');

        return view('templates/admin-header')
            . view('Datacrest\Automation\Views\status', [
                'brand'       => $c->config->brandName ?: $c->brandCode(),
                'results'     => $results,
                'overall'     => HealthCheck::worst($results),
                'audit'       => $c->audit()->recent(20),
                'permissions' => $c->permissions()->forUser($userId),
            ])
            . view('templates/admin-footer');
    }
}
