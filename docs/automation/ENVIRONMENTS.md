# Environments for AUTO_COURSE (set up 2026-11-26)

| | Live | AUTO_COURSE staging (isolated) | Automated tests |
|---|---|---|---|
| SFA code | /var/www/skillsforafrica.org/core | /var/www/auto-stg/sfa/{core,public_html} | — |
| DA code | /var/www/data-afriqueconsultancy.org/core | /var/www/auto-stg/da/{core,public_html} | — |
| Module code | (not installed yet) | (installed at Milestone 1) | /var/www/datacrest-automation |
| Database | skills_connect / dataafrique_db | auto_stg_sfa / auto_stg_da (own users, no access to live DBs) | auto_test (user auto_test) |
| URL | public | http://127.0.0.1:8096 (SFA), :8097 (DA) — local only, use an SSH tunnel | — |
| Redis | 2/3, 4/5 | 6/7 (SFA), 14/15 (DA) | — |
| Mail | real | 127.0.0.1:2525 (nothing is sent) | — |
| OpenAI | key set | **blank** (add a key with a hard spend cap when Milestone 2 testing needs it) | mocked |
| Google | live sheet + folder | **disconnected** (CourseImport sheet/folder ids blank, key path invalid) until test folders exist | mocked |
| Cron | yes | none | — |

Staging data = copy of live catalogue on 2026-11-26: all table structures; data for courses, faculties, centers, countries,
course_faqs, ai_faq_queue, courseoutlines, reference tables, schedules from 30 days back, staff users only.
No applicants, invoices, contacts, e-mail logs or analytics. Refresh with the mkstg procedure (drop + recreate the stg DB).

The older `new.` staging sites still share the LIVE database and are not used for AUTO_COURSE.

## Operations
- Start/restart the local staging servers: `/var/www/auto-stg/start.sh` (they do not survive a reboot).
- SSH tunnel to view them: `ssh -L 8096:127.0.0.1:8096 -L 8097:127.0.0.1:8097 root@<server>` then open http://localhost:8096/admin.
- Tests: `cd /var/www/datacrest-automation && php8.5 vendor/bin/phpunit` (credentials in uncommitted `.env.testing`).
- DB credentials for staging/test users: /root/automation-backups/staging-db-credentials.txt (root only).

## Backups and version control
- Full dumps of both live DBs before Milestone 1: /root/automation-backups/pre-milestone1-202611261054/ (SHA256SUMS verified).
  Still no automatic server backups — enable droplet backups.
- Git: module repo /var/www/datacrest-automation (tag milestone-0); site build copies
  /var/www/{skillsforafrica.org,data-afriqueconsultancy.org}/upgrade/build — `main` = build copy baseline
  (tag baseline-pre-auto-course), branch `live-snapshot` / tag live-20261126 = exact live core/app + public code.
  `.env`, keys, vendor and writable are ignored. No remote is configured (nothing leaves the server).

## Google sign-in for uploads (decided 2026-11-26)
- Secrets folder: /etc/datacrest-automation (root:www-data 750), outside web roots and Git.
- Owner steps: create a "Desktop app" OAuth client in the robot's Google Cloud project (app published "In production",
  scope drive.file), copy its JSON to /etc/datacrest-automation/google-oauth-client.json, then run
  `php8.5 /var/www/datacrest-automation/bin/google-oauth-setup.php start` → open link as the folder owner → Allow →
  `… finish '<address>'` → `… check`.
- Status: NOT needed if the folders move to a Shared Drive (owner plans this). Only use if they stay in My Drive.
- After moving folders to the Shared Drive: add the robot as Content manager, then run `php8.5 /var/www/datacrest-automation/bin/drive-check.php` (read-only).

## AUTO_COURSE module on staging (Milestone 1)
Both staging copies load the module from /var/www/datacrest-automation/src (psr4) and have `automation.*` keys in
their .env. Status page: http://127.0.0.1:8096/admin/automation (SFA) and :8097 (DA) — staff login + `auto_course.view`
+ module enabled. Commands: see MILESTONE_1.md. No worker cron is installed on staging; run `automation:work` by hand.

## Milestone 2 on staging
Cross-brand titles: each staging DB user has SELECT on 7 columns of the other staging DB's `courses` and 2 of `faculties`
(`automation.crossBrandCode/crossBrandDatabase` in .env). `/var/www/auto-stg/stg_seed_fake_ai.php <core> <areaId>` runs one
recommendation request with CANNED AI answers (no OpenAI key on staging; real AI calls need explicit authorisation).

## Milestone 3 on staging
`/var/www/auto-stg/stg_generate_fake_ai.php <core> <recId> [bad]` queues + runs a generation with CANNED AI answers
(`run:<recId>` only runs queued jobs). DA staging has `auto_course.content.style = {"objectives_label":"Course Objectives"}`.

## Staging rehearsal scripts (staging only; run as www-data)
- `php8.5 /var/www/auto-stg/stg_publish_rehearsal.php <core> <generationId> [nodates]` — Milestone 4 path with an in-memory
  Drive + sheet and the REAL site importer (scan + addApproved). Notifications are printed, never mailed.
- `php8.5 /var/www/auto-stg/stg_da_prepare.php` — switched AUTO_COURSE on in DA staging and created one approved course
  (canned AI answers). Already run once.
- Staging courses posted by rehearsals: SFA 29989, 29990; DA 49989 (staging DBs only).
