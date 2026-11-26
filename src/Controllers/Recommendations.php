<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Foundation\Modules\ModuleUnavailableException;
use Datacrest\Automation\Foundation\Modules\PermissionDeniedException;
use Datacrest\Automation\Foundation\Support\Actor;
use Datacrest\Automation\Modules\AutoCourse\AutoCourseServices;
use Datacrest\Automation\Modules\AutoCourse\Recommend\RecommendationService;
use Datacrest\Automation\Modules\AutoCourse\Recommend\StatusMachine;
use InvalidArgumentException;
use Throwable;

/**
 * Recommended Courses approval centre. Routes sit behind adminauth + csrf + the automation filter; every action
 * is checked again (module state + permission) inside RecommendationService.
 */
class Recommendations extends Controller
{
    private const BASE = 'admin/automation/recommendations';

    private Container $c;
    private AutoCourseServices $s;
    private RecommendationService $svc;

    public function initController(\CodeIgniter\HTTP\RequestInterface $request, \CodeIgniter\HTTP\ResponseInterface $response, \Psr\Log\LoggerInterface $logger)
    {
        parent::initController($request, $response, $logger);
        helper(['form', 'url']);
        $this->c   = Container::shared();
        $this->s   = AutoCourseServices::for($this->c);
        $this->svc = $this->s->recommendations();
    }

    public function index(): string
    {
        $f = [
            'status'    => (string) $this->request->getGet('status'),
            'area_id'   => (int) $this->request->getGet('area_id'),
            'min_score' => (string) $this->request->getGet('min_score'),
            'source'    => (string) $this->request->getGet('source'),
            'q'         => trim((string) $this->request->getGet('q')),
        ];
        $page   = max(1, (int) $this->request->getGet('page'));
        $result = $this->svc->search($f, $page, 50);

        return $this->page('list', [
            'filters'   => $f,
            'page'      => $page,
            'rows'      => $result['rows'],
            'total'     => $result['total'],
            'counts'    => $this->svc->statusCounts(),
            'areas'     => $this->s->analysis()->areaNames(),
            'requests'  => $this->svc->recentRequests(8),
            'generationAvailable' => $this->svc->generationAvailable(),
        ]);
    }

    public function new(): string
    {
        return $this->page('new', [
            'areas'      => $this->s->analysis()->areas(),
            'durations'  => $this->svc->durations(),
            'audiences'  => (array) $this->c->settings()->get('auto_course.brand.audiences', []),
            'industries' => (array) $this->c->settings()->get('auto_course.brand.priority_industries', []),
            'maxCount'   => (int) $this->c->settings()->get('auto_course.limits.max_per_request', 10),
            'usedToday'  => $this->svc->createdToday(),
            'dailyLimit' => (int) $this->c->settings()->get('auto_course.limits.recommendations_per_day', 50),
            'old'        => session()->getFlashdata('old') ?? [],
        ]);
    }

    public function create(): RedirectResponse
    {
        $in = [
            'mode'         => (string) $this->request->getPost('mode'),
            'area_id'      => (int) $this->request->getPost('area_id'),
            'count'        => (int) $this->request->getPost('count'),
            'duration'     => (int) $this->request->getPost('duration'),
            'audience'     => (string) $this->request->getPost('audience'),
            'industry'     => (string) $this->request->getPost('industry'),
            'instructions' => (string) $this->request->getPost('instructions'),
        ];
        try {
            $ids = $this->svc->request($in, $this->actor(), $in['mode'] === 'gap' ? 'gap' : 'manual');
        } catch (InvalidArgumentException|ModuleUnavailableException|PermissionDeniedException $e) {
            return redirect()->to(site_url(self::BASE . '/new'))->with('error', $e->getMessage())->with('old', $in);
        }

        return redirect()->to(site_url(self::BASE))->with('success', 'Request queued (job ' . implode(', ', $ids) . '). New recommendations appear here within a few minutes.');
    }

    public function show(int $id): string
    {
        $row = $this->svc->find($id) ?? throw PageNotFoundException::forPageNotFound();
        $uid = $this->userId();

        return $this->page('show', [
            'r'         => $row,
            'history'   => $this->svc->history($id),
            'areas'     => $this->s->analysis()->areaNames(),
            'durations' => $this->svc->durations(),
            'actions'   => StatusMachine::actionsFor($row['status']),
            'canDecide' => $this->c->permissions()->has($uid, 'auto_course.approve_recommendation'),
            'canRegenerate' => $this->c->permissions()->has($uid, 'auto_course.recommend'),
            'editable'  => in_array($row['status'], ['pending_review', 'deferred', 'duplicate'], true),
        ]);
    }

