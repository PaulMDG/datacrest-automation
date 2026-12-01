<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Modules\ModuleUnavailableException;
use Datacrest\Automation\Foundation\Modules\PermissionDeniedException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Recommend\StatusMachine;
use Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/** Shared page frame, actor and error handling for the AUTO_COURSE admin pages. */
abstract class AutomationController extends Controller
{
    protected const BASE = 'admin/automation/recommendations';

    protected Container $c;
    protected AutoCourseServices $s;

    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        parent::initController($request, $response, $logger);
        helper(['form', 'url']);
        $this->c = Container::shared();
        $this->s = AutoCourseServices::for($this->c);
    }

    protected function page(string $view, array $data): string
    {
        $uid  = $this->userId();
        $data += [
            'base'    => static::BASE,
            'labels'  => StatusMachine::LABELS,
            'flash'   => ['success' => session()->getFlashdata('success'), 'warning' => session()->getFlashdata('warning'), 'error' => session()->getFlashdata('error')],
            'can'     => static fn (string $p): bool => Container::shared()->permissions()->has($uid, $p),
            'brand'   => $this->c->config->brandName ?: $this->c->brandCode(),
            'paused'  => ! $this->c->gate()->isOperational('AUTO_COURSE'),
            'seo'     => $this->c->gate()->isAvailable('AUTO_SEO_GEO') && $this->c->permissions()->has($uid, 'auto_seo_geo.view'),
        ];

        return view('templates/admin-header')
            . view('Datacrest\Automation\Views\recommendations\_nav', $data)
            . '<div class="dc-auto">' . view('Datacrest\Automation\Views\\' . $view, $data) . '</div>'
            . view('Datacrest\Automation\Views\_ui')
            . view('templates/admin-footer');
    }

    protected function actor(): Actor
    {
        return Actor::user($this->userId(), $this->request->getIPAddress());
    }

    protected function userId(): int
    {
        return (int) session()->get('userId');
    }

    /** Messages from our own exceptions are written for admins; anything unexpected is logged and shown generically. */
    protected function safe(Throwable $e): string
    {
        if ($e instanceof InvalidArgumentException || $e instanceof TransitionException
            || $e instanceof ModuleUnavailableException || $e instanceof PermissionDeniedException) {
            return $e->getMessage();
        }
        log_message('error', '[automation] ' . \Datacrest\Automation\Foundation\Support\Util::safeError($e, 1000));

        return 'Something went wrong; nothing was changed. The error was logged.';
    }
}
