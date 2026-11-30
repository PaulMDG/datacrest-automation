# Phase Two — P2 fixes from the nightly technical check (home links, bare titles)

**Status:** fixed and checked on the isolated staging copies (127.0.0.1:8096 SFA, :8097 DA) on 30 Nov 2026. **Not live** (needs approval).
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
