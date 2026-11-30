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

        return $this->page('seo\issues', ['groups' => $is->groups($status), 'status' => $status, 'rule' => $rule,
            'rows' => $rule ? $is->list($rule, $status, 300) : [], 'origin' => AutoSeoServices::for($this->c)->origin(),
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
            . view('Datacrest\Automation\Views\\' . $view, $data)
            . view('templates/admin-footer');
    }
}
