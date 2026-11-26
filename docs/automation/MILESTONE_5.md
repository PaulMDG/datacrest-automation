# Milestone 5 — Overview, reports, settings and pause controls (built on staging, awaiting review)

Branch `milestone-5-admin`, built on top of M1–M4. It runs on the staging copies only. Live is untouched.

## New pages (`/admin/automation/…`; same staff login, CSRF and same-site checks as before)
| Page | Who | What it shows |
|---|---|---|
| **Overview** (`/admin/automation`) | view | <ul><li>What is waiting (with links)</li><li>Published in the last 7 and 30 days</li><li>AI spend against the daily and monthly budget</li><li>Background jobs and when the worker was last seen</li><li>Pause buttons (only for users with `settings`)</li><li>Counts by status</li></ul> |
| **Pipeline** | view | <ul><li>Every course in flight, by stage: awaiting decision, approved, being written, content review, ready to send, sending / waiting for the importer, needs attention</li><li>Oldest first</li><li>Red when an item has waited longer than usual for that stage (7/7/1/3/3/1 days, or at once for "needs attention")</li></ul> |
| **Published** | view | <ul><li>History by local date range (default 90 days, at most 366), area and title</li><li>Course ID and link, quality, AI cost, upcoming dates, check result, expert reviewer</li><li>Total AI cost</li><li>**CSV download** (cells that a spreadsheet would read as formulas are neutralised)</li></ul> |
| **AI costs** | view | <ul><li>Per local day and per task/model: calls, errors, tokens, cost</li><li>Cost per published course</li><li>Budget now</li><li>In-flight calls are counted at their reservation, exactly like the budget guard</li></ul> |
| **Audit log** | view | <ul><li>Every decision, setting change, pause, permission change and publishing step</li><li>Filters: dates, action, entity, user</li><li>Read-only; unknown filter values are ignored, never put into SQL</li></ul> |
| **Settings** | `auto_course.settings` | the settings form, pause controls, fixed configuration, health, and **who may do what** |
| **Health** (`/admin/automation/health`) | view | the M1 status page (it moved here) |

## Settings page
- **Editable settings** (34, in 6 groups):
  - Publishing: mode, sending on/off, auto-send, alerts, checks.
  - Recommendations: schedule, limits, durations, priority/avoid areas, score weights.
  - Generation: limits, revision caps, quality threshold and weights, specialist topics, house style.
  - Brand texts: guidelines, audiences, industries.
  - AI: model per task, **prices**, daily and monthly **budget**.
  - Notifications: recipients, summary e-mail.
- **Every value is validated before saving** (`Foundation/Settings/SettingsSchema`). Examples:
  - ranges, such as a threshold of 50–100 and max 5 automatic revisions;
  - weights must add up to 100;
  - e-mail addresses are checked;
  - model names must match a strict pattern;
  - prices must be 0–1000;
  - areas must exist;
  - text fields are plain text, with any HTML removed.
- **One invalid field means nothing is saved.** Only changed values are written, each one audited. Each saved value has "reset to default".
- **Not editable here (shown read-only as "Fixed configuration"):** brand, website address, upload method, Drive folder, the folders the importer scans, and whether the importer posts automatically. Secrets appear only as **set / not set**.
- **Pause controls:**
  - **AUTO_COURSE pause** and **Emergency stop (all automation)**. Both are audited.
  - While paused, the pages stay readable and every other action gets 409. The settings routes keep working, so automation can always be resumed (new filter mode `automation:<permission>,admin`).
- **Permissions:**
  - Grant or remove the 7 permissions, or `auto_course.*`, for staff accounts only.
  - You cannot remove your own settings permission.
- **No outside calls from the page.** The Google and OpenAI checks remain `automation:health --live` and `automation:publish --check`.

## Summary e-mail
- **Setting:** `notify.digest` = off (default), daily or weekly (Mondays).
- **Cron (installed by the owner):** `php8.5 spark automation:digest` once a day, e.g. 07:00. It sends only when one is due and never twice for the same period. If there are no recipients it reports that and tries again on the next run.
- **Content:**
  - what is waiting;
  - what was published (with Course IDs);
  - AI cost, calls, errors and cost per published course;
  - the budget;
  - jobs that gave up;
  - any pause in force;
  - a link to the overview.
- **Preview / send now:** `automation:digest --preview [--weekly]`, `automation:digest --now`.

## Verified
- **PHPUnit:** 8 new tests in `ReportsTest` (140 in total, all passing). They cover:
  - the overview's waiting items and pause state;
  - the pipeline's stages, order and stuck flags;
  - published history by **local** date across the UTC midnight, range validation, and the 90-day default;
  - costs by local day, with reservations counted;
  - per task and per published course;
  - audit filters and a malicious filter being ignored;
  - 12 valid and 15 invalid settings inputs, plus every editable setting having a default;
  - the summary sent once per day and weekly only on Monday;
  - no recipients being reported.
- **Staging over HTTP (staff session, real data from the M4 rehearsal):**
  - all 10 pages return 200;
  - a reversed date range shows a clear error;
  - the CSV lists both published courses;
  - saving the threshold worked and was audited;
  - weights adding up to 160 were refused and nothing was saved;
  - pause: an ordinary action then returns 409 while settings still save;
  - resume, and reset to default;
  - removing your own permission was refused;
  - granting to a non-staff user was refused;
  - an unknown pause switch was refused.
- **View-only user:** reports load. Settings and pause return 403, and the Settings tab and pause buttons are hidden.
- **Summary preview** on staging lists the 2 published courses, the cost and the jobs that gave up.

## Rollback
- No new tables in this milestone.
- Revert the branch to go back to M4. The only route change is that the old status page moved to `/health`.

## Notes
- The status page at `/admin/automation` became the Overview; the old checks live at `/admin/automation/health`.
- The summary e-mail goes through the same notifier as alerts (the site's EmailService and SMTP).
