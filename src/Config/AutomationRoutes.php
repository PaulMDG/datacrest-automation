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
            $view = ['filter' => ['adminauth', 'csrf', 'automation:auto_course.view']];
            $routes->get('/', 'Status::index', $view);

            // Recommended Courses (Milestone 2). Each action re-checks its own permission in the service layer.
            $routes->get('recommendations', 'Recommendations::index', $view);
            $routes->get('recommendations/new', 'Recommendations::new', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.recommend']]);
            $routes->post('recommendations/new', 'Recommendations::create', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.recommend']]);
            $routes->post('recommendations/bulk', 'Recommendations::bulk', $view);
            $routes->post('recommendations/generate', 'Recommendations::generate', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.generate']]);
            $routes->get('recommendations/(:num)', 'Recommendations::show/$1', $view);
            $routes->post('recommendations/(:num)/edit', 'Recommendations::edit/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.approve_recommendation']]);
            $routes->post('recommendations/(:num)/decide', 'Recommendations::decide/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.approve_recommendation']]);
        });
    }
}
