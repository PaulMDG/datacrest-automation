#!/usr/bin/env python3
"""
Site patch for AUTO_SEO_GEO milestone S4 ("published only").

Usage:  s4_published_only.py sfa|da /path/to/core [--check]

What it changes in the site code (both sites use courses.status = 1 for every course today, so nothing visible
changes until S4 unpublishes a course):
  1. Course page: the published course owns an address (oldest published first). When an address has no published
     course, the S4 rule for it is honoured: 301 to the kept course (country prefix kept) or 410 Gone.
  2. Public lists, counts, search, llms.txt, city pages, nav/footer area counts: published courses only.
  3. Date top-ups (ScheduleKeeper / CourseScheduler): published courses only.
Admin pages are untouched (staff still see every course; unpublished ones are marked in the admin list).

Every edit must match exactly once, or the file is left alone and the script stops. Files already patched
(marker "S4-PUBLISHED") are skipped, so running it twice is safe. --check only reports.
"""
import os
import re
import sys

MARK = 'S4-PUBLISHED'

VIEW_COURSE_OLD = """        $course = $courseModel->where('slug', $slug)->first();
        if (!$course) {
            throw \\CodeIgniter\\Exceptions\\PageNotFoundException::forPageNotFound();
        }
"""
VIEW_COURSE_NEW = """        // S4-PUBLISHED: the oldest published course owns an address (several courses can share a slug).
        $course = $courseModel->where('slug', $slug)->orderBy('status', 'DESC')->orderBy('courseID', 'ASC')->first();
        if (! $course || (int) $course['status'] !== 1) {
            // No published course here: an approved SEO change (Datacrest S4) may redirect this address (301) or retire it (410).
            $rule = class_exists(\\Datacrest\\Automation\\Modules\\AutoSeo\\Changes\\SiteRules::class)
                ? \\Datacrest\\Automation\\Modules\\AutoSeo\\Changes\\SiteRules::forSlug((string) $slug) : null;
            if ($rule !== null && $rule['code'] === 301 && ! empty($rule['to'])) {
                return redirect()->to(site_url(($country !== 'default' ? $country . '/' : '') . 'course/' . $rule['to']), 301);
            }
            if ($course || $rule !== null) {
                return $this->response->setStatusCode(410)->setBody(view('errors/html/error_404'));
            }
            throw \\CodeIgniter\\Exceptions\\PageNotFoundException::forPageNotFound();
        }
"""

REDIRECT_COURSE_OLD = """        // Course found, redirect to the slug-based URL
"""
REDIRECT_COURSE_NEW = """        // S4-PUBLISHED: an unpublished course's old number goes straight to where its address now leads (no redirect chain).
        $rule = (int) ($course['status'] ?? 1) !== 1 && class_exists(\\Datacrest\\Automation\\Modules\\AutoSeo\\Changes\\SiteRules::class)
            ? \\Datacrest\\Automation\\Modules\\AutoSeo\\Changes\\SiteRules::forSlug((string) $course['slug']) : null;
        if ($rule !== null && $rule['code'] === 301 && ! empty($rule['to'])) {
            return redirect()->to(site_url('course/' . $rule['to']), 301);
        }
        // Course found, redirect to the slug-based URL
"""

AJAX_OLD = """        $query = $builder->like('courseName', mb_substr($term, 0, 100))"""
AJAX_NEW = """        $query = $builder->where('status', 1)->orderBy('courseName', 'ASC')->like('courseName', mb_substr($term, 0, 100)) // S4-PUBLISHED (order = as before, via the name index)"""

PAGED_OLD = """    public function pagedCourseList(string $search, int $page, int $perPage, ?int $facultyId = null, string $order = 'desc'): array
    {"""
PAGED_NEW = """    public function pagedCourseList(string $search, int $page, int $perPage, ?int $facultyId = null, string $order = 'desc', bool $publishedOnly = true): array
    {
        // S4-PUBLISHED: public lists show published courses only; the staff list passes false and sees every course."""
