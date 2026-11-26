# Milestone 6 — Hardening, tests, runbook and admin guide (approved by owner 2026-11-27)

Branch `milestone-6-hardening`. Staging only. Live is untouched. **Go-live is not part of this milestone:** it needs the owner's go-ahead and follows DEPLOYMENT.md.

## Delivered
- **DEPLOYMENT.md:** the go-live runbook, site by site. Each step comes with its undo. It covers:
  - backups;
  - a frozen release in `/opt/datacrest-automation/releases/<date>`, so later repo work never changes live;
  - the 3 site edits and the `.env` keys;
  - database install;
  - settings;
  - publishing (folder, the 3 shared importer files, `extraFolderIds`, test sheet first);
  - the www-data cron lines (worker every minute; publish monitor at :05/:20/:35/:50, after each import; nightly index; 07:00 summary);
  - emergency steps.
- **ADMIN_GUIDE.md:** a plain-language guide for staff. It covers the course journey, every page, what to do for each problem status, and how to pause.
- **Concurrency tests (real races):** `ConcurrencyTest` releases 4 separate PHP processes, each with its own database connection, at the same moment. It shows:
  - 40 jobs → each is claimed exactly once, with one attempt each;
  - 12 AI calls against a $0.25 day → exactly 3 are reserved and the budget is never exceeded;
  - 4 simultaneous "Generate" clicks on one recommendation → exactly one course and one job.
  
  Run 5 times in a row: all passed.
- **End-to-end test:** one test follows a course from the recommendation request to Published. It then checks the published history, costs (3 AI calls), the empty pipeline, the empty "waiting" list, the audit trail (7 key actions) and the event order. No job is left behind.
- **Security pass over M1–M5:**
  - **Output:** every unescaped view output is a number, an internal constant or a URL-encoded query.
  - **SQL:** every interpolation is a constant or validated (the cross-brand DB name is matched against a pattern).
  - **Requests:** all POST routes are under CSRF and the staff filter; there is no direct `$_GET`/`$_POST`.
  - **AI prompts:** they carry no customer, registration or contact data.
  - **Fixed:** the two `log_message` calls now redact secrets. Redaction now also covers Google access tokens (`ya29.…`) and refresh tokens (`1//…`), with a test.

## Found and fixed: the documented rollback could undo the site's own migrations
- **What happened.** M1–M4 said "rollback = `spark migrate:rollback -n 'Datacrest\Automation'`". While reinstalling on DA staging, repeating it rolled back the **site's** batch 1 (`CreateAnalyticsCategoryEvents`, `CreateAnalyticsCourseEvents`). CodeIgniter rolls back **by batch and ignores `-n`**.
  - On live this could hit the site's tables even on the first run, if the site had run a migration after ours.
- **Impact:** staging only (`auto_stg_da`). Both tables were empty there. They and their 2 migration records were restored from the dump taken just before. The structure is verified identical and `migrate:status` matches.
- **Fix:** a new `automation:uninstall` (`Foundation/Support/Uninstaller`).
  - It undoes **only** migrations recorded under `Datacrest\Automation`, newest first. `--steps N` or `--all`, and `--yes` is required.
  - It refuses any class outside the module.
  - Test: a site migration in a *later* batch stays untouched, and so does its table.
  - All docs (M1–M4, DEPLOYMENT) now say to use it, with a warning never to use `migrate:rollback` for the module.

## Clean reinstall on DA staging (following DEPLOYMENT.md exactly)
1. `automation:uninstall` equivalent (see above) → 0 automation tables, site data intact (49,693 courses, 2,007,798 dates).
2. `migrate -n 'Datacrest\Automation'` (4 migrations, 18 tables) → `automation:install` → `automation:health`. The only warnings were the settings still to be made.
3. Runbook step 4 by CLI: grant `auto_course.*`, set prices, set budget, set the DA house style, enable the module and the feature flag. Health → module "enabled and running".
4. **The course DA had already published in M4 was refused before any AI call** (it matches an existing course).
5. A new title was generated with canned AI answers (quality 87.8), approved, sent, listed and posted by **DA's real importer** as Course ID 49990 with 52 dates. Monitor → **Published**, all 10 checks passing.

## Tests
**PHPUnit: 146 tests.**
- New in M6:
  - concurrency (3);
  - end to end (1);
  - token redaction (1);
  - the uninstaller (1).
- See the run recorded in PROGRESS.md.

## Open items for the owner (unchanged unless noted)
- **Go-live:** authorisation, site by site (DEPLOYMENT.md), and the cron lines.
- **AI:** OpenAI key, models and prices for a pilot; real AI calls need authorisation.
- **Drive:**
  - the Shared Drive folder with the robot as Content manager, or use the owner sign-in (`--setup-folder`);
  - a test folder and test sheet for the first real upload.
- **Certificates:** are they issued? Any mention is blocked today.
- **Server:** working backups.
- **Live data:** 68 orphan date rows for deleted course 29987 on live SFA.
- **Importer:** a fix so it never marks a rolled-back course "Added".
- **Secrets folder:** the OAuth client files in `/etc/datacrest-automation` are readable by every user (644). They should be `chmod 640` with group www-data, like the token file.
