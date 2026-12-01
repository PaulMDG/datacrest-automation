# Datacrest automation — operations runbook (SFA + DA, this server)

For the people who run the server. Staff use [ADMIN_GUIDE.md](ADMIN_GUIDE.md). Written 1 Dec 2026 (S8).

## Where things are
| What | Where |
|---|---|
| Module source (Git) | `/var/www/datacrest-automation` (GitHub `PaulMDG/datacrest-automation`, private) |
| Live code | `/opt/datacrest-automation/current` → `releases/<name>` (frozen Git worktrees, root:www-data, no "other" access) |
| SFA site | `/var/www/skillsforafrica.org/core`, DB `skills_connect`, Redis sessions db 2, cache db 3 (prefix `sfa_`) |
| DA site | `/var/www/data-afriqueconsultancy.org/core`, DB `dataafrique_db`, Redis sessions db 4, cache db 5 (prefix `da_`) |
| Isolated staging | 127.0.0.1:8096 (SFA, DB `auto_stg_sfa`) and :8097 (DA, `auto_stg_da`); files `/var/www/auto-stg/{sfa,da}/core`; runs the repo's working tree; **no AI key, by design** |
| Backups before each release | `/root/automation-backups/<name>-<UTC time>/` with `rollback.sh` |
| Nightly full backups | local + encrypted Google Drive copy (since 28 Nov 2026) |

Always use `/usr/bin/php8.5`; run spark as `sudo -u www-data` from the site's `core` folder.

## Scheduled jobs (root crontab)
| When (server time) | Job | Per site |
|---|---|---|
| every minute | `automation:work --max-seconds 55 --quiet` (AI jobs, uploads; also starts waiting Title-list titles) | SFA, DA |
| :00 :15 :30 :45 | `courseimport:run` (the sites' own importer: Word files → courses) | SFA, DA |
| :05 :20 :35 :50 | `automation:publish --monitor` (follows uploads to the website, checks the result) | SFA, DA |
| 00:15 / 00:20 | `automation:index` (catalogue index) | SFA / DA |
| 04:00 | `automation:digest` (summary e-mail, when switched on) | SFA, DA |
| 22:30 / 23:45 | `automation:seo crawl --scheduled` (nightly technical check) | SFA / DA |
| 00:20 / 00:25 | `automation:seo logs` (crawler visits) | SFA / DA |
| Sun 01:00 / 01:30 | `automation:seo duplicates --scheduled` | SFA / DA |

## Health
```bash
cd /var/www/skillsforafrica.org/core && sudo -u www-data /usr/bin/php8.5 spark automation:health
```
Also: `automation:module status` (on/paused), `automation:seo bulk` (read-only duplicate preview), `automation:setting` (all settings).
In the admin: **AI courses → Health** and the Overview's "Background work" (worker last seen).

## Pausing
| Scope | Admin | Command line |
|---|---|---|
| AI courses only | Overview / Settings → Pause AUTO_COURSE | `spark automation:module pause AUTO_COURSE` |
| SEO only | SEO page / Settings | `spark automation:module pause AUTO_SEO_GEO` |
| Everything | Settings → Emergency stop | `spark automation:module stop` (and `start` to resume) |
Pages stay readable; queued work waits. Undo of SEO changes works even while paused.

## Releasing a new version
1. Work on a branch; run the full suite **alone** (`/usr/bin/php8.5 vendor/bin/phpunit`, ~15–20 min; two runs at once share the test DB and collide).
2. Try it on staging (the staging copies run the repo's working tree).
3. Owner approval for **live** (staging approval is not live approval).
4. Backup folder + `rollback.sh` (points `current` back to the previous release and reloads PHP); dump any table the release changes.
5. Freeze and switch:
   ```bash
   git -C /var/www/datacrest-automation tag release-<name> <commit>
   git -C /var/www/datacrest-automation worktree add --detach /opt/datacrest-automation/releases/<name> release-<name>
   chown -R root:www-data /opt/datacrest-automation/releases/<name> && chmod -R g+rX,o-rwx /opt/datacrest-automation/releases/<name>
   cd /opt/datacrest-automation && ln -sfn releases/<name> current.new && mv -T current.new current
   php-fpm8.5 -t && systemctl reload php8.5-fpm
   ```
   **Always reload PHP-FPM after switching**: opcache keeps the old files otherwise.
6. If the release has a migration: `spark automation:install` on **both** sites (creates/upgrades tables only).
7. Check: module pages 200 for an admin, 302 logged out, home pages 200, `automation:health`, no new CRITICAL/ERROR lines.
8. Push the tag: `git -C /var/www/datacrest-automation push origin release-<name>`. Write the go-live log in the feature's doc.

**Never** run `spark migrate:rollback` for the module (it would undo the sites' own migrations first). To remove module tables use
`spark automation:uninstall` (module migrations only, newest first).

## Rolling back
Run the `rollback.sh` of the release in `/root/automation-backups/…`. Data written by the newer release stays (new tables are ignored
by older code). SEO changes applied to the website are undone under **SEO → Changes** (or `spark automation:seo changes undo ID`), not by a code rollback.

## Site templates and the page cache
Both sites cache whole pages in Redis. After editing a site template, clear **only** the page keys:
```bash
redis-cli -n 3 --scan --pattern 'sfa_page_*' | xargs -r -n 500 redis-cli -n 3 unlink      # SFA (also sfa_homepage_v2_*, sfa_city_page_*)
redis-cli -n 5 --scan --pattern 'da_page_*'  | xargs -r -n 500 redis-cli -n 5 unlink      # DA (also da_home_*)
```
Keep the other keys (course FAQs, sitemap, throttler). Site-template patches live in `tools/site-patches/` (idempotent; `--check` first).
The offline build copies (`/var/www/*/upgrade/build/core`) and the SFA package are older than live and do **not** contain these patches.

## Logs
| Log | Where |
|---|---|
| Site errors | `<site>/core/writable/logs/log-YYYY-MM-DD.log` (times in server local time, UTC+3) |
| Automation cron | `<site>/core/writable/logs/cron-automation.log`, `cron-course-import.log` |
| Audit (who did what) | admin **Audit log**, table `automation_audit_logs` |
Known noise (not ours): `BadRequestException … "${s.scheduleID}"` on DA (crawlers retrying links from the pre-redesign course page),
`"training@skillsforafrica.org"` on SFA (bots).

## Server notes (1 Dec 2026)
- unattended-upgrades restarts MySQL when a library it uses is updated (06:05 UTC on 1 Dec, ~4 s; DA logged ~190 connection errors).
- `slatesafi.service` (not part of these sites) restarts every 5 s because its working directory is missing (229,000+ restarts).
