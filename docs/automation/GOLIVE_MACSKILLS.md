# AUTO_COURSE: Macskills runbook (staging, then live)

Sites: **MSC** = macskillsdevelopment.com (`/var/www/macskills`, DB `macskills`) and **MSO** = macskillsdevelopment.org
(`/var/www/macskills-org`, DB `macskills_org`). Server `lamponubuntu`: Apache + PHP-FPM **8.4** (use `php8.4`, not
`php8.5`), CodeIgniter 4.7.6. The plan was approved on 2026-11-30 (Milestone 0 plan, decisions D1–D8).
This file follows `DEPLOYMENT.md`; only the differences are listed here.

## Differences from SFA/DA
| Topic | Macskills |
|---|---|
| Scheduler (`automation.scheduler`) | MSC `comcentres` (App\Services\ComSchedules, 5 centres); MSO `nairobiweekly` (App\Services\NairobiSchedules) |
| Importer change | **Not** the SFA/DA files. Each Macskills site has its own importer fork; apply A2 with `php8.4 tools/macskills/apply_a2.php <site-root>` (adds `$extraFolderIds`, `listAllFiles()`, `blockingIssues()`; backups `*.pre-automation`) |
| Site wiring | `php8.4 tools/macskills/apply_wiring.php <site-root> /opt/datacrest-automation/current/src` does the Autoload, Filters and Routes edits (each anchor must match once or nothing is written; backups `*.pre-automation`; refuses to run twice) |
| Content style | Macskills house style: `automation:setting set auto_course.content.style '{"intro_heading":false}'` (both brands). Without it every generated course fails the parser round trip (both Macskills parsers drop the "Introduction" heading). |
| Admin menu | One "Course automation" group in `app/Views/templates/admin-header.php` (different layouts per site), shown only when `automation.brandCode` is set |
| Web root | The app root is the web root; the module stays in `/opt/datacrest-automation/...` (outside it) |
| Auth | Site `AdminAuth` (global, deny-by-default, userType 1/4) runs before the module's own permission checks. MSC has **no userType 1 account** yet: create one with Add User first |
| Sheet column A | MSC "Approve" (`autoPost=false`), MSO "Hold" (`autoPost=true`); both supported |
| Cron file | `/etc/cron.d/datacrest-automation` (root), `www-data`, `php8.4`, one flock per site |

## Staging (no root needed after the root prep script)
1. Root runs `root-prep-staging.sh`: dumps + restore test, `macskills_stg` / `macskills_org_stg` / `auto_test_msk`, column-level cross-brand grants.
2. `fill-staging-env.sh` puts the staging DB passwords into each staging `.env` and the engine's `.env.testing`.
3. Engine tests: `php8.4 vendor/bin/phpunit` (full suite) in the engine work copy.
4. Per staging site: `php8.4 spark migrate -n 'Datacrest\Automation'`, then `php8.4 spark automation:install`, then `php8.4 spark automation:health`.
5. `php8.4 spark automation:permission grant <userID> 'auto_course.*'`, then enable `AUTO_COURSE` and `auto_course.enabled`.
6. Serve the site locally: `php8.4 -S 127.0.0.1:8081 index.php` (MSC) or `:8082` (MSO). Reach it over an SSH tunnel.
7. Pilot A (recommendations only). Then publishing against **staging copies** of the Sheet and a test docs folder (never the live ones), then Pilot B.

## Live (per site, owner sign-off each time; .org first, .com a week later)
Same order as `DEPLOYMENT.md` §0–§8, with these exceptions:
- `php8.4` everywhere.
- The A2 importer patch instead of copying SFA files.
- The menu edit.
- The scheduler values above.

**Undo per site:**
- Remove the `automation.*` lines from `.env` (pages → 404, menu hidden).
- Restore the `*.pre-automation` files.
- Run `automation:uninstall --all --yes`, after a dump.
