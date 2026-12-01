<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Datacrest\Automation\Foundation\Container;
use Datacrest\Automation\Modules\AutoSeo\AutoSeoServices;
use Throwable;

/**
 * AUTO_SEO_GEO admin pages: overview with the URL inventory and checks (S1, S2), issues, crawler statistics.
 * Route filter: staff login → CSRF → automation:auto_seo_geo.view / auto_seo_geo.manage.
 */
class Seo extends AutomationController
{
    protected const BASE = 'admin/automation/seo';

    public function index(): string
    {
        $inv = AutoSeoServices::for($this->c)->inventory();
        $gate = $this->c->gate();

        return $this->page('seo\index', [
            'sum'       => $inv->summary(),
            'examples'  => ['db_only' => $inv->examples('db_only'), 'sitemap_only' => $inv->examples('sitemap_only'), 'gone' => $inv->examples('gone')],
            'pending'   => $this->c->db->table('automation_jobs')->where(['brand_code' => $this->c->brandCode(), 'type' => 'auto_seo_geo.inventory'])
                ->whereIn('status', ['queued', 'running'])->countAllResults(),
            'nightly'   => $this->c->settings()->bool('auto_seo_geo.inventory.schedule'),
            'why'       => $gate->pausedReason(AutoSeoServices::MODULE),
            'origin'    => AutoSeoServices::for($this->c)->origin(),
            'counts'    => AutoSeoServices::for($this->c)->issues()->counts(),
            'crawls'    => AutoSeoServices::for($this->c)->crawler()->runs(5),
            'crawling'  => AutoSeoServices::for($this->c)->crawler()->running(),
            'crawlNightly' => $this->c->settings()->bool('auto_seo_geo.crawl.schedule'),
        ]);
    }

    /** Open (or ignored / closed) issues grouped by rule; ?rule= lists the pages of one rule. */
    public function issues(): string
    {
        $is     = AutoSeoServices::for($this->c)->issues();
        $status = in_array($this->request->getGet('status'), ['open', 'ignored', 'closed'], true) ? (string) $this->request->getGet('status') : 'open';
        $rule   = (string) $this->request->getGet('rule');
        $rule   = isset(\Datacrest\Automation\Modules\AutoSeo\Crawl\PageRules::RULES[$rule]) ? $rule : '';

        $page   = max(1, (int) $this->request->getGet('page'));

        return $this->page('seo\issues', ['groups' => $is->groups($status), 'status' => $status, 'rule' => $rule, 'pageNo' => $page,
            'rows' => $rule ? $is->list($rule, $status, 100, ($page - 1) * 100) : [], 'total' => $rule ? $is->countFor($rule, $status) : 0,
            'origin' => AutoSeoServices::for($this->c)->origin(),
            'rules' => \Datacrest\Automation\Modules\AutoSeo\Crawl\PageRules::RULES]);
    }

    public function crawlers(): string
    {
        return $this->page('seo\crawlers', ['days' => AutoSeoServices::for($this->c)->logs()->summary(14),
            'configured' => AutoSeoServices::for($this->c)->accessLog() !== '']);
    }

