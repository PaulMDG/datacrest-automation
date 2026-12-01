# AUTO_COURSE — go-live runbook (live sites)

**Nothing in this file has been run on live.** Every step needs the owner's explicit go-ahead, site by site.
Do SFA first, run it for a week, then DA. Each step lists how to undo it.

## 0. Before anything
1. **Backups** (the server has no working backups; take these by hand):
   - `mysqldump --single-transaction` of `skills_connect` (or `dataafrique_db`) → `/root/automation-backups/<date>/`;
   - then check the dump restores into a scratch DB.
2. **Copies of every file touched below** go into `/root/automation-backups/<date>/files/`.
3. **Freeze a release** of the module so later work in the repo never changes live:
   ```
   git -C /var/www/datacrest-automation tag release-<date>
   git -C /var/www/datacrest-automation worktree add /opt/datacrest-automation/releases/<date> release-<date>
   ln -sfn /opt/datacrest-automation/releases/<date> /opt/datacrest-automation/current
   chown -R root:www-data /opt/datacrest-automation && chmod -R g+rX,o-rwx /opt/datacrest-automation
   ```
   Live points at `/opt/datacrest-automation/current/src`; staging keeps pointing at the repo.
   Then push the new tag to GitHub (section 9) so other servers can pull it:
   `git -C /var/www/datacrest-automation push origin release-<date>`
4. **Reconcile live with the build copy.** The `upgrade/build` copy must match live for the 3 config files below; diff them first.

## 1. Site code (3 small edits per site, identical to staging)
| File | Edit |
|---|---|
| `app/Config/Autoload.php` (`$psr4`) | `'Datacrest\Automation' => '/opt/datacrest-automation/current/src',` |
| `app/Config/Filters.php` (`$aliases`) | `'automation' => \Datacrest\Automation\Filters\AutomationFilter::class,` |
| `app/Config/Routes.php` (end) | `\Datacrest\Automation\Config\AutomationRoutes::register($routes);` |

Deploy single files. Run `php8.5 -l` on each, then load `/admin` and the home page.
**Undo:** restore the 3 files. Nothing else depends on them.

## 2. .env (per site; never in Git)
```
automation.brandCode = SFA                      # DA for Data-Afrique
automation.brandName = 'Skills for Africa'
automation.domain = skillsforafrica.org
automation.baseURL = https://www.skillsforafrica.org/
automation.scheduler = schedulekeeper           # DA: coursescheduler
automation.timezone = Africa/Nairobi
automation.openaiApiKey = <key>                 # or rely on the site's OPENAI_API_KEY
# Milestone 4 (only when publishing is set up):
automation.googleUploadMode = service_account   # or oauth_owner
automation.generatedFolderId = <AI generated courses folder id>
# optional cross-brand title check (needs the read-only grant in step 3):
automation.crossBrandCode = DA
automation.crossBrandDatabase = dataafrique_db
```
**Undo:** remove the lines. With no `brandCode`, the module is off and every `/admin/automation` page is a 404.

## 3. Database
```
php8.5 spark migrate -n 'Datacrest\Automation'     # 18 new tables, nothing existing is altered
php8.5 spark automation:install                     # brand row + module registry
php8.5 spark automation:health
```
- **Optional cross-brand grant** (only if `automation.crossBrandCode` / `automation.crossBrandDatabase` are set): column-level
  SELECT on TWO tables of the other brand's database, for this site's DB user. The catalogue index
  (`CatalogueIndex::refreshSource` / `areaNames`) reads exactly these columns; with fewer, `automation:index` fails
  with "SELECT command denied":
  ```sql
  GRANT SELECT (courseID, facultyID, courseName, slug, duration, status, dateModified) ON `<other_db>`.`courses` TO '<site_user>'@'<host>';
  GRANT SELECT (facultyID, facultyName) ON `<other_db>`.`faculties` TO '<site_user>'@'<host>';
  ```
  Undo: the same lines with `REVOKE ... FROM`. (Corrected 1 Dec 2026; the old line listed only 4 courses columns. Live
  SFA/DA have cross-brand off, so they were never affected.)
- **Undo:** dump the database, then `php8.5 spark automation:uninstall --all --yes`. This drops only the automation tables and their migration records. Never use `spark migrate:rollback` for the module: it rolls back by batch, ignores `-n`, and can undo the site's own migrations (see MILESTONE_6.md).

## 4. Settings (Settings page or CLI) — everything starts OFF
1. Grant the first administrator: `php8.5 spark automation:permission grant <userID> auto_course.*`
2. On the Settings page, set:
   - AI prices from OpenAI's price page, for every model used;
   - the daily and monthly budget;
   - recommendation and generation limits;
   - the brand texts;
   - alert recipients.
   
   On DA, set the house style to "Course Objectives".
3. Switch the module on: `php8.5 spark automation:module enable AUTO_COURSE` and the setting `auto_course.enabled`.
4. **Pilot:** a few recommendations, then one generated course reviewed end to end, before publishing is switched on.

