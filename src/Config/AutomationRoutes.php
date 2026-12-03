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
 * The permission prefix picks the module: auto_course.* → AUTO_COURSE, auto_seo_geo.* → AUTO_SEO_GEO.
 */
final class AutomationRoutes
{
    public static function register(RouteCollection $routes): void
    {
        $routes->group('admin/automation', ['namespace' => 'Datacrest\Automation\Controllers'], static function (RouteCollection $routes): void {
            $view = ['filter' => ['adminauth', 'csrf', 'automation:auto_course.view']];
            $routes->get('/', 'Overview::index', $view);
            $routes->get('health', 'Status::index', $view);

            // Reports (Milestone 5).
            $routes->get('pipeline', 'Overview::pipeline', $view);
            $routes->get('published', 'Overview::published', $view);
            $routes->get('costs', 'Overview::costs', $view);
            $routes->get('audit', 'Overview::audit', $view);

            // Settings, pause controls, permissions (Milestone 5) — usable while paused, so automation can be resumed.
            $set = ['filter' => ['adminauth', 'csrf', 'automation:auto_course.settings,admin']];
            $routes->get('settings', 'Settings::index', $set);
            $routes->post('settings', 'Settings::save', $set);
            $routes->post('settings/reset', 'Settings::reset', $set);
            $routes->post('settings/pause', 'Settings::pause', $set);
            $routes->post('settings/permissions', 'Settings::permissions', $set);

            // Recommended Courses (Milestone 2). Each action re-checks its own permission in the service layer.
            $routes->get('recommendations', 'Recommendations::index', $view);
            $routes->get('recommendations/new', 'Recommendations::new', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.recommend']]);
            $routes->post('recommendations/new', 'Recommendations::create', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.recommend']]);
            $routes->post('recommendations/bulk', 'Recommendations::bulk', $view);
            $routes->post('recommendations/generate', 'Recommendations::generate', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.generate']]);

            // Generated courses / content approval (Milestone 3).
            $gen = ['filter' => ['adminauth', 'csrf', 'automation:auto_course.generate']];
            $app = ['filter' => ['adminauth', 'csrf', 'automation:auto_course.approve_content']];
            $routes->get('courses', 'Generations::index', $view);
            $routes->get('courses/new', 'Generations::new', $gen);
            $routes->post('courses/new', 'Generations::create', $gen);
            $routes->get('courses/list', 'TitleList::index', $gen);
            $routes->post('courses/list', 'TitleList::add', $gen);
            $routes->post('courses/list/(:num)/remove', 'TitleList::remove/$1', $gen);
            $routes->get('courses/(:num)', 'Generations::show/$1', $view);
            $routes->post('courses/(:num)/approve', 'Generations::approve/$1', $app);
            $routes->post('courses/(:num)/reject', 'Generations::reject/$1', $app);
            $routes->post('courses/(:num)/edit', 'Generations::edit/$1', $app);
            $routes->post('courses/(:num)/revise', 'Generations::revise/$1', $gen);
            $routes->post('courses/(:num)/retry', 'Generations::retry/$1', $gen);

            // Publishing (Milestone 4).
            $pub = ['filter' => ['adminauth', 'csrf', 'automation:auto_course.publish']];
            $routes->post('courses/(:num)/send', 'Generations::send/$1', $pub);
            $routes->post('courses/(:num)/withdraw', 'Generations::withdraw/$1', $pub);
            $routes->post('courses/(:num)/recheck', 'Generations::recheck/$1', $pub);
            $routes->post('courses/(:num)/dates', 'Generations::dates/$1', $pub);
            $routes->get('courses/(:num)/docx', 'Generations::docx/$1', $view);
            // AI edits of courses already on the website, and bulk actions (3 Dec 2026).
            $routes->post('courses/(:num)/ai-edit', 'Generations::aiEdit/$1', $gen);
            $routes->post('courses/ai-edit', 'Generations::aiEditMany', $gen);
            $routes->post('courses/edits/(:num)/apply', 'Generations::applyEdit/$1', $pub);
            $routes->post('courses/edits/(:num)/undo', 'Generations::undoEdit/$1', $pub);
            $routes->post('courses/edits/(:num)/discard', 'Generations::discardEdit/$1', $gen);
            $routes->post('courses/list/bulk', 'TitleList::bulk', $gen);
            $routes->post('courses/list/(:num)/fix', 'TitleList::fix/$1', $gen);
            $routes->get('recommendations/(:num)', 'Recommendations::show/$1', $view);

            // AUTO_SEO_GEO (Phase Two, milestone S1): module AUTO_SEO_GEO and its own permissions.
            $routes->get('seo', 'Seo::index', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->post('seo/refresh', 'Seo::refresh', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.manage']]);
            $routes->post('seo/crawl', 'Seo::crawl', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.manage']]);
            $routes->get('seo/issues', 'Seo::issues', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->post('seo/issues/(:num)', 'Seo::issueStatus/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.manage']]);
            $routes->get('seo/crawlers', 'Seo::crawlers', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            // Duplicate-course workbench (S7): decisions are records only; approving needs auto_seo_geo.approve (re-checked in the action).
            $routes->get('seo/duplicates', 'Seo::duplicates', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->post('seo/duplicates/run', 'Seo::duplicatesRun', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.manage']]);
            // Bulk handling of safe same-address groups: the action re-checks decide / approve per step.
            $routes->get('seo/duplicates/bulk', 'Seo::bulk', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->post('seo/duplicates/bulk', 'Seo::bulkAction', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->get('seo/duplicates/(:num)', 'Seo::duplicate/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->post('seo/duplicates/(:num)', 'Seo::duplicateAction/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            // Change management (S4): apply / undo need auto_seo_geo.approve (re-checked in the action).
            $routes->get('seo/changes', 'Seo::changes', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->get('seo/changes/(:num)', 'Seo::change/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->post('seo/changes/(:num)', 'Seo::changeAction/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_seo_geo.view']]);
            $routes->post('recommendations/(:num)/edit', 'Recommendations::edit/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.approve_recommendation']]);
            $routes->post('recommendations/(:num)/decide', 'Recommendations::decide/$1', ['filter' => ['adminauth', 'csrf', 'automation:auto_course.approve_recommendation']]);
        });
    }
}