    /** Queues the technical check now (one at a time). */
    public function crawl(): RedirectResponse
    {
        try {
            $this->c->gate()->assert(AutoSeoServices::MODULE, $this->userId(), 'auto_seo_geo.manage');
            if (AutoSeoServices::for($this->c)->crawler()->running() || $this->waiting('auto_seo_geo.crawl')) {
                return redirect()->to(site_url(self::BASE))->with('warning', 'A check is already running.');
            }
            $j = $this->c->queue()->enqueue(AutoSeoServices::MODULE, 'auto_seo_geo.crawl', ['trigger' => 'user:' . $this->userId()],
                ['created_by' => $this->userId(), 'max_attempts' => 2]);
            $this->c->audit()->log($this->actor(), 'seo.crawl_requested', 'job', $j['id']);

            return redirect()->to(site_url(self::BASE))->with('success', 'Technical check queued. It takes about 5–15 minutes (one page a second); reload this page to follow it.');
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE))->with('error', $this->safe($e));
        }
    }

    /** Ignore an issue (it stays listed under "ignored") or put it back. */
    public function issueStatus(int $id): RedirectResponse
    {
        $to   = $this->request->getPost('to') === 'open' ? 'open' : 'ignored';
        $back = site_url('admin/automation/seo/issues') . '?rule=' . urlencode((string) $this->request->getPost('rule'));
        try {
            $this->c->gate()->assert(AutoSeoServices::MODULE, $this->userId(), 'auto_seo_geo.manage');
            if (! AutoSeoServices::for($this->c)->issues()->setStatus($id, $to)) {
                return redirect()->to($back)->with('warning', 'Nothing changed.');
            }
            $this->c->audit()->log($this->actor(), $to === 'open' ? 'seo.issue_reopened' : 'seo.issue_ignored', 'seo_issue', $id);

            return redirect()->to($back)->with('success', $to === 'open' ? 'Issue put back.' : 'Issue ignored. It stays under “Ignored”.');
        } catch (Throwable $e) {
            return redirect()->to($back)->with('error', $this->safe($e));
        }
    }

    // --- Duplicate courses (S7) ---------------------------------------------------------------------------------------

    public function duplicates(): string|\CodeIgniter\HTTP\ResponseInterface
    {
        $s   = AutoSeoServices::for($this->c);
        $f   = ['kind' => (string) $this->request->getGet('kind'), 'status' => (string) ($this->request->getGet('status') ?: 'todo'),
            'area_id' => (int) $this->request->getGet('area_id'), 'q' => mb_substr(trim((string) $this->request->getGet('q')), 0, 100)];
        if ($this->request->getGet('format') === 'csv') {
            return $this->approvedCsv();
        }
        $page = max(1, (int) $this->request->getGet('page'));

        return $this->page('seo\duplicates', ['res' => $s->decisions()->search($f, $page, 50), 'f' => $f, 'pageNo' => $page,
            'counts' => $s->decisions()->counts(), 'runs' => $s->duplicates()->runs(3), 'running' => $s->duplicates()->running(),
            'areas' => $this->areaNames(), 'why' => $this->c->gate()->pausedReason(AutoSeoServices::MODULE)]);
    }

    public function duplicate(int $id): string
    {
        $g = AutoSeoServices::for($this->c)->decisions()->get($id);
        if (! $g) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }
        $names = [];
        foreach ([$g['decided_by'], $g['approved_by']] as $u) {
            if ($u) {
                $names[(int) $u] = (string) ($this->c->db->query("SELECT TRIM(CONCAT(COALESCE(firstName,''),' ',COALESCE(surName,''))) AS n FROM users WHERE userID = ?", [$u])->getRow('n') ?: 'User ' . $u);
            }
        }

        $ch     = AutoSeoServices::for($this->c)->changes();
        $change = $ch->forGroup($id);
        $plan   = $g['status'] === 'approved' && in_array($g['decision'], \Datacrest\Automation\Modules\AutoSeo\Changes\ChangeService::APPLICABLE, true) ? $ch->plan($g) : null;

        return $this->page('seo\duplicate', ['g' => $g, 'areas' => $this->areaNames(), 'names' => $names, 'origin' => AutoSeoServices::for($this->c)->origin(),
            'plan' => $plan, 'change' => $change, 'applyOn' => $this->c->settings()->bool('auto_seo_geo.changes.enabled'),
            'decisions' => \Datacrest\Automation\Modules\AutoSeo\Catalogue\DuplicateDecisions::DECISIONS,
            'history' => $this->c->audit()->recent(20, 'seo_dup_group', (string) $id)]);
    }

    /** decide (auto_seo_geo.decide), approve / reject (auto_seo_geo.approve) — the route filter checks the first, the action re-checks. */
    public function duplicateAction(int $id): RedirectResponse
    {
        $do   = (string) $this->request->getPost('do');
        $back = site_url('admin/automation/seo/duplicates/' . $id);
        $perm = $do === 'decide' ? 'auto_seo_geo.decide' : 'auto_seo_geo.approve';
        try {
            $this->c->gate()->assert(AutoSeoServices::MODULE, $this->userId(), $perm);
            $d = AutoSeoServices::for($this->c)->decisions();
            if ($do === 'apply') {
                $r = AutoSeoServices::for($this->c)->changes()->applyGroup($id, $this->actor());
                $checks = $this->checkQuietly((int) $r['id']);

                return redirect()->to(site_url('admin/automation/seo/changes/' . (int) $r['id']))->with($checks === false ? 'warning' : 'success',
                    'Applied. ' . ($checks === false ? 'Some addresses do not answer as expected yet: see the check below.' : 'The addresses answer as expected.'));
            }
            match ($do) {
                'decide'  => $d->decide($id, (string) $this->request->getPost('decision'), (int) $this->request->getPost('keep') ?: null,
                    (string) $this->request->getPost('note'), $this->actor()),
                'approve' => $d->approve($id, $this->actor()),
                'reject'  => $d->reject($id, (string) $this->request->getPost('reason'), $this->actor()),
                default   => throw new \InvalidArgumentException('Unknown action.'),
            };

            return redirect()->to($back)->with('success', ['decide' => 'Decision recorded. It now waits for approval.', 'approve' => 'Approved. It is on the to-do list (CSV) for the course editors.',
                'reject' => 'Sent back: the group is open again.'][$do]);
        } catch (Throwable $e) {
            return redirect()->to($back)->with('error', $this->safe($e));
        }
    }

    // --- Bulk: safe same-address groups (decide → approve → apply, each its own step) ------------------------------------

    public function bulk(): string
    {
        $b = AutoSeoServices::for($this->c)->bulk();

        return $this->page('seo\\bulk', ['steps' => ['decide' => $b->review('decide'), 'approve' => $b->review('approve'), 'apply' => $b->review('apply')],
            'room' => AutoSeoServices::for($this->c)->changes()->roomToday(), 'applyOn' => $this->c->settings()->bool('auto_seo_geo.changes.enabled'),
            'all' => (bool) $this->request->getGet('all'), 'why' => $this->c->gate()->pausedReason(AutoSeoServices::MODULE)]);
    }

    /** do = decide (auto_seo_geo.decide) | approve | apply (auto_seo_geo.approve); hash = fingerprint of the list shown. */
    public function bulkAction(): RedirectResponse
    {
        $do   = (string) $this->request->getPost('do');
        $hash = (string) $this->request->getPost('hash');
        $back = site_url('admin/automation/seo/duplicates/bulk');
        try {
            if (! isset(\Datacrest\Automation\Modules\AutoSeo\Catalogue\BulkDecisions::STEPS[$do])) {
                throw new \InvalidArgumentException('Unknown action.');
            }
            $this->c->gate()->assert(AutoSeoServices::MODULE, $this->userId(), $do === 'decide' ? 'auto_seo_geo.decide' : 'auto_seo_geo.approve');
            $b = AutoSeoServices::for($this->c)->bulk();
            $r = match ($do) {
                'decide'  => $b->decideAll($hash, $this->actor()),
                'approve' => $b->approveAll($hash, $this->actor()),
                'apply'   => $b->applyAll($hash, $this->actor()),
            };
            $msg = number_format($r['done']) . ' group(s) ' . ['decide' => 'decided (they now wait for approval)', 'approve' => 'approved', 'apply' => 'applied'][$do] . '.';
            if ($r['more']) {
                $msg .= ' ' . number_format($r['more']) . ' not done yet (time limit of one step): press the button again.';
            }
            if ($do === 'apply') {
                $msg .= $r['waiting'] ? ' ' . number_format($r['waiting']) . ' wait for another day (daily limit).' : '';
                if ($r['changes']) {
                    $msg .= $this->checkQuietly($r['changes'][0]) ? ' Address check of the first change: OK.' : ' The address check of the first change found a problem: see SEO → Changes.';
                }
            }
            if ($r['failed']) {
                $msg .= ' ' . count($r['failed']) . ' failed: ' . implode('; ', array_map(static fn ($f) => '#' . $f['id'] . ' ' . $f['reason'], array_slice($r['failed'], 0, 5)));
            }

            return redirect()->to($back)->with($r['failed'] ? 'warning' : 'success', $msg);
        } catch (Throwable $e) {
            return redirect()->to($back)->with('error', $this->safe($e));
        }
    }

    public function changes(): string
    {
        $ch     = AutoSeoServices::for($this->c)->changes();
        $status = (string) $this->request->getGet('status');
        $page   = max(1, (int) $this->request->getGet('page'));

        $res    = $ch->list($status, $page, 50);

        return $this->page('seo\changes', ['res' => $res, 'status' => $status, 'pageNo' => $page, 'counts' => $ch->counts(),
            'applyOn' => $this->c->settings()->bool('auto_seo_geo.changes.enabled'), 'names' => $this->names($res['rows'])]);
    }

    public function change(int $id): string
    {
        $r = AutoSeoServices::for($this->c)->changes()->get($id);
        if (! $r) {
            throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound();
        }

        return $this->page('seo\change', ['r' => $r, 'names' => $this->names([$r]), 'origin' => AutoSeoServices::for($this->c)->origin()]);
    }

    /** undo / check (auto_seo_geo.approve; undo works even when applying is switched off or the module is paused). */
    public function changeAction(int $id): RedirectResponse
    {
        $do   = (string) $this->request->getPost('do');
        $back = site_url('admin/automation/seo/changes/' . $id);
        try {
            if (! $this->c->permissions()->has($this->userId(), 'auto_seo_geo.approve')) {
                throw new \InvalidArgumentException('You need the “approve” permission for SEO changes.');
            }
            if ($do === 'undo') {
                AutoSeoServices::for($this->c)->changes()->undo($id, (string) $this->request->getPost('note'), $this->actor());

                return redirect()->to($back)->with('success', 'Undone: the courses are published again and the rules removed.');
            }
            if ($do === 'check') {
                $ok = $this->checkQuietly($id);

                return redirect()->to($back)->with($ok ? 'success' : 'warning', $ok ? 'All addresses answer as expected.' : 'Some addresses do not answer as expected: see below.');
            }
            throw new \InvalidArgumentException('Unknown action.');
        } catch (Throwable $e) {
            return redirect()->to($back)->with('error', $this->safe($e));
        }
    }

    /** Requests the addresses of a change (at most 51, no pause between them); false when one answers wrongly. */
    private function checkQuietly(int $id): bool
    {
        try {
            $s = AutoSeoServices::for($this->c);
            $out = $s->changes()->check($id, $s->pageClient(), $s->origin());

            return ! in_array(false, array_column($out, 'ok'), true);
        } catch (Throwable $e) {
            log_message('warning', 'SEO change check failed: ' . $this->safe($e));

            return false;
        }
    }

    /** @return array<int, string> */
    private function names(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            foreach (['approved_by', 'applied_by', 'reverted_by'] as $k) {
                if (! empty($r[$k])) {
                    $ids[(int) $r[$k]] = true;
                }
            }
        }
        $out = [];
        if ($ids) {
            foreach ($this->c->db->query("SELECT userID, TRIM(CONCAT(COALESCE(firstName,''),' ',COALESCE(surName,''))) AS n FROM users WHERE userID IN (" . implode(',', array_keys($ids)) . ')')->getResultArray() as $u) {
                $out[(int) $u['userID']] = $u['n'] ?: 'User ' . $u['userID'];
            }
        }

        return $out;
    }

    /** Queues a duplicate search now (one at a time). */
    public function duplicatesRun(): RedirectResponse
    {
        $back = site_url('admin/automation/seo/duplicates');
        try {
            $this->c->gate()->assert(AutoSeoServices::MODULE, $this->userId(), 'auto_seo_geo.manage');
            if (AutoSeoServices::for($this->c)->duplicates()->running() || $this->waiting('auto_seo_geo.duplicates')) {
                return redirect()->to($back)->with('warning', 'A search is already running.');
            }
            $j = $this->c->queue()->enqueue(AutoSeoServices::MODULE, 'auto_seo_geo.duplicates', ['trigger' => 'user:' . $this->userId()],
                ['created_by' => $this->userId(), 'max_attempts' => 2]);
            $this->c->audit()->log($this->actor(), 'seo.duplicates_requested', 'job', $j['id']);

            return redirect()->to($back)->with('success', 'Duplicate search queued; it takes a few minutes.');
        } catch (Throwable $e) {
            return redirect()->to($back)->with('error', $this->safe($e));
        }
    }

    private function approvedCsv(): \CodeIgniter\HTTP\ResponseInterface
    {
        $rows = AutoSeoServices::for($this->c)->decisions()->approvedActions(AutoSeoServices::for($this->c)->origin());
        $out  = fopen('php://temp', 'w+');
        fputcsv($out, ['Group', 'Kind', 'Decision', 'Course ID', 'Title', 'URL', 'What to do', 'Note', 'Approved (UTC)'], ',', '"', '');
        $cell = static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
        foreach ($rows as $r) {
            fputcsv($out, array_map($cell, array_values($r)), ',', '"', '');
        }
        rewind($out);

        return $this->response->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="duplicate-course-actions-' . $this->c->clock->now()->format('Y-m-d') . '.csv"')
            ->setBody(stream_get_contents($out));
    }

    /** @return array<int, string> */
    private function areaNames(): array
    {
        $out = [];
        foreach ($this->c->db->query('SELECT facultyID, facultyName FROM faculties ORDER BY facultyName')->getResultArray() as $r) {
            $out[(int) $r['facultyID']] = (string) $r['facultyName'];
        }

        return $out;
    }

    private function waiting(string $type): int
    {
        return $this->c->db->table('automation_jobs')->where(['brand_code' => $this->c->brandCode(), 'type' => $type])
            ->whereIn('status', ['queued', 'running'])->countAllResults();
    }

    /** Queues one inventory job (at most one waiting at a time). The worker runs it within a minute or two. */
    public function refresh(): RedirectResponse
    {
        try {
            $this->c->gate()->assert(AutoSeoServices::MODULE, $this->userId(), 'auto_seo_geo.manage');
            $waiting = $this->c->db->table('automation_jobs')->where(['brand_code' => $this->c->brandCode(), 'type' => 'auto_seo_geo.inventory'])
                ->whereIn('status', ['queued', 'running'])->countAllResults();
            if ($waiting) {
                return redirect()->to(site_url(self::BASE))->with('warning', 'A refresh is already waiting or running.');
            }
            $j = $this->c->queue()->enqueue(AutoSeoServices::MODULE, 'auto_seo_geo.inventory', [], ['created_by' => $this->userId(), 'max_attempts' => 2]);
            $this->c->audit()->log($this->actor(), 'seo.inventory_requested', 'job', $j['id']);

            return redirect()->to(site_url(self::BASE))->with('success', 'Refresh queued. The URL list updates within a few minutes; reload this page.');
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE))->with('error', $this->safe($e));
        }
    }

    protected function page(string $view, array $data): string
    {
        $uid  = $this->userId();
        $data += [
            'base'   => static::BASE,
            'flash'  => ['success' => session()->getFlashdata('success'), 'warning' => session()->getFlashdata('warning'), 'error' => session()->getFlashdata('error')],
            'can'    => static fn (string $p): bool => Container::shared()->permissions()->has($uid, $p),
            'brand'  => $this->c->config->brandName ?: $this->c->brandCode(),
            'paused' => ! $this->c->gate()->isOperational(AutoSeoServices::MODULE),
            'courses' => $this->c->gate()->isAvailable('AUTO_COURSE') && $this->c->permissions()->has($uid, 'auto_course.view'),
        ];

        return view('templates/admin-header')
            . view('Datacrest\Automation\Views\seo\_nav', $data)
            . '<div class="dc-auto">' . view('Datacrest\Automation\Views\\' . $view, $data) . '</div>'
            . view('Datacrest\Automation\Views\_ui')
            . view('templates/admin-footer');
    }
}