## 5. Publishing (Milestone 4)
1. **Drive folder:**
   - Shared Drive: create "AI generated courses" and add the robot as **Content manager**.
   - Or owner mode: `php8.5 spark automation:publish --setup-folder --yes`.
2. **Importer change** — deploy these files, **identical on both sites** (staging has them, with `*.pre-m4` backups):
   - `app/Libraries/CourseImporter.php`
   - `app/Commands/CourseImportRun.php`
   - `app/Commands/CourseImportScan.php`
   
   **Order matters:** the commands work with the old config, so deploy the importer files first.
3. **Config:** in `app/Config/CourseImport.php` add `public array $extraFolderIds = ['<folder id>'];`.
4. **Check:** `php8.5 spark automation:publish --check` must show "can add files: yes" and "sheet layout matches".
5. **Test run first.** Send one course with a TEST sheet and TEST folder configured (or with Hold ticked in the sheet), check it, then switch to the real ones.
6. Turn on the setting `auto_course.publishing.enabled`.

**Undo:** turn the setting off (instant). Restore the importer files and the config; the importer then ignores the AI folder.

## 6. Cron (www-data crontab; installed by the owner)
```
# AUTO_COURSE worker: runs queued jobs (recommendations, writing, uploads); one at a time per site
* * * * * /usr/bin/flock -n /tmp/sfa-automation-work.lock /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:work --max-seconds 55 --quiet >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
# AUTO_COURSE publishing monitor: 5 minutes after each course import run
5,20,35,50 * * * * /usr/bin/flock -n /tmp/sfa-automation-publish.lock /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:publish --monitor >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
# AUTO_COURSE catalogue index refresh (nightly) and summary e-mail (07:00 EAT = 04:00 UTC)
15 0 * * * /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:index >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
0 4 * * * /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:digest >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
# Optional: scheduled recommendations (does nothing unless switched on in Settings)
30 4 * * * /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:recommend --scheduled >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
```
DA: the same lines with `data-afriqueconsultancy.org` and `da-` lock names. `automation:work` stops after `--max-seconds` (default 55) or `--max-jobs` (default 50), so runs never overlap the next minute.
**Undo:** comment the lines out. Nothing runs without them.

## 7. Emergency
- **Stop everything now:** Settings → **Emergency stop**, or `php8.5 spark automation:setting set automation.paused true`.
- **Stop uploads only:** turn off `auto_course.publishing.enabled`.
- **A course went live that should not have:** it is a normal course; unpublish it in the site admin as usual. Nothing in AUTO_COURSE deletes courses.

## 8. After go-live, check
- `automation:health --live`
- the Health page
- `cron-automation.log`
- the first digest

## 9. GitHub repo and other servers
The module's master copy is the **private** GitHub repo **`PaulMDG/datacrest-automation`**
(set up 30 Nov 2026). It holds code, tests and docs only. Secrets never go in it: each server keeps its own `.env`,
OpenAI key and `/etc/datacrest-automation` files (all in `.gitignore`).

| Server | Access | Deploy key (GitHub → Settings → Deploy keys) | Checkout |
|---|---|---|---|
| SFA/DA server (this one) | read/write, pushes | "SFA server", `SHA256:hVs28RAEW2rJMnhL0xWPE9iyOlcvYoBGG5rtTGYThEc`, key `/root/.ssh/datacrest_automation_deploy` | `/var/www/datacrest-automation` (`origin`) |
| Macskills server (.com/.org) | read-only, pulls | "Macskills server (read-only)", `SHA256:d+62psCKwar4tWsOs9chSkBW3+UA3pVcWBV5XQZgYNc`, key `/home/deploy/.ssh/datacrest_automation_deploy` (user `deploy`) | `/opt/datacrest-automation/repo` |

Both servers reach GitHub through the SSH alias `github-datacrest` (in that user's `~/.ssh/config`), so the remote
is `github-datacrest:PaulMDG/datacrest-automation.git`.

**Pushing is manual.** After a new release tag (step 0.3), push it, and push branches now and then:
```
git -C /var/www/datacrest-automation push origin release-<date>
git -C /var/www/datacrest-automation push origin --all
```

**On the Macskills server** the Claude login `paulmg` has no root. It may run only `git`, as `deploy`
(`/etc/sudoers.d/datacrest-deploy`):
```
sudo -u deploy git -C /opt/datacrest-automation/repo fetch --tags origin
sudo -u deploy git -C /opt/datacrest-automation/repo checkout --detach release-<date>
```
Don't put keys or checkouts under `/home/paulmg`: it is a git repo with `.ssh/` staged.

**Adding a server:** make a new ed25519 key there, add it on GitHub as a deploy key **without** write access
(one key per server; GitHub won't let one key go on two repos), add the row above.
**Removing a server:** delete its deploy key on GitHub; that cuts its access at once.
