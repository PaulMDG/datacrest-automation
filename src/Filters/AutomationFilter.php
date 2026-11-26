<?php

namespace Datacrest\Automation\Filters;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Modules\ModuleUnavailableException;
use Datacrest\Automation\Foundation\Modules\PermissionDeniedException;

/**
 * Route filter for /admin/automation/*, used AFTER the site's own "adminauth" filter (staff login + same-site check).
 * Usage: 'filter' => 'automation:auto_course.view'
 *  - module off / not installed → 404 (the feature simply does not exist for visitors)
 *  - POST etc. also need the module not paused
 *  - missing permission → 403
 *  - 'automation:auto_course.settings,admin' → changes allowed while paused (the settings page must be able to resume)
 */
class AutomationFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $permission = (string) ($arguments[0] ?? 'auto_course.view');
        $module     = strtoupper((string) strstr($permission, '.', true));
        $userId     = (int) session()->get('userId');
        $c          = Container::shared();

        if ($c->brandCode() === '' || $userId <= 0) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            if ($request->getMethod() === 'GET' || ($arguments[1] ?? '') === 'admin') {
                $c->gate()->assertAvailable($module, $userId, $permission);
            } else {
                $c->gate()->assert($module, $userId, $permission);
            }
        } catch (ModuleUnavailableException $e) {
            if ($request->getMethod() !== 'GET' && $c->gate()->isAvailable($module)) {
                return service('response')->setStatusCode(409)->setBody('Automation is paused. Nothing was changed.');
            }

            throw PageNotFoundException::forPageNotFound();
        } catch (PermissionDeniedException) {
            return service('response')->setStatusCode(403)->setBody('You do not have permission for this automation page. Ask an administrator.');
        } catch (\Throwable $e) {
            log_message('error', '[automation] filter: ' . \Datacrest\Automation\Foundation\Support\Util::safeError($e, 500));

            throw PageNotFoundException::forPageNotFound(); // e.g. tables not installed yet
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return $response;
    }
}
