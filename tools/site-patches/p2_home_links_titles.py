#!/usr/bin/env python3
"""
Site patch for two P2 findings of the AUTO_SEO_GEO nightly technical check (30 Nov 2026).

Usage:  p2_home_links_titles.py sfa|da /path/to/core [--check]

  1. Home links (logo, menu, footer, breadcrumbs, "Back to the homepage") pointed to "/ke/", which answers
     301 -> "/ke". They now point to "/ke" directly (same page, no redirect hop).  SFA 14 files, DA 2 files.
  2. SFA only: 16 training-area pages without an alias and the gallery page had no page title of their own
     ("Kenya - Skills for Africa"). An area without an alias is now titled by its name (names written in
     capitals are tidied, as the page heading already does); the gallery page is titled "Photo gallery".
     Areas that have an alias keep their title unchanged.
  3. DA only: the About page was cached under one key for every country, so the first visitor's country
     (title, language tag, og:locale) was shown to all. It is now cached per country, like the other pages.

Every edit must match exactly the expected number of times, or the file is left alone and the script stops.
An edit whose old text is gone and whose new text is present counts as done, so running it twice is safe.
--check only reports.
"""
import os
import sys

SLASH = 'esc($home) ?>/"'
SLASH_NEW = 'esc($home) ?>"'
CRUMB = "['Home', $home . '/']"
CRUMB_NEW = "['Home', $home]"

TITLE_OLD = """        $metaField($metaCat, 'facultyAlias'),
"""
TITLE_NEW = """        // P2-TITLES: a training area without an alias is titled by its name (capitals tidied, as on the page heading).
        $metaField($metaCat, 'facultyAlias') ?: (static fn (string $n): string => $n === strtoupper($n) || $n === strtolower($n) ? ucwords(strtolower($n)) : $n)(trim($metaField($metaCat, 'facultyName'))),
"""

GALLERY_OLD = """    public function ViewGallery()
    {
        $data['cats'] = $this->cats;
"""
GALLERY_NEW = """    public function ViewGallery()
    {
        $data['cats'] = $this->cats;
        $data['page_title'] = 'Photo gallery'; // P2-TITLES
"""

ABOUT_OLD = """        $cacheKey = 'page_about';

        if ($cachedPage = cache($cacheKey)) {
"""
ABOUT_NEW = """        $cacheKey = 'page_about_' . da_cc($this->countryCode); // P2-ABOUT: one copy per country (was one for all)

        if (is_string($cachedPage = cache($cacheKey))) {
"""

# (file, old, new, expected number of matches)
EDITS = {
    'sfa': [
        ('app/Views/about_view.php', SLASH, SLASH_NEW, 1),
        ('app/Views/categories.php', SLASH, SLASH_NEW, 1),
        ('app/Views/contact_view.php', SLASH, SLASH_NEW, 1),
        ('app/Views/courses.php', SLASH, SLASH_NEW, 1),
        ('app/Views/gallery_view.php', SLASH, SLASH_NEW, 1),
        ('app/Views/news.php', SLASH, SLASH_NEW, 1),
        ('app/Views/newitem.php', SLASH, SLASH_NEW, 1),
        ('app/Views/privacy-policy.php', SLASH, SLASH_NEW, 1),
        ('app/Views/registertrainer.php', SLASH, SLASH_NEW, 1),
        ('app/Views/success.php', SLASH, SLASH_NEW, 1),
        ('app/Views/partials/register_form.php', SLASH, SLASH_NEW, 1),
        ('app/Views/partials/site_nav.php', 'esc($navHome) ?>/"', 'esc($navHome) ?>"', 1),
        ('app/Views/partials/site_nav.php', "['Home', $navHome . '/']", "['Home', $navHome]", 1),
        ('app/Views/partials/site_footer.php', 'esc($ftHome) ?>/"', 'esc($ftHome) ?>"', 2),
        ('app/Views/course.php', CRUMB, CRUMB_NEW, 2),
        ('app/Views/city.php', CRUMB, CRUMB_NEW, 1),
        ('app/Views/catcourses.php', CRUMB, CRUMB_NEW, 1),
        ('app/Views/partials/head_meta.php', TITLE_OLD, TITLE_NEW, 1),
        ('app/Controllers/Home.php', GALLERY_OLD, GALLERY_NEW, 1),
    ],
    'da': [
        ('app/Views/course_da.php', CRUMB, CRUMB_NEW, 2),
        ('app/Views/catcourses.php', "['Home', site_url($cc) . '/']", "['Home', site_url($cc)]", 1),
        ('app/Controllers/Home.php', ABOUT_OLD, ABOUT_NEW, 1),
    ],
}


def main() -> int:
    if len(sys.argv) < 3 or sys.argv[1] not in EDITS:
        print(__doc__)
        return 2
    site, root, check = sys.argv[1], sys.argv[2], '--check' in sys.argv

    by_file: dict[str, list] = {}
    for f, old, new, n in EDITS[site]:
        by_file.setdefault(f, []).append((old, new, n))

    plan = {}
    for f, edits in by_file.items():
        path = os.path.join(root, f)
        with open(path, encoding='utf-8') as fh:
            src = fh.read()
        out, todo = src, 0
        for old, new, n in edits:
            # Already done: the new text is there and the old one is gone (an old text that is part of its own
            # new text, like the gallery edit, counts as gone).
            if out.count(new) >= n and (old in new or old not in out):
                continue
            found = out.count(old)
            if found != n:
                print(f'STOP {f}: expected {n} match(es), found {found}: {old.strip()[:70]!r}')
                return 1
            out = out.replace(old, new)
            todo += 1
        plan[path] = (src, out, todo, len(edits))

    for path, (src, out, todo, total) in plan.items():
        rel = os.path.relpath(path, root)
        if todo == 0:
            print(f'skip  {rel} (already patched)')
            continue
        print(f'{"would patch" if check else "patch"} {rel} ({todo}/{total} edits)')
        if not check:
            st = os.stat(path)
            tmp = path + '.p2tmp'
            with open(tmp, 'w', encoding='utf-8') as fh:
                fh.write(out)
            os.chown(tmp, st.st_uid, st.st_gid)
            os.chmod(tmp, st.st_mode & 0o7777)
            os.replace(tmp, path)
    return 0


if __name__ == '__main__':
    sys.exit(main())