PAGED2_OLD = """        if ($facultyId !== null) {
            $builder->where('courses.facultyID', $facultyId);
        }
"""
PAGED2_NEW = """        if ($publishedOnly) {
            $builder->where('courses.status', 1);
        }
        if ($facultyId !== null) {
            $builder->where('courses.facultyID', $facultyId);
        }
"""
PAGED_SELECT_OLD = """->select('courses.courseID, courses.courseName, courses.duration, durationtypes.typeName, courses.slug, courses.facultyID, courses.dateCreated')"""
PAGED_SELECT_NEW = """->select('courses.courseID, courses.courseName, courses.duration, durationtypes.typeName, courses.slug, courses.facultyID, courses.dateCreated, courses.status')"""
ADMIN_LIST_OLD = """    $result = (new CourseModel())->pagedCourseList($search, $page, $perPage, $areaId ?: null, $sort);"""
ADMIN_LIST_NEW = """    $result = (new CourseModel())->pagedCourseList($search, $page, $perPage, $areaId ?: null, $sort, false); // S4-PUBLISHED: staff see every course"""

SEARCH_VIEW_OLD = """    $results = db_connect()->table('courses')
        ->select('courseID, courseName')"""
SEARCH_VIEW_NEW = """    $results = db_connect()->table('courses') // S4-PUBLISHED
        ->select('courseID, courseName')->where('status', 1)"""

LLMS_1_OLD = """        $courses     = $db->table('courses')->select('courseID, courseName, slug')
            ->orderBy('courseID', 'DESC')"""
LLMS_1_NEW = """        $courses     = $db->table('courses')->select('courseID, courseName, slug')->where('status', 1) // S4-PUBLISHED
            ->orderBy('courseID', 'DESC')"""
LLMS_2_OLD = """        $courseCount = $db->table('courses')->countAllResults();"""
LLMS_2_NEW = """        $courseCount = $db->table('courses')->where('status', 1)->countAllResults();"""

ADMIN_VIEW = ('app/Views/admin-allcourses.php', [(
    """<?= esc(ucwords(strtolower($course->courseName))) ?></a></td>""",
    """<?= esc(ucwords(strtolower($course->courseName))) ?></a><?php if (isset($course->status) && (int) $course->status !== 1): ?> <span class="label label-default" title="Unpublished by an SEO change (Automation → SEO → Changes)">unpublished</span><?php endif /* S4-PUBLISHED */ ?></td>""")])

