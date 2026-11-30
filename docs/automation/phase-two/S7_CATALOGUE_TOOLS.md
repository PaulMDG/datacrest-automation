# Phase Two — milestone S7: duplicate-course workbench (AUTO_SEO_GEO)

**Status:** built and tested on the isolated staging copies on 30 Nov 2026. **Not on live.** Branch `phase-two-s7-catalogue`.
Course structured data (the other half of S7 in the roadmap) has been live since 28 Nov (P1 fixes).

## What S7 adds
| Part | Detail |
|---|---|
| Duplicate search | `DuplicateFinder`, read-only towards the site, in resumable steps (job `auto_seo_geo.duplicates`, or `automation:seo duplicates`). It finds two kinds of group. **Same address:** published courses sharing one slug; only the oldest opens at `/course/{slug}`. **Same meaning:** per training area, title pairs at or above the threshold (default 0.95, Settings → SEO), using the Phase One title vectors (no new AI calls), joined into groups (max 50 courses). |
| Speed | An exact Cauchy–Schwarz bound on the first 64 values skips most pairs before the full comparison; the result is identical (tested against a brute-force comparison). **Results:** DA staging 49,694 courses, 24.3M pairs, full comparison for 3.8M, **245 s, 77 MB**. SFA staging 29,812 courses, **82 s**. |
| Facts per course | Title, address, created and modified dates, **upcoming dates**, **applications**, and whether it opens at its address. Each group also gets a **suggestion**. Same address: keep the reachable course, and warn when an unreachable one has applications. Same meaning: keep the course with the most applications, then upcoming dates, then the oldest. |
| Decisions (L3) | Someone with `auto_seo_geo.decide` records one of: keep all, not a duplicate, merge (keep one, 301 the others), keep one and unpublish the others, or retitle. Someone with `auto_seo_geo.approve` approves it or sends it back. Every step goes in the audit log, which the group page shows as history. |
| Changes | If the courses in a decided group change, the group becomes **changed** and must be decided again before approval. When a group disappears from the site (for example, someone fixed it), it becomes **gone**; when it comes back with the same courses, the decision is restored. |
| To-do list | **Approved actions (CSV):** one row per course with "keep", "unpublish and 301-redirect to /course/…", "unpublish" or "give a distinct title and slug". |
| Admin | SEO → **Duplicate courses**: counts by kind and status; filters by kind, status, area and title words; group page with facts, suggestion, decision form, approve / send back and history; "Search again". |
| Tables | Migration `2026-12-03-090000_CreateAutoSeoCatalogueTools`: `seo_dup_groups` and `seo_dup_pairs` (new tables only). |
| Settings | `auto_seo_geo.duplicates.schedule` (weekly search, needs a cron line) and `auto_seo_geo.duplicates.min_similarity` (0.90–0.99). |

**Nothing on the website changes.** No course is unpublished, renamed or redirected by S7. Applying approved decisions automatically, with versions and one-click undo, is S4 (change management). Until then, course editors work from the CSV.

## Test results
**Automated:** 6 tests in `tests/AutoSeo/DuplicatesTest.php`, covering:
- both kinds of group, with connected meaning groups (3~4~5) and areas and unpublished courses respected;
- the bound gives exactly the brute-force pairs, even in one-area steps;
- the decision workflow (wrong keep refused, nothing to approve, approve, CSV actions, audit trail, the site tables untouched, a new decision needs new approval, send back);
- membership change → changed (approval refused), gone, and the decision restored;
- the suggestion rules;
- the job chaining.

`MigrationTest` was updated (8 module migrations; the newest step removes only the S7 tables). **Full suite: 181 tests OK.**

**Staging:**
- **DA:** 303 same-address groups (618 courses), matching the audit exactly, and 858 same-meaning groups (1,772 courses).
- **SFA:** 525 same-address groups (1,127 courses) and 579 same-meaning pairs in 455 groups (954 courses), both matching the audit exactly.
- **Workbench on DA staging:** the list, a title filter, a group page, recording a merge, approving it and the CSV export all worked; the audit log shows decided and approved.

**Example of why people decide:** "HR Management, HR Analytics & Workforce Transformation" and "**Advanced** HR Management, HR Analytics & Workforce Transformation" score above 0.95. Whether the "Advanced" level makes them truly different courses is a business call.

## Going live (needs approval)
1. Release, then `systemctl reload php8.5-fpm` (web code changed), then `automation:install` on both sites (2 new tables).
2. Grant `auto_seo_geo.decide` and `auto_seo_geo.approve` to the staff who will decide and approve (two people, ideally).
3. Run `automation:seo duplicates` once per site: about 2 minutes for SFA and 5 for DA.
4. Optional: a weekly cron (Sundays, for example `0 1 * * 0` SFA and `30 1 * * 0` DA, UTC), plus the setting.

## Go-live — 30 Nov 2026 (both sites, owner approved "Yes, push to live")
Times UTC.

| Time | Step |
|---|---|
| 11:49 | Backup of the automation tables + `migrations` and the crontab → `/root/automation-backups/s7-golive-202611301149/`. Release `2026-11-30c` (tag `release-2026-11-30c`, commit 979280d; includes the 30b fixes) switched in. `automation:install` on both sites: 8 module migrations, 26 tables. `systemctl reload php8.5-fpm`. Pages OK; the workbench is behind the staff login. |
| 11:50 | First search. **SFA:** 525 same-address groups (1,127 courses), 455 same-meaning groups (579 pairs, 954 courses), 105 s. **DA:** 303 same-address groups (618 courses), 926 same-meaning groups (1,022 pairs, 1,911 courses), 276 s. Both match the audit exactly. |
| 11:52 | Weekly cron: Sundays 01:00 (SFA) and 01:30 (DA) UTC, with flock; setting `auto_seo_geo.duplicates.schedule` on. |

No new errors in the site or PHP logs. User #4 holds `auto_seo_geo.*`, which includes decide and approve; other staff need these granted. Nothing has been decided yet, and nothing on the website has changed.

**Rollback:** `/root/automation-backups/s7-golive-202611301149/rollback.sh` restores the crontab, points `current` back to 2026-11-30b and reloads PHP; add `--tables` to also drop the 2 tables.
