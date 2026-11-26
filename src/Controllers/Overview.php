<?php

namespace Datacrest\Automation\Controllers;

use CodeIgniter\HTTP\ResponseInterface;
use Datacrest\Automation\Modules\AutoCourse\Generate\GenerationService;
use Datacrest\Automation\Modules\AutoCourse\Report\InsightsService;
use InvalidArgumentException;

/** Read-only AUTO_COURSE pages: overview, pipeline, published history (with CSV), AI costs, audit log. */
class Overview extends AutomationController
{
    protected const BASE = 'admin/automation';

    private function insights(): InsightsService
    {
        return $this->s->insights();
    }

    public function index(): string
    {
        return $this->page('overview\index', ['o' => $this->insights()->overview(), 'genLabels' => GenerationService::LABELS,
            'canSettings' => $this->c->permissions()->has($this->userId(), 'auto_course.settings')]);
    }

    public function pipeline(): string
    {
        return $this->page('overview\pipeline', ['stages' => $this->insights()->pipeline(), 'areas' => $this->s->analysis()->areaNames()]);
    }

    public function published(): string|ResponseInterface
    {
        $f    = ['from' => (string) $this->request->getGet('from'), 'to' => (string) $this->request->getGet('to'),
            'area_id' => (int) $this->request->getGet('area_id'), 'q' => trim((string) $this->request->getGet('q'))];
        $page = max(1, (int) $this->request->getGet('page'));
        try {
            $csv = $this->request->getGet('format') === 'csv';
            $res = $this->insights()->published($f, $csv ? 1 : $page, $csv ? 5000 : 50);
        } catch (InvalidArgumentException $e) {
            $res = ['rows' => [], 'total' => 0, 'from' => '', 'to' => '', 'cost' => 0.0, 'error' => $e->getMessage()];
            $csv = false;
        }
        $areas = $this->s->analysis()->areaNames();
        if ($csv) {
            $out = fopen('php://temp', 'w+');
            fputcsv($out, ['Published (UTC)', 'Course ID', 'Title', 'Area', 'Days', 'Quality', 'AI cost USD', 'URL', 'Upcoming dates', 'Checks OK', 'Source', 'Generation'], ',', '"', '');
            foreach ($res['rows'] as $r) {
                // leading = + - @ would be read as formulas by spreadsheets
                $cell = static fn ($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
                fputcsv($out, array_map($cell, [$r['published_at'], $r['course_id'], $r['title'], $areas[$r['area_id']] ?? '', $r['duration'], $r['quality_score'],
                    $r['cost_usd'], $r['published_url'], $r['schedule_dates'], $r['checks_ok'] ? 'yes' : 'no', $r['source'], $r['id']]), ',', '"', '');
            }
            rewind($out);

            return $this->response->setHeader('Content-Type', 'text/csv; charset=UTF-8')
                ->setHeader('Content-Disposition', 'attachment; filename="published-courses-' . $res['from'] . '-to-' . $res['to'] . '.csv"')
                ->setBody(stream_get_contents($out));
        }

        return $this->page('overview\published', ['res' => $res, 'filters' => $f, 'page' => $page, 'areas' => $areas]);
    }

    public function costs(): string
    {
        try {
            $r = $this->insights()->costs((string) $this->request->getGet('from'), (string) $this->request->getGet('to'));
        } catch (InvalidArgumentException $e) {
            $r = $this->insights()->costs() + ['error' => $e->getMessage()];
        }

        return $this->page('overview\costs', ['r' => $r]);
    }

    public function audit(): string
    {
        $f    = ['action' => (string) $this->request->getGet('action'), 'entity_type' => (string) $this->request->getGet('entity_type'),
            'entity_id' => (string) $this->request->getGet('entity_id'), 'user_id' => (int) $this->request->getGet('user_id'),
            'from' => (string) $this->request->getGet('from'), 'to' => (string) $this->request->getGet('to')];
        $page = max(1, (int) $this->request->getGet('page'));
        try {
            $res = $this->insights()->audit($f, $page);
        } catch (InvalidArgumentException $e) {
            $res = ['rows' => [], 'total' => 0, 'from' => '', 'to' => '', 'error' => $e->getMessage()];
        }

        return $this->page('overview\audit', ['res' => $res, 'filters' => $f, 'page' => $page, 'actions' => $this->insights()->auditActions()]);
    }
}
