# AUTO_COURSE — content rules (1 Dec 2026) and the title list

**Status:** content rules set on live (settings only) 1 Dec 2026; **code LIVE on both sites since 1 Dec 2026 07:34 UTC** (release `2026-12-01c`, owner approved "Yes, push to live").
Branch `auto-course-title-list`.

## 1. Content rules requested by the owner (1 Dec 2026)
| Rule | How |
|---|---|
| 10 days: 18 modules · 5 days: 10 modules | setting `auto_course.content.style` → `modules` (live, both sites) |
| 5 topics (bullets) per module, not bold | `topics_per_module` [5,5] (live); topics are already plain bullets in the Word file |
| 11 target audience items · 12 objectives, bullets not numbers | `audience_items` [11,11], `objective_items` [12,12] (live); objectives are already "•" bullets |
| Introduction: 2 paragraphs of about 6 lines (≈90–110 words each) | `intro_paragraphs` [2,2], `intro_words` [170,230] (live) |
| SEO-friendly wording throughout | `auto_course.brand.writing_guidelines` (live, both sites) |
| No duration / number of days in the introduction | guideline (live) + **new must-pass check `intro_no_duration`** + prompt line (code) |
| Never mention Kenya | guideline (live) + **new setting `auto_course.content.avoid_words` (["Kenya"]) and must-pass check `avoid_words`** (code) |
| No lines separating sections | already: the Word file has no dividers |
| Keep the original title, ending "Training Course" | the title is fixed (the AI never changes it); the title list adds "Training Course" (below) |

The prompt (generate.v4 / revise.v4) now states the exact counts and paragraphs from the settings (it said "2–3 paragraphs" before).
The house rule that one topic in each module is a practical activity ("Case study: …", "Exercise: …") stays.

DA keeps its "Course Objectives" label. Course 29991 (11 modules, published 1 Dec) is unaffected.

## 2. Title list (Automation → Title list, `admin/automation/courses/list`)
Staff paste course titles (client requests, experience in the industry), one per line, with one training area, a duration
(a line may end with `| 10` or `| 5`), where they come from, and an optional note for the writer.
- Each title: list numbers/bullets dropped, wording kept, a trailing "Course"/"Training" replaced and "Training Course" added.
- Checked when added, like "Write a specific course": existing course or rejected title, already being written, twice in the list,
  already waiting in the list. Titles that fail are shown with the reason and kept as "Not added".
- Titles that pass wait and are started oldest first while today's generation limit has room (`auto_course.limits.generations_per_day`,
  10): straight away when added, and by the background worker every minute after that (so the rest start the next day).
- Started titles become ordinary generated courses (source `list`) and go through checks, review and approval as usual.
  Nothing is published without approval.
- A waiting title can be removed. Pausing AUTO_COURSE (or setting `auto_course.title_list.enabled` false) stops starting; titles keep waiting.
- Permission: `auto_course.generate`. Audit: `generation.title_list_added`, `generation.title_list_removed`.
- New table `course_title_requests` (migration 2026-12-05-090000). The sites' own tables are not touched.

## Tests
`tests/AutoCourse/TitleListTest.php` (5): title cleaning and `| 10`; checks + daily limit + next-day start; no double entries + remove;
nothing starts while paused; empty list refused. `GenerationTest`: `intro_no_duration` (two cases) and `avoid_words`.
`MigrationTest` counts the new migration (rolled back first). Full suite 1 Dec: 197 of 198, the one failure the migration count, fixed and rerun OK.

## Staging trial (1 Dec 2026, SFA, admin as user #4)
- Page 200. Pasted 4 lines: 2 added and started at once (one 5-day, one 10-day via `| 10`), "Monitoring and Evaluation" refused
  (existing course), the repeat refused (twice in this list).
- With the daily limit at 0 a title waited; after the limit was restored, the worker started it ("title list: started 1").
- The AI writing itself could not run on staging (no AI key there, by design); the prompt text was checked by hand and with the tests.

## Going live (needs approval)
New release + `automation:install` on both sites (creates the one new table), `php-fpm8.5 -t` + reload, then
`automation:setting set auto_course.content.avoid_words '["Kenya"]'` on both sites. Rollback: point `current` back to the previous release
and reload (the new table can stay; it is unused by the old code).

## Go-live — 1 Dec 2026 (times UTC)
| Time | Step |
|---|---|
| 07:34 | Backup `/root/automation-backups/titlelist-golive-202612010734/` (automation_settings + migrations of both sites) + `rollback.sh`. Tag `release-2026-12-01c` (f276b5c), worktree, `current` → `2026-12-01c`, `php-fpm8.5 -t`, reload. |
| 07:34 | `automation:install` on both sites: `course_title_requests` created (migration batch 7). `auto_course.content.avoid_words` = ["Kenya"] on both. Both modules ON and running. |
| 07:35–07:37 | Title list, Generated courses, Write a specific course, Overview, SEO (and SFA bulk) pages 200 for user #4 on both sites; title list 302 when logged out; home pages 200. Room today: SFA 9, DA 10. Health OK (30 tables). No new errors after the switch (only the usual bot URLs). |

Unrelated, noted: MySQL was restarted by unattended-upgrades at 06:05:50 UTC (libevent update), about 4 s; DA logged ~190 "Unable to connect" errors then.

**Rollback:** `rollback.sh` in the backup folder (points `current` back to `2026-12-01b` and reloads PHP). The new table and setting can stay.

## Up to 1,000 titles — LIVE 1 Dec 2026 19:05 UTC (release `2026-12-01i`, owner: "Yes, do both")
One paste takes up to 1,000 titles. Quick checks (repeats, already waiting, length) run on every line; the full check against
existing courses runs for 40 s, the rest is checked when each title starts (a failing one becomes "Not added" then). After a long
paste the worker starts the first titles within a minute. The area list is read once per 30 s during checks.
Staging: 1,000 titles in 47 s (178 fully checked at once). Tests: `TitleListTest` (8). Full suite 217/217 with "publish as generated".
Rollback: `/root/automation-backups/title1000-golive-202612011905/rollback.sh` (back to `2026-12-01h`).
