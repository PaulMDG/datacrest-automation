<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
use Datacrest\Automation\Modules\AutoCourse\Generate\TitleList as Titles;
use Throwable;

/** Title list: staff paste course titles (client requests, experience in the industry); they are written within the daily limit. */
class TitleList extends AutomationController
{
    protected const BASE = 'admin/automation/courses/list';

    public function index(): string
    {
        $list   = $this->s->titleList();
        $status = (string) $this->request->getGet('status');
        $status = in_array($status, ['waiting', 'queued', 'skipped', 'duplicate', 'removed'], true) ? $status : '';
        $page   = max(1, (int) $this->request->getGet('page'));
        $counts = $list->counts();

        return $this->page('generations\titles', [
            'rows' => $list->rows($status, 50, ($page - 1) * 50), 'counts' => $counts, 'pageNo' => $page,
            'total' => $status === '' ? array_sum($counts) : (int) ($counts[$status] ?? 0),
            'status' => $status, 'areas' => $this->s->analysis()->areas(), 'areaNames' => $this->s->analysis()->areaNames(),
            'durations' => $this->s->recommendations()->durations(), 'sources' => Titles::SOURCES, 'genLabels' => GenerationService::LABELS,
            'room' => $this->s->generations()->roomToday(), 'perDay' => (int) $this->c->settings()->get('auto_course.limits.generations_per_day', 10),
            'enabled' => (bool) $this->c->settings()->get('auto_course.title_list.enabled', true),
            'asIs' => $this->s->generations()->asIs(),
            'old' => (array) (session()->getFlashdata('title_list_old') ?? []), 'skipped' => (array) (session()->getFlashdata('title_list_skipped') ?? []),
        ]);
    }

    public function add(): RedirectResponse
    {
        $in = ['titles' => (string) $this->request->getPost('titles'), 'area_id' => (int) $this->request->getPost('area_id'),
            'duration' => (int) $this->request->getPost('duration'), 'source' => (string) $this->request->getPost('source'),
            'note' => (string) $this->request->getPost('note')];
        try {
            $this->c->gate()->assert(GenerationService::MODULE, $this->userId(), 'auto_course.generate');
            $r = $this->s->titleList()->add($in['titles'], $in['area_id'], $in['duration'], $in['source'], $in['note'], $this->actor());
            $msg = number_format($r['added']) . ' title(s) added to the list' . ($r['queued'] ? ", {$r['queued']} started now" : '') . '.'
                . ($r['unchecked'] ? ' ' . number_format($r['unchecked']) . ' of them are checked against existing courses when they start (time limit of one page); the first ones start within a minute.' : '')
                . ($r['duplicates'] ? ' ' . number_format($r['duplicates']) . ' were already on the list and were not added again.' : '')
                . ($r['skipped'] ? ' ' . count($r['skipped']) . ' could not be added (see below).' : '');

            return redirect()->to(site_url(self::BASE))->with($r['added'] || ! $r['skipped'] ? 'success' : 'warning', $msg)
                ->with('title_list_skipped', array_slice($r['skipped'], 0, 300));
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE))->with('error', $this->safe($e))->with('title_list_old', $in);
        }
    }

    public function remove(int $id): RedirectResponse
    {
        try {
            $this->s->titleList()->remove($id, $this->actor());

            return redirect()->to(site_url(self::BASE))->with('success', 'Removed from the list.');
        } catch (Throwable $e) {
            return redirect()->to(site_url(self::BASE))->with('error', $this->safe($e));
        }
    }
}
