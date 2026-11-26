<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Datacrest\Automation\Modules\AutoCourse\Content\ContentStyle;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
use Throwable;

/** Generated courses: list, content approval page, direct "write a specific course" (mode B). */
class Generations extends AutomationController
{
    protected const BASE = 'admin/automation/courses';

    private GenerationService $svc;

    public function initController(\CodeIgniter\HTTP\RequestInterface $request, \CodeIgniter\HTTP\ResponseInterface $response, \Psr\Log\LoggerInterface $logger)
    {
        parent::initController($request, $response, $logger);
        $this->svc = $this->s->generations();
    }

    public function index(): string
    {
        $f = ['status' => (string) $this->request->getGet('status'), 'area_id' => (int) $this->request->getGet('area_id'),
            'specialist' => (string) $this->request->getGet('specialist'), 'q' => trim((string) $this->request->getGet('q'))];
        $page = max(1, (int) $this->request->getGet('page'));
        $res  = $this->svc->search($f, $page);

        return $this->page('generations\list', ['filters' => $f, 'page' => $page, 'rows' => $res['rows'], 'total' => $res['total'],
            'counts' => $this->svc->statusCounts(), 'areas' => $this->s->analysis()->areaNames(), 'genLabels' => GenerationService::LABELS,
            'threshold' => (float) $this->c->settings()->get('auto_course.quality.threshold', 85)]);
    }

    /** Mode B: type a title → checks + estimate → confirm. */
    public function new(): string
    {
        return $this->page('generations\new', ['areas' => $this->s->analysis()->areas(), 'durations' => $this->s->recommendations()->durations(),
            'check' => null, 'old' => []]);
    }

    public function create(): RedirectResponse|string
    {
        $in = ['title' => (string) $this->request->getPost('title'), 'area_id' => (int) $this->request->getPost('area_id'),
            'duration' => (int) $this->request->getPost('duration'), 'audience' => (string) $this->request->getPost('audience'),
            'instructions' => (string) $this->request->getPost('instructions')];
        if ($this->request->getPost('confirm') !== '1') {
            return $this->page('generations\new', ['areas' => $this->s->analysis()->areas(), 'durations' => $this->s->recommendations()->durations(),
                'check' => $this->svc->checkDirect($in), 'old' => $in]);
        }
        try {
            $id = $this->svc->createDirect($in, $this->actor());

            return redirect()->to(site_url(self::BASE . '/' . $id))->with('success', 'Queued. The course is written in the background; this page shows the result when ready.');
        } catch (Throwable $e) {
            return $this->page('generations\new', ['areas' => $this->s->analysis()->areas(), 'durations' => $this->s->recommendations()->durations(),
                'check' => $this->svc->checkDirect($in) + ['error' => $this->safe($e)], 'old' => $in]);
        }
    }

    public function show(int $id): string
    {
        $g = $this->svc->find($id) ?? throw PageNotFoundException::forPageNotFound();
        $v = (int) ($this->request->getGet('v') ?: $g['current_version']);
        $content = $v > 0 ? $this->svc->content($id, $v) : null;
        $style   = ContentStyle::fromSettings($this->c->settings());
        $uid     = $this->userId();

        return $this->page('generations\show', [
            'g' => $g, 'content' => $content, 'shownVersion' => $v, 'style' => $style,
            'preview' => $content?->previewHtml($style), 'validation' => $this->svc->latestValidation($id),
            'versions' => $this->svc->versions($id), 'history' => $this->svc->history($id), 'genLabels' => GenerationService::LABELS,
            'areas' => $this->s->analysis()->areaNames(),
            'rec' => $g['recommendation_id'] ? $this->s->recommendations()->find((int) $g['recommendation_id']) : null,
            'canApprove' => $this->c->permissions()->has($uid, 'auto_course.approve_content'),
            'canGenerate' => $this->c->permissions()->has($uid, 'auto_course.generate'),
            'maxManual' => (int) $this->c->settings()->get('auto_course.generation.max_manual_revisions', 3),
            'publish' => $this->publishPanel($g),
        ]);
    }

    private function publishPanel(array $g): array
    {
        $p   = $this->s->publisher();
        $uid = $this->userId();

        return ['readiness' => $g['status'] === 'content_approved' ? $p->readiness() : [], 'pub' => $p->currentPublication((int) $g['id']),
            'pubs' => $p->publications((int) $g['id']), 'canPublish' => $this->c->permissions()->has($uid, 'auto_course.publish'),
            'canDownload' => (int) $g['current_version'] > 0 && ($this->c->permissions()->has($uid, 'auto_course.approve_content') || $this->c->permissions()->has($uid, 'auto_course.publish')),
            'autoPost' => $p->importer()->autoPost];
    }