    public function edit(int $id): RedirectResponse
    {
        try {
            $res = $this->svc->edit($id, [
                'title'                   => (string) $this->request->getPost('title'),
                'area_id'                 => (int) $this->request->getPost('area_id'),
                'duration'                => (int) $this->request->getPost('duration'),
                'target_audience'         => (string) $this->request->getPost('target_audience'),
                'industry'                => (string) $this->request->getPost('industry'),
                'generation_instructions' => (string) $this->request->getPost('generation_instructions'),
            ], (int) $this->request->getPost('version'), $this->actor());
            $msg = 'Saved and re-checked.' . ($res['warnings'] ? ' ' . implode(' ', $res['warnings']) : '');

            return redirect()->to(site_url(self::BASE . '/' . $id))->with($res['warnings'] ? 'warning' : 'success', $msg);
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE . '/' . $id))->with('error', $this->safe($e));
        }
    }

    public function decide(int $id): RedirectResponse
    {
        $action = (string) $this->request->getPost('action');
        try {
            if ($action === 'regenerate') {
                $r = $this->svc->regenerate([$id], $this->actor());
                $msg = $r['queued'] ? 'A replacement is being generated; this one will be rejected when it arrives.' : implode(' ', $r['skipped']);

                return redirect()->to(site_url(self::BASE . '/' . $id))->with($r['queued'] ? 'success' : 'error', $msg);
            }
            $r = $this->svc->decide([$id], $action, $this->actor(), (string) $this->request->getPost('note'));
            if ($r['failed']) {
                return redirect()->to(site_url(self::BASE . '/' . $id))->with('error', implode(' ', $r['failed']));
            }

            return redirect()->to(site_url(self::BASE . '/' . $id))->with('success', 'Done: ' . str_replace('_', ' ', $action) . '.'
                . ($r['queued_generation'] ? ' Course generation was queued automatically.' : ''));
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE . '/' . $id))->with('error', $this->safe($e));
        }
    }

    public function bulk(): RedirectResponse
    {
        $ids    = array_slice(array_map('intval', (array) $this->request->getPost('ids')), 0, 200);
        $action = (string) $this->request->getPost('action');
        $back   = redirect()->to(site_url(self::BASE) . $this->backQuery());
        if (! $ids) {
            return $back->with('error', 'Tick at least one recommendation.');
        }
        try {
            if ($action === 'regenerate') {
                $r = $this->svc->regenerate($ids, $this->actor());

                return $back->with('success', count($r['queued']) . ' replacement(s) queued' . ($r['skipped'] ? '; ' . count($r['skipped']) . ' skipped (wrong status)' : '') . '.');
            }
            if (! in_array($action, ['approve', 'reject', 'defer'], true)) {
                return $back->with('error', 'Choose an action.');
            }
            $r   = $this->svc->decide($ids, $action, $this->actor(), (string) $this->request->getPost('note'));
            $msg = count($r['done']) . ' updated';
            if ($r['failed']) {
                $msg .= '; ' . count($r['failed']) . ' not changed: ' . implode(' ', array_slice($r['failed'], 0, 5));
            }

            return $back->with($r['failed'] ? 'warning' : 'success', $msg . '.');
        } catch (Throwable $e) {
            return $back->with('error', $this->safe($e));
        }
    }

    public function generate(): RedirectResponse
    {
        $ids = array_slice(array_map('intval', (array) $this->request->getPost('ids')), 0, 50);
        try {
            $r = $this->svc->queueGeneration($ids, $this->actor());

            return redirect()->to(site_url(self::BASE . '?status=queued_for_generation'))->with('success', count($r['queued']) . ' course(s) queued for generation.');
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE . '?status=approved'))->with('error', $this->safe($e));
        }
    }

    private function page(string $view, array $data): string
    {
        $uid  = $this->userId();
        $data += [
            'base'    => self::BASE,
            'labels'  => StatusMachine::LABELS,
            'flash'   => ['success' => session()->getFlashdata('success'), 'warning' => session()->getFlashdata('warning'), 'error' => session()->getFlashdata('error')],
            'can'     => static fn (string $p): bool => Container::shared()->permissions()->has($uid, $p),
            'brand'   => $this->c->config->brandName ?: $this->c->brandCode(),
            'paused'  => ! $this->c->gate()->isOperational('AUTO_COURSE'),
        ];

        return view('templates/admin-header')
            . view('Datacrest\Automation\Views\recommendations\_nav', $data)
            . view('Datacrest\Automation\Views\recommendations\\' . $view, $data)
            . view('templates/admin-footer');
    }

    private function actor(): Actor
    {
        return Actor::user($this->userId(), $this->request->getIPAddress());
    }

    private function userId(): int
    {
        return (int) session()->get('userId');
    }

    private function backQuery(): string
    {
        $q = (string) $this->request->getPost('back');

        return preg_match('/^\?[A-Za-z0-9_=&%+.\-]*$/', $q) ? $q : '';
    }

    /** Messages from our own exceptions are written for admins; anything unexpected is logged and shown generically. */
    private function safe(Throwable $e): string
    {
        if ($e instanceof InvalidArgumentException || $e instanceof \Datacrest\Automation\Modules\AutoCourse\Recommend\TransitionException
            || $e instanceof ModuleUnavailableException || $e instanceof PermissionDeniedException) {
            return $e->getMessage();
        }
        log_message('error', '[automation] ' . get_class($e) . ': ' . $e->getMessage());

        return 'Something went wrong; nothing was changed. The error was logged.';
    }
}
