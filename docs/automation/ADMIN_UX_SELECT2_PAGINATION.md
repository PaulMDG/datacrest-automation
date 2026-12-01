# Admin pages: Word file names, searchable dropdowns, page bars (1 Dec 2026)

**Status:** **LIVE on both sites since 1 Dec 2026 09:23 UTC** (release `2026-12-01d`, owner approved "Yes, push to live"). Branch `admin-ux-select2-pagination`.

## 1. Word file name no longer cut off
`PublishService::fileName()` cut the title slug at 80 characters, mid-word
(`AC-SFA-3-international-trade-policy-and-structural-economic-transformation-training-cours.docx`). The whole title is now kept;
only a title over 180 characters is shortened, at a word boundary. The importer tracks the upload by its Drive file ID, so the
name is cosmetic (the importer only uses it as a last fallback to guess an area, and our files carry the area heading inside).
Files already uploaded keep their names.

## 2. Searchable dropdowns (Select2) on every module page
Select2 4.1 and jQuery are already loaded by both sites' admin layouts. Every module page (AI courses, SEO) is now wrapped in
`<div class="dc-auto">` and `Views/_ui.php` turns every dropdown inside it into a Select2 box: full width in forms, natural width in
the inline filter bars, with a search box on lists of 8 or more options (training areas, users, audit actions); short lists such
as durations get the same look without a search box.
The site's own admin menus are outside the wrapper and untouched. A dropdown can opt out with class `no-select2`.
If Select2 fails to load, the plain dropdowns still work.

## 3. One page bar for every list (`Views/_pager.php`)
"Showing 51–100 of 1,234" + « ‹ 1 … 4 5 [6] 7 8 … › » (First/Last always reachable; filters kept on every link).
| List | Before | Now |
|---|---|---|
| Generated courses, Recommendations | numbers, but only pages 1–30 | page bar (50 a page) |
| Published, Audit log | Next / Previous only | page bar (50) |
| SEO duplicates, SEO changes | Next / Previous only | page bar (50) |
| SEO issues (pages of one rule) | first 300 only | page bar (100 a page), all pages reachable |
| Title list | latest 300 only | page bar (50) |
Short fixed tables (SEO overview, crawlers 14 days, AI costs, settings) need no paging. The bulk duplicate page keeps its
"Show all" link (the button always covers the whole list).

## Tests
`PublishTest::testFileNameKeepsTheWholeTitle` (the 1 Dec title; an extreme title cut at a word boundary). Full suite 1 Dec: 199 of 199 OK.

## Staging check (1 Dec 2026, SFA, user #4)
14 module pages 200, each wrapped and carrying the dropdown script (after jQuery and Select2 in the page). Page bars: audit
"101–150 of 1,493", SEO duplicates page 4 "151–200 of 458" with filters kept, SEO changes "1–50 of 83", issues of rule
`title_long` page 2 "101–200 of 201" (was capped at 300 rows).
Not checked in a real browser (staging is only reachable on the server): the look of the dropdowns needs a glance after go-live.

## Going live (needs approval)
New release only (no database or site changes), `php-fpm8.5 -t` + reload. Rollback: point `current` back to `2026-12-01c`.

## Go-live — 1 Dec 2026 (times UTC)
| Time | Step |
|---|---|
| 09:05 | `rollback.sh` in `/root/automation-backups/adminux-golive-202612010905/` (no database changes, so no dump). |
| 09:23 | Full suite 199/199 OK. Commit af06fa5, tag `release-2026-12-01d`, worktree, `current` → `2026-12-01d`, `php-fpm8.5 -t`, reload. |
| 09:24–09:27 | 16 module pages × 2 sites: 200 for user #4, each wrapped with the dropdown script; logged out 302; home pages 200. Page bars live: SFA duplicates "101–150 of 980", DA "of 1,229", audit page 2, SFA issues `title_long` page 2 "101–200 of 627" (was capped at 300). No new errors after the switch. |

**Rollback:** `rollback.sh` (points `current` back to `2026-12-01c` and reloads PHP).