EDITS = {
    'sfa': {
        'app/Controllers/Home.php': [
            (VIEW_COURSE_OLD, VIEW_COURSE_NEW),
            (REDIRECT_COURSE_OLD, REDIRECT_COURSE_NEW),
            (AJAX_OLD, AJAX_NEW),
            (ADMIN_LIST_OLD, ADMIN_LIST_NEW),
            ("""        'courses'      => (int) $db->query('SELECT COUNT(*) n FROM courses')->getRow()->n,""",
             """        'courses'      => (int) $db->query('SELECT COUNT(*) n FROM courses WHERE status = 1')->getRow()->n, // S4-PUBLISHED"""),
            ("""           FROM faculties f JOIN courses c ON c.facultyID = f.facultyID
          GROUP BY f.facultyID, f.facultyName, f.slug ORDER BY n DESC'""",
             """           FROM faculties f JOIN courses c ON c.facultyID = f.facultyID AND c.status = 1
          GROUP BY f.facultyID, f.facultyName, f.slug ORDER BY n DESC'"""),
            ("""               FROM courseschedules s
               JOIN courses c ON c.courseID = s.courseID
               JOIN faculties f ON f.facultyID = c.facultyID
              WHERE s.courseID IN ({$ids})""",
             """               FROM courseschedules s
               JOIN courses c ON c.courseID = s.courseID AND c.status = 1
               JOIN faculties f ON f.facultyID = c.facultyID
              WHERE s.courseID IN ({$ids})"""),
            ("""          WHERE c.courseName NOT LIKE ?
          ORDER BY c.courseID DESC LIMIT 4',""",
             """          WHERE c.status = 1 AND c.courseName NOT LIKE ?
          ORDER BY c.courseID DESC LIMIT 4',"""),
            ("""          WHERE COALESCE(a.people, 0) + COALESCE(b.n, 0) > 0
          ORDER BY score DESC LIMIT 15\"""",
             """          WHERE c.status = 1 AND COALESCE(a.people, 0) + COALESCE(b.n, 0) > 0
          ORDER BY score DESC LIMIT 15\""""),
            ("""db_connect()->query('SELECT facultyID, COUNT(*) n FROM courses GROUP BY facultyID')""",
             """db_connect()->query('SELECT facultyID, COUNT(*) n FROM courses WHERE status = 1 GROUP BY facultyID')"""),
        ],
        'app/Models/CourseModel.php': [(PAGED_OLD, PAGED_NEW), (PAGED2_OLD, PAGED2_NEW), (PAGED_SELECT_OLD, PAGED_SELECT_NEW)],
        'app/Controllers/Cities.php': [
            ("""               JOIN courses c ON c.courseID = a.courseID
               JOIN faculties f ON f.facultyID = c.facultyID
              WHERE s.centerID = ? AND a.dateCreated >= NOW() - INTERVAL 2 YEAR AND c.slug <> ''""",
             """               JOIN courses c ON c.courseID = a.courseID AND c.status = 1 -- S4-PUBLISHED
               JOIN faculties f ON f.facultyID = c.facultyID
              WHERE s.centerID = ? AND a.dateCreated >= NOW() - INTERVAL 2 YEAR AND c.slug <> ''"""),
            ("""JOIN (SELECT facultyID, COUNT(*) n FROM courses GROUP BY facultyID) cnt""",
             """JOIN (SELECT facultyID, COUNT(*) n FROM courses WHERE status = 1 GROUP BY facultyID) cnt"""),
            ("""            'courses' => (int) $db->query('SELECT COUNT(*) n FROM courses')->getRow()->n,""",
             """            'courses' => (int) $db->query('SELECT COUNT(*) n FROM courses WHERE status = 1')->getRow()->n,"""),
        ],
        'app/Controllers/LlmsTxt.php': [(LLMS_1_OLD, LLMS_1_NEW), (LLMS_2_OLD, LLMS_2_NEW)],
        'app/Views/search.php': [(SEARCH_VIEW_OLD, SEARCH_VIEW_NEW)],
        'app/Views/partials/site_footer.php': [
            ("""        'SELECT f.facultyName, f.slug, COUNT(*) AS n FROM courses c
         JOIN faculties f ON f.facultyID = c.facultyID
         GROUP BY""",
             """        'SELECT f.facultyName, f.slug, COUNT(*) AS n FROM courses c
         JOIN faculties f ON f.facultyID = c.facultyID WHERE c.status = 1 -- S4-PUBLISHED
         GROUP BY"""),
        ],
        'app/Views/partials/site_nav.php': [
            ("""               FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID
              GROUP BY f.facultyID, f.facultyName, f.slug, f.img, f.meta_desc'""",
             """               FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID AND c.status = 1 -- S4-PUBLISHED
              GROUP BY f.facultyID, f.facultyName, f.slug, f.img, f.meta_desc'"""),
        ],
        ADMIN_VIEW[0]: ADMIN_VIEW[1],
        'app/Libraries/ScheduleKeeper.php': [
            ("""                   JOIN courses c ON c.courseID = s.courseID
                  WHERE s.courseID >= ? AND s.courseID < ? AND s.startDate >= ?""",
             """                   JOIN courses c ON c.courseID = s.courseID AND c.status = 1 -- S4-PUBLISHED: no new dates for unpublished courses
                  WHERE s.courseID >= ? AND s.courseID < ? AND s.startDate >= ?"""),
        ],
    },
    'da': {
        'app/Controllers/Home.php': [
            (VIEW_COURSE_OLD, VIEW_COURSE_NEW),
            (REDIRECT_COURSE_OLD, REDIRECT_COURSE_NEW),
            (AJAX_OLD, AJAX_NEW),
            (ADMIN_LIST_OLD, ADMIN_LIST_NEW),
            ("""           FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID
          GROUP BY f.facultyID ORDER BY n DESC, f.facultyName'""",
             """           FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID AND c.status = 1 -- S4-PUBLISHED
          GROUP BY f.facultyID ORDER BY n DESC, f.facultyName'"""),
            ("""           FROM courses c JOIN faculties f ON f.facultyID = c.facultyID
          ORDER BY c.courseID DESC LIMIT 8\"""",
             """           FROM courses c JOIN faculties f ON f.facultyID = c.facultyID
          WHERE c.status = 1
          ORDER BY c.courseID DESC LIMIT 8\""""),
            ("""               FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID
              GROUP BY f.facultyID ORDER BY f.facultyName'""",
             """               FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID AND c.status = 1 -- S4-PUBLISHED
              GROUP BY f.facultyID ORDER BY f.facultyName'"""),
        ],
        'app/Models/CourseModel.php': [(PAGED_OLD, PAGED_NEW), (PAGED2_OLD, PAGED2_NEW), (PAGED_SELECT_OLD, PAGED_SELECT_NEW)],
        'app/Controllers/LlmsTxt.php': [(LLMS_1_OLD, LLMS_1_NEW), (LLMS_2_OLD, LLMS_2_NEW)],
        'app/Views/search.php': [(SEARCH_VIEW_OLD, SEARCH_VIEW_NEW)],
        'app/Views/partials/da_nav.php': [
            ("""               FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID
              GROUP BY f.facultyID, f.facultyName, f.slug, f.img ORDER BY f.facultyName'""",
             """               FROM faculties f LEFT JOIN courses c ON c.facultyID = f.facultyID AND c.status = 1 -- S4-PUBLISHED
              GROUP BY f.facultyID, f.facultyName, f.slug, f.img ORDER BY f.facultyName'"""),
        ],
        'app/Views/partials/da_footer.php': [
            ("""FROM faculties f JOIN courses c ON c.facultyID = f.facultyID
         GROUP BY f.facultyID ORDER BY n DESC LIMIT 6'""",
             """FROM faculties f JOIN courses c ON c.facultyID = f.facultyID AND c.status = 1 -- S4-PUBLISHED
         GROUP BY f.facultyID ORDER BY n DESC LIMIT 6'"""),
        ],
        ADMIN_VIEW[0]: ADMIN_VIEW[1],
        'app/Libraries/CourseScheduler.php': [
            ("""             FROM courses c
             WHERE c.duration IN (5, 10)\"""",
             """             FROM courses c
             WHERE c.duration IN (5, 10) AND c.status = 1 -- S4-PUBLISHED: no new dates for unpublished courses\""""),
        ],
    },
}


def main() -> int:
    if len(sys.argv) < 3 or sys.argv[1] not in EDITS:
        print(__doc__)
        return 2
    site, root, check = sys.argv[1], sys.argv[2], '--check' in sys.argv
    plan = {}
    for rel, edits in EDITS[site].items():
        path = os.path.join(root, rel)
        src = open(path, encoding='utf-8').read()
        if MARK in src:
            print(f'skip (already patched) {rel}')
            continue
        out = src
        for old, new in edits:
            # Trailing spaces at line ends are ignored (some original lines carry them).
            rx = re.compile('[ \t]*\n'.join(re.escape(line.rstrip(' \t')) for line in old.split('\n')))
            n = len(rx.findall(out))
            if n != 1:
                print(f'STOP: {rel}: an edit matches {n} times (expected 1):\n{old[:200]}')
                return 1
            out = rx.sub(lambda _m: new, out)
        if MARK not in out:
            print(f'STOP: {rel}: no edit carries the marker {MARK}')
            return 1
        plan[path] = out
    for path, out in plan.items():
        print(('would patch ' if check else 'patched ') + path)
        if not check:
            open(path, 'w', encoding='utf-8').write(out)
    return 0


if __name__ == '__main__':
    sys.exit(main())
