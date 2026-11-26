<?php

namespace Datacrest\Automation\Config;

use CodeIgniter\Router\RouteCollection;

/**
 * Called explicitly from each site's app/Config/Routes.php (this module deliberately has no auto-discovered
 * Config/Routes.php, so adding the namespace alone never exposes routes):
 *
 *   \Datacrest\Automation\Config\AutomationRoutes::register($routes);
 *
 * Filters: site "adminauth" (staff login) → "csrf" (these routes only) → "automation:<permission>".
 */
final class AutomationRoutes
{
    public static function register(RouteCollection $routes): void
    {
        $routes->group('admin/automation', ['namespace' => 'Datacrest\Automation\Controllers'], static function (RouteCollection $routes): void {
            $routes->get('/', 'Status::index', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.view']]);
        });
    }
}
