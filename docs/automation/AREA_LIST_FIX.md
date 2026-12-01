# Training-area dropdowns: the site's active areas (1 Dec 2026)

**LIVE on both sites since 1 Dec 2026 10:13 UTC** (release `2026-12-01f`, owner approved "Yes, push to live").

## Problem (reported by the owner)
- "Trade And Trade Policy Training Courses" (SFA area 74) was missing from the Title list's area dropdown.
- The dropdown had blank entries.

Cause: area lists were built from the course index (areas that have published courses). Area 74 has none yet; and 81 published SFA
courses are filed under areas 13, 32 and 38, which no longer exist in `faculties`, so they appeared as nameless areas.

## Fix
`CatalogueAnalysis::areas()` now reads the site's `faculties` (active ones, `facultyStatus = 1`) with course counts from the index
(LEFT JOIN). Every area dropdown and area check uses it (Title list, Write a specific course, recommendations, filters, settings).
Automatic gap discovery (`pickGapAreas`) still only picks areas that have courses, unless an area is a priority area.
The importer already reads all `faculties`, so a first course can be published into an empty area.

Live counts: SFA 64 areas (area 74 included, no blanks); DA 70 (11 new areas without courses now offered).
Test: `TitleListTest::testANewAreaWithoutCoursesCanBeChosenAndUnnamedAreasAreNot`. Full suite 213/213 OK.

## Go-live — 1 Dec 2026 (UTC)
| Time | Step |
|---|---|
| 10:13 | `rollback.sh` in `/root/automation-backups/areas-golive-202612011013/` (no database changes). Tag `release-2026-12-01f` (ca1f29e), worktree, `current` → `2026-12-01f`, `php-fpm8.5 -t`, reload. |
| 10:14 | 10 module pages × 2 sites 200. Area dropdowns (Title list, Write a specific course, Ask for recommendations): SFA 64 with Trade and Trade Policy, DA 70 with Tourism…, no blank entries. No new errors. |

## Courses under deleted areas: restored 1 Dec 2026 18:49 UTC (owner: "Restore 2 areas", "Yes, do both")
81 published SFA courses were filed under deleted areas 13 (1), 32 (32) and 38 (48), on no area page. The old names were in no
backup (not even the Dec 2025 dump), so the areas were recreated under their old IDs with new names:
| ID | Name | Address | Courses |
|---|---|---|---|
| 32 | Economics and Econometrics Courses | /category/economics-and-econometrics-courses | 32 |
| 38 | Software Development Courses | /category/software-development-courses | 48 |
Course 27033 (AI for Humanitarian Logistics) moved from area 13 to 7 (Humanitarian, Rural Community Development).
Backup and undo SQL: `/root/automation-backups/areas-restore-202612011849/`. After the change: SFA page cache, the cached area
lists (`sfa_faculty_cats`, `sfa_nav_areas_v1`, `sfa_footer_top_areas`) and the sitemap cache cleared. Both area pages 200 (with and
without /ke/) listing 32 and 48 courses, both in the menus and in sitemap-pages.xml.
