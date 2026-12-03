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
        $sort   = (string) $this->request->getGet('sort');
        $sort   = isset(Titles::SORTS[$sort]) ? $sort : '';
        $q      = trim((string) $this->request->getGet('q'));
        $counts = $list->counts();

        return $this->page('generations\titles', [
            'rows' => $list->rows($status, 50, ($page - 1) * 50, $sort, $q), 'counts' => $counts, 'pageNo' => $page,
            'total' => $q !== '' ? $list->countFor($status, $q) : ($status === '' ? array_sum($counts) : (int) ($counts[$status] ?? 0)),
            'status' => $status, 'sort' => $sort, 'q' => $q, 'sorts' => Titles::SORTS, 'areas' => $this->s->analysis()->areas(), 'areaNames' => $this->s->analysis()->areaNames(),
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

    /** Correct one title (wording, duration, area) and check it again. */
    public function fix(int $id): RedirectResponse
    {
        try {
            $r = $this->s->titleList()->fix($id, (string) $this->request->getPost('title'), (int) $this->request->getPost('duration') ?: null,
                (int) $this->request->getPost('area_id') ?: null, $this->actor());

            return redirect()->to($this->back())->with($r['status'] === 'waiting' ? 'success' : 'warning', $r['status'] === 'waiting'
                ? 'Corrected: the title passes the checks and waits to be started.' : 'Saved, but it is still not added: ' . $r['reason']);
        } catch (Throwable $e) {
            return redirect()->to($this->back())->with('error', $this->safe($e));
        }
    }

    public function bulk(): RedirectResponse
    {
        $list = $this->s->titleList();
        try {
            if ((string) $this->request->getPost('action') === 'clear_duplicates') {
                return redirect()->to($this->back())->with('success', number_format($list->clearDuplicates($this->actor())) . ' duplicate(s) cleared (moved to "Removed").');
            }
            $r = $list->bulk((array) $this->request->getPost('ids'), (string) $this->request->getPost('action'), (int) $this->request->getPost('area_id') ?: null, $this->actor());
            $msg = implode(' ', array_filter([
                $r['waiting'] ? number_format($r['waiting']) . ' now wait to be started.' : '',
                $r['not_added'] ? number_format($r['not_added']) . ' still not added (see the reasons).' : '',
                $r['removed'] ? number_format($r['removed']) . ' removed.' : '',
                $r['ignored'] ? number_format($r['ignored']) . ' left as they were (already started or not changeable).' : '',
            ])) ?: 'Nothing changed.';

            return redirect()->to($this->back())->with('success', $msg);
        } catch (Throwable $e) {
            return redirect()->to($this->back())->with('error', $this->safe($e));
        }
    }

    /** The list page with the filters the form came from. */
    private function back(): string
    {
        $q = (string) $this->request->getPost('back');

        return site_url(self::BASE) . (str_starts_with($q, '?') ? $q : '');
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
