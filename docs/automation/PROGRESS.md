# AUTO_COURSE progress

| Milestone | Status | Date |
|---|---|---|
| 0 Technical audit + architecture | Approved by owner | 2026-11-26 |
| Prerequisites | Done: Git (module + both build copies + live snapshots), verified DB dumps, isolated staging DBs + local staging sites, test DB + PHPUnit harness. Drive upload route: owner will move folders to a Workspace Shared Drive (robot uploads directly); OAuth tool kept as fallback; run bin/drive-check.php after the move | 2026-11-26 |
| 1 Foundation | Approved by owner — MILESTONE_1.md | 2026-11-26 |
| 2 Catalogue analysis + Recommended Courses | Approved by owner — MILESTONE_2.md | 2026-11-26 |
| 3 Generation, validation, content approval | Approved by owner — MILESTONE_3.md | 2026-11-26 |
| 4 Publishing (Drive upload → existing importer → checks) | Approved by owner — MILESTONE_4.md | 2026-11-26 |
| 5 Overview, pipeline, published history, costs, audit, settings, pause, digest | Approved by owner — MILESTONE_5.md | 2026-11-27 |
| 6 Hardening: concurrency + E2E tests, security pass, safe uninstall, runbook, admin guide | Approved by owner — MILESTONE_6.md (146 tests). Go-live not started: needs authorisation per DEPLOYMENT.md | 2026-11-27 |

No live code, live database data, live crontab or Apache config was changed. Additive only: new MySQL databases/users
(auto_stg_sfa, auto_stg_da, auto_test), Composer at /usr/local/bin/composer, two local PHP dev servers on 127.0.0.1.

Milestone 1 (2026-11-26): module code on branch `milestone-1-foundation`; 10 new tables only in auto_stg_sfa, auto_stg_da
and auto_test; 4 small edits in each STAGING site copy (backups `*.pre-automation`). Live untouched.

Milestone 2 (2026-11-26): branch `milestone-2-recommendations`; 3 more new tables in staging/test DBs; staging-only SELECT
grants between the two staging DBs for cross-brand titles. Live untouched (no tables, no grants).

Milestone 3 (2026-11-26): branch `milestone-3-generation`; 4 more new tables in staging/test DBs; .docx writer + round trip
through the sites' own CourseDocParser. Live untouched.

Milestone 4 (2026-11-26): branch `milestone-4-publishing`; 1 new table (`course_publications`) in staging/test DBs; the shared
importer change (extra folders) on the STAGING copies only (backups `*.pre-m4`); AUTO_COURSE switched on in DA staging for the
rehearsal. Transaction fix for M1–M3 code (Tx helper). No Google call, no live change.

Milestone 5 (2026-11-27): branch `milestone-5-admin`; no new tables; reporting pages, validated settings page, pause controls,
permissions UI, summary e-mail command. Staging only; live untouched.

Milestone 6 (2026-11-27): branch `milestone-6-hardening`; DEPLOYMENT.md + ADMIN_GUIDE.md; automation:uninstall replaces the
unsafe migrate:rollback instructions (staging incident: site batch 1 rolled back on auto_stg_da, restored from dump the same
minute); clean reinstall of DA staging by the runbook. Live untouched.

SFA go-live (2026-11-26 22:00 UTC, owner authorised): module live on skillsforafrica.org from /opt/datacrest-automation/current
(release-2026-11-27d); 18 tables in skills_connect; publishing OFF; cron not yet installed; pilot with real AI done
(3 recommendations, 2 courses; prompt/scoring fixes b–d from the pilot). Details and undo: GOLIVE_SFA.md.