    // ------------------------------------------------------------------ publishing (Milestone 4)

    public function send(int $id): RedirectResponse
    {
        return $this->act($id, fn () => $this->s->publisher()->send($id, $this->actor()), 'Queued for upload. The importer picks it up on its next run (about 15 minutes).');
    }

    public function withdraw(int $id): RedirectResponse
    {
        return $this->act($id, fn () => $this->s->publisher()->withdraw($id, $this->actor(), (string) $this->request->getPost('note')),
            'Withdrawn: the Word file is in the Drive bin and the course is back to "Content approved".');
    }

    public function recheck(int $id): RedirectResponse
    {
        return $this->act($id, fn () => $this->s->publisher()->recheck($id, false), 'Checked again (the course page itself is re-loaded by the background check).');
    }

    public function dates(int $id): RedirectResponse
    {
        try {
            $n = $this->s->publisher()->createDates($id, $this->actor());

            return redirect()->to(site_url(self::BASE . '/' . $id))->with('success', "{$n} date(s) created with the site's standard rules.");
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE . '/' . $id))->with('error', $this->safe($e));
        }
    }

    public function docx(int $id): \CodeIgniter\HTTP\ResponseInterface
    {
        $uid = $this->userId();
        if (! $this->c->permissions()->has($uid, 'auto_course.approve_content') && ! $this->c->permissions()->has($uid, 'auto_course.publish')) {
            throw PageNotFoundException::forPageNotFound();
        }
        $f = $this->s->publisher()->docx($id) ?? throw PageNotFoundException::forPageNotFound();

        return $this->response->setHeader('Content-Type', \Datacrest\Automation\Modules\AutoCourse\Publish\PublishService::DOCX_MIME)
            ->setHeader('Content-Disposition', 'attachment; filename="' . $f['name'] . '"')
            ->setHeader('X-Content-Type-Options', 'nosniff')->setBody($f['bytes']);
    }

    public function approve(int $id): RedirectResponse
    {
        return $this->act($id, fn () => $this->svc->approve($id, $this->actor(), (string) $this->request->getPost('note'), (string) $this->request->getPost('expert')),
            'Content approved.');
    }

    public function reject(int $id): RedirectResponse
    {
        return $this->act($id, fn () => $this->svc->reject($id, $this->actor(), (string) $this->request->getPost('note')),
            'Rejected. The recommendation is back in "Approved", so it can be generated again or rejected.');
    }

    public function revise(int $id): RedirectResponse
    {
        return $this->act($id, fn () => $this->svc->requestRevision($id, (string) $this->request->getPost('instructions'), $this->actor()),
            'Revision requested. The new version appears here in a few minutes.');
    }

    public function retry(int $id): RedirectResponse
    {
        return $this->act($id, fn () => $this->svc->retry($id, $this->actor()), 'Queued again.');
    }

    public function edit(int $id): RedirectResponse
    {
        $lines   = fn (string $k): array => array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $this->request->getPost($k))), 'strlen'));
        $modules = [];
        foreach ($lines('modules') as $line) {
            if (str_starts_with($line, '#')) {
                $modules[] = ['title' => trim(ltrim($line, '# ')), 'topics' => []];
            } elseif ($modules) {
                $modules[count($modules) - 1]['topics'][] = trim(ltrim($line, '-–• '));
            }
        }
        $fields = [
            'intro'             => array_values(array_filter(array_map('trim', preg_split('/\R\s*\R/', trim((string) $this->request->getPost('intro')))), 'strlen')),
            'target_audience'   => $lines('target_audience'),
            'objectives'        => $lines('objectives'),
            'learning_outcomes' => $lines('learning_outcomes'),
            'methodology'       => (string) $this->request->getPost('methodology'),
            'modules'           => $modules,
        ];
        try {
            $r   = $this->svc->edit($id, $fields, (int) $this->request->getPost('version'), $this->actor());
            $ok  = $r['validation']['mandatory_ok'] && $r['validation']['quality_score'] >= $r['validation']['threshold'];

            return redirect()->to(site_url(self::BASE . '/' . $id))->with($ok ? 'success' : 'warning',
                $ok ? 'Saved as a new version and re-checked.' : 'Saved as a new version, but it does not pass yet — see the checks below.');
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE . '/' . $id))->with('error', $this->safe($e));
        }
    }

    private function act(int $id, callable $fn, string $ok): RedirectResponse
    {
        try {
            $fn();

            return redirect()->to(site_url(self::BASE . '/' . $id))->with('success', $ok);
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE . '/' . $id))->with('error', $this->safe($e));
        }
    }
}
