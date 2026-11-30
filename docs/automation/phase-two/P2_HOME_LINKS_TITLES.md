# Phase Two — P2 fixes from the nightly technical check (home links, bare titles)

**Status:** checked on the isolated staging copies on 30 Nov 2026; **LIVE on both sites since 30 Nov 2026 22:21 UTC** (owner approved "Yes, push to live").
Patch script: `tools/site-patches/p2_home_links_titles.py sfa|da <core> [--check]` (each edit must match the expected number of times; re-running is safe; `--check` only reports).

## 1. Home links went through a redirect (SFA 276 pages, DA 70 pages)
Logo, menu, footer, breadcrumbs and "Back to the homepage" linked to `/ke/`, which answers 301 → `/ke`.
They now link to `/ke` directly (same page; other countries likewise, e.g. `/ug`). SFA 14 files, DA 2 files (course and area breadcrumbs).
Links to the site root `/` (the canonical home) are unchanged.

## 2. 17 SFA pages titled only "Kenya - Skills for Africa"
- **16 training areas** had no alias, and the area title comes from the alias. An area without an alias is now titled by its name
  (names written in capitals tidied, as the page heading already does), e.g. "SACCO Courses | Kenya - Skills for Africa".
  Areas with an alias keep their title. One name is long (151 characters with the suffix: the chemical/petrochemical area);
  a shorter alias can be set in the area editor.
- **Gallery** (`/our-gallery`) had no page title: now "Photo gallery | Kenya - Skills for Africa" (controller `Home::ViewGallery`).
`og:title` follows the title as before. DA had no bare titles.

## Staging check (30 Nov)
29 pages (20 SFA, 9 DA: home, about, lists, areas with and without alias, a `/ug/` area, city page, course with and without prefix, gallery, 404)
fetched before and after, with the per-visit form token masked:
- every `…/ke/` and `…/ug/` home link gone; **no other difference** on any page except the new titles (title + og:title) on the area/gallery pages;
- the area with an alias (Information Technology) and the 404 page are identical;
- status codes unchanged; PHP lint OK; no new errors in the log.
Note: both sites cache whole pages (Redis). After patching, the page cache must be cleared or the old links stay for up to a day.

## Going live (needs approval)
Backup of the touched files → patch live SFA + DA (and new.* sites, build copies, SFA package) → `php-fpm8.5 -t` + reload → clear the page caches
→ same before/after comparison on live → the nightly check should close both issues on its next run.

## Go-live — 30 Nov 2026 (times UTC)
| Time | Step |
|---|---|
| 22:20 | Backup → `/root/automation-backups/p2-golive-202611302220/` (the touched files of live SFA, live DA, new.skillsforafrica.org, new.data-afriqueconsultancy.org, both `upgrade/build` copies, the SFA package). Live baseline: 38 SFA + 22 DA pages fetched twice: stable. |
| 22:21 | Patch on live SFA (18 files) and DA (2 files); lint OK; `php-fpm8.5 -t`, reload. Cached pages cleared (only `sfa_page_*`, `sfa_homepage_v2_*`, `sfa_city_page_*`, `da_page_*`, `da_home_*`: 1,091 SFA + 671 DA; course FAQs, sitemaps and throttling kept). |
| 22:25 | Live comparison: status codes of all 60 pages identical; every `/ke/` (and `/ug/`) home link gone; new titles on the gallery and the areas without alias; areas with alias unchanged. No new errors in the site or PHP logs. |
| 22:28 | Same patch on new.skillsforafrica.org and new.data-afriqueconsultancy.org (pages 200). |

Other differences seen, none caused by the patch:
- Pages reached **without** a country prefix link Home as `https://skillsforafrica.org` instead of `…org/`: the same address (an empty path is `/`; the S1 crawler normalises it the same way).
- Rebuilding the page cache: the cached copies of some lists and area pages had been made from a `/ke/` visit (form and paging links with `/ke/`); rebuilt from the plain address they use plain links. Both forms were and are valid.
- **Found in passing (old bug, DA):** the DA About page is cached under one key for all countries, so the first visitor's country is shown to everyone (before the clear it said "About Us | Romania" on `/about-us`). Fixed, see section 3.

**Not patched:** the offline `upgrade/build` copies and the SFA package. They are older than live (no edits after mid-November), so the patch does not match them, and they are not served. They need refreshing from live as a whole before they are used again.

**Rollback:** `/root/automation-backups/p2-golive-202611302220/rollback.sh` (restores the files on the four sites, reloads PHP, clears the cached pages). Do not use it after later edits to these files without checking: it would undo them too.

## 3. DA About page cached for all countries (found 30 Nov; **LIVE 30 Nov 22:24 UTC**)
`Home::about_us` saved the page under `page_about` for every country, so the first visitor's country (title, `lang`, `og:locale`)
was shown to everyone. It is now saved per country (`page_about_<cc>`, like `page_areas_<cc>`), and only a text page is
taken from the cache. Added to the same script (DA, `app/Controllers/Home.php`, marker `P2-ABOUT`).

Staging check: with the old code, `/ro/about-us` then `/about-us` and `/ug/about-us` all said "Romania". With the fix: Romania, Kenya,
Uganda, `/ke/about-us` Kenya, and `/ro/about-us` again Romania from its own cached copy. Lint OK, no new errors.

Going live: back up DA `app/Controllers/Home.php` (live and new.*), run the script for `da`, reload PHP, remove the old `da_page_about` key.

**Go-live 30 Nov 22:24 UTC** (owner approved "Yes, push to live"): backup `/root/automation-backups/p2about-golive-202611302224/`
(DA `Home.php`, live and new.*); script run on live DA and new.data-afriqueconsultancy.org; lint, `php-fpm8.5 -t`, reload; old `da_page_about`
key removed. Live check: `/ro/about-us` Romania, `/about-us` Kenya, `/ug/about-us` Uganda, `/ke/about-us` Kenya, `/ro/about-us` again Romania;
cache now holds `da_page_about_ro|ke|ug` only; home and all-courses 200; no new errors. Rollback: `rollback.sh` in the backup folder.
