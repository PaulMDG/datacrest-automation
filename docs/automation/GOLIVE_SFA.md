# SFA go-live log — 2026-11-26/27 (owner authorised: "Start go-live on SFA")

Times are UTC. DA is not touched.

## Done
| Step | What | Undo |
|---|---|---|
| Backup | `/root/automation-backups/sfa-golive-202611262201/` holds `skills_connect.sql.gz` (283 MB) and copies of `.env`, `Autoload.php`, `Filters.php`, `Routes.php`. **Restore verified**: courses 29,811, dates 2,271,136, areas 64 and users 1,934 all identical. | — |
| Release | `/opt/datacrest-automation/current` → `releases/2026-11-27d` (tag `release-2026-11-27d`); root:www-data, no other users. Earlier releases are kept: `2026-11-27`, `-b`, `-c`. | Point `current` at an earlier release: `ln -sfn <release> current.new && mv -T current.new current` |
| Site edits | `Autoload.php` (psr4), `Filters.php` (alias) and `Routes.php` (one line), mirrored to `upgrade/build/core`. Each was syntax-checked and swapped in atomically. **No 5xx in the access logs** during the deploy; the home page, course pages and /admin stayed 200. | Copy the 3 files back from the backup folder. |
| .env | `automation.brandCode/brandName/domain/baseURL/scheduler/timezone`. The OpenAI key is the site's existing `OPENAI_API_KEY`; nothing was copied. | Delete the block. |
| Database | 18 new tables (`migrate -n 'Datacrest\Automation'`), `automation:install`. Nothing existing altered. | Dump, then `automation:uninstall --all --yes` (never `migrate:rollback`). |
| Settings | User **#4 (Duncan) = `auto_course.*`**; model gpt-4o-mini (0.15/0.60 per 1M); budget $2 a day / $20 a month; AUTO_COURSE enabled; publishing **off**. | Settings page, or Emergency stop. |
| Index | 29,811 courses indexed in 10 s. | — |
| Drive folder (28 Nov, owner: "use owner sign-in folder") | `.env`: `automation.googleUploadMode = oauth_owner`, `automation.generatedFolderId = 1KeT3GKl7Q8FxdMORfi-JHyiq60nYOQ8K`. `--setup-folder --yes` created "AI generated courses – Skills for Africa" in the owner's My Drive and shared it with the robot (Viewer). `--check`: the folder can take files, the sheet layout matches. | Delete the 2 `.env` lines (backup `.env.pre-drive-*` in the backup folder); the empty folder can stay or be deleted in Drive. |
| Importer (28 Nov, owner: "Yes, deploy and test") | `CourseImporter.php`, `CourseImportRun.php`, `CourseImportScan.php` (the M4 versions, as on staging) and `Config/CourseImport.php` (`extraFolderIds = ['1KeT3GKl7Q8FxdMORfi-JHyiq60nYOQ8K']`), swapped in under the import lock, mirrored to `upgrade/build/core`. A scan then read 38 files with no folder errors. **Live DA got the same 3 files later that morning** (owner: "Yes, copy to DA"), swapped under DA's import lock, build copy too; backup `/root/automation-backups/da-importer-202611280751/`. DA has no `extraFolderIds`, so its scan is unchanged: 644 files, 79,092 courses, 0 new, 1,011 with problems, as before. | Copy the 4 files back from `/root/automation-backups/sfa-importer-202611280746/` (`build/` for the build copy). |
| Publishing on | `auto_course.publishing.enabled = true` (auto-send stays off: staff press Send). | Settings page, or `automation:setting set auto_course.publishing.enabled false`. |

## Pilot with the real AI (total ≈ $0.007)
1. **Recommendations:** 3 ideas for Monitoring & Evaluation ($0.0007). Scored and explained; one was flagged as a possible duplicate.
2. **Course #1** ("Navigating Digital Data Privacy in M&E"), approved from the command line as a pilot:
   - The first answers were **rejected**: the model wrote sentence-long topics over the schema limit, because strict mode strips maxLength.
   - **Fix (b)** stated the limits in the prompt. **Fix (c)** made over-long items a quality issue that the automatic revision shortens, instead of a rejection.
   - The course then passed every blocking check, but scored 77, which exposed two calibration issues:
     - originality fell to 55 because of a 56% title overlap, although only 1% of the content was shared;
     - the "practical" score was low, because the topics named no activities.
   - **Fix (d):** title overlap now counts only above 0.6, and every module must name a "Case study: / Exercise: …" topic.
   - Course #1 stays in **Needs manual review** for staff (edit, revise or reject).
3. **Course #2** ("Integrating Behavioral Insights in M&E"), written with release d: **quality 89.8, all checks pass**, 1 automatic revision, $0.003. It is **awaiting content approval**.

## First live publication (28 Nov 07:49–07:50 UTC)
Course #2 content approved from the command line as the agreed test, sent, uploaded to the folder, posted by the importer as **Course ID 29988** with 40 dates, and confirmed by the monitor: **Published, all 10 checks pass**. https://skillsforafrica.org/ke/course/integrating-behavioral-insights-in-m-e-training-course (200). Courses 29,811 → 29,812; nothing else changed.

## Not done yet (needs the owner)
- **Alert / summary recipients** (Settings → Notifications).
- **Publishing:** done and tested.
- **Optional:** a stronger model for writing (Settings → AI). gpt-4o-mini passes, but its texts are short.

## Cron (installed 28 Nov 08:06 UTC at the owner's request; the worker was seen by health at 08:07)
Crontab backup before the change: `/root/automation-backups/crontab-www-data-202611280806.txt` (undo: `crontab -u www-data - < that file`). `cron-automation.log` was owned by root and is now www-data. The server clock is UTC, so 04:00 = 07:00 Nairobi.
```
* * * * * /usr/bin/flock -n /tmp/sfa-automation-work.lock /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:work --max-seconds 55 --quiet >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
15 0 * * * /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:index >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
0 4 * * * /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:digest >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
5,20,35,50 * * * * /usr/bin/flock -n /tmp/sfa-automation-publish.lock /usr/bin/php8.5 /var/www/skillsforafrica.org/core/spark automation:publish --monitor >> /var/www/skillsforafrica.org/core/writable/logs/cron-automation.log 2>&1
```
