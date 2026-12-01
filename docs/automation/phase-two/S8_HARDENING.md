# S8 — hardening (1 Dec 2026)

Branch `s8-hardening` (from `main`, with the live line merged in). Full suite 208/208 OK (1 Dec). **LIVE on both sites since 1 Dec 2026 09:46 UTC** (release `2026-12-01e`, owner approved "Yes, push to live").

## Security pass (AI courses + SEO, all admin pages and actions)
| Area | Checked | Result |
|---|---|---|
| Access | all 51 routes: every one has `adminauth` + `csrf` + a module permission filter | OK |
| Finer permissions | the 4 POST actions filtered only by "view" (recommendation bulk, SEO duplicate action, bulk, change action) and the Word download | each checks decide / approve / publish in the controller before doing anything — OK |
| Staff without permissions | staging, logged-in staff user with no automation rights | 403 on every page tried — OK |
| CSRF | staging POST with no token / wrong token / cross-site header | refused (303 / 303 / 403), nothing written — OK |
| SQL | every query built with variables | bound parameters; the two interpolated values are a whole number (time-zone offset) and a fixed SQL fragment — OK |
| Output | every `<?= … ?>` not wrapped in `esc()` | numbers, fixed labels, or the course preview (built from `htmlspecialchars`-escaped text) — OK |
| Secrets | site logs (both sites, all days), audit table, job errors, generation errors | no keys or tokens; the "sk-…" matches are course addresses containing "risk-…" — OK |

**Found and fixed (on this branch):**
1. **Settings page could silently reset the owner's house-style rules.** The style editor only knew the older fields; saving any
   setting rebuilt the style from those fields, dropping 5 topics / 11 audience items / 12 objectives / 2 paragraphs / intro length
   back to the defaults. Now the form shows every rule (min–max per count) and a rule not shown is kept as it is.
   Tests: `ReportsTest::testSettingsAreValidatedBeforeSaving` (+ staging: saving the old-style form kept every rule; changing topics to 4–5 saved).
2. **"Words never used" (Kenya) and "Start titles from the Title list" were only changeable from the command line.** Both are now on
   Settings → Generation.

**Noted, not changed:**
- The SEO services (decide / approve / apply / undo) rely on the controllers' permission checks; the command line runs as the operator.
  A second check inside the services would only matter if new callers are added: keep in mind.
- DA logs ~800 "disallowed characters `${s.scheduleID}`" a day: crawlers retrying links from the pre-redesign course page (live
  pages no longer contain them). Harmless.
- MySQL is restarted by unattended-upgrades when a library updates (1 Dec 06:05 UTC, ~4 s).
- `slatesafi.service` crash-loops (missing working directory), unrelated to these sites.

## Branches
`main` had the MacSkills adapter work (9 commits) that the SFA/DA live line never included; the live line (Phase Two S1–S7, P2,
bulk decisions, title list, admin UX) was not on `main`. This branch merges both (no conflicts), so the next release for SFA/DA
and for MacSkills comes from one line. All older milestone branches are contained in it.

## Documents
- [RUNBOOK.md](../RUNBOOK.md) (new): cron jobs, health, pausing, releasing, rollback, page cache, logs, server notes.
- [ADMIN_GUIDE.md](../ADMIN_GUIDE.md): Title list, house style, SEO pages (issues, duplicates, bulk, changes and undo), page bars.

## Go-live — 1 Dec 2026 (times UTC)
| Time | Step |
|---|---|
| 09:46 | Backup `/root/automation-backups/s8-golive-202612010946/` (automation_settings of both sites) + `rollback.sh`. Tag `release-2026-12-01e` (f246206), worktree, `current` → `2026-12-01e`, `php-fpm8.5 -t`, reload. |
| 09:47 | 13 module pages × 2 sites 200 for user #4; settings 302 logged out; home 200. Settings → House style shows every rule (topics 5–5 …), "Words never used" = Kenya, the Title list switch. Stored house style unchanged on both sites. Health 10 OK each. No new errors. |

**Rollback:** `rollback.sh` (points `current` back to `2026-12-01d` and reloads PHP). `main` now equals this release.
