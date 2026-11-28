# DA go-live log — 2026-11-28 (owner authorised: "Go live on DA")

Times are UTC. Same release as SFA (`/opt/datacrest-automation/current` → `releases/2026-11-27d`). SFA was not touched.

## Done
| Step | What | Undo |
|---|---|---|
| Backup (08:09) | `/root/automation-backups/da-golive-202611280809/` holds `dataafrique_db.sql.gz` (161 MB) and `files/` (`.env`, `Autoload.php`, `Filters.php`, `Routes.php`, `CourseImport.php`, plus the build copies in `files/build/`). **Restore verified**: courses 55,507, dates 2,250,016, areas 70, users 6, tables 41, all identical. | — |
| Site edits (08:16–08:18) | `Autoload.php` (psr4), `Filters.php` (alias) and `Routes.php` (registered after the admin group, before the `{locale}` group, as on DA staging), swapped a minute apart. Home, `/ke/` and `/admin` stayed 200 throughout, and there were no 5xx in the access log. The build copy was stale (missing the 16 Nov countryprefix change), so it now equals live. | Copy the files back from `files/` (and `files/build/`). |
| .env | `automation.brandCode = DA`, brandName, domain, baseURL, `scheduler coursescheduler`, timezone, `googleUploadMode oauth_owner`, `generatedFolderId 1r4mFs_zhZBJpu4j7UYMzT1GU7HJo4LJT`. The OpenAI key is the site's own `OPENAI_API_KEY`. No cross-brand check (same as SFA). | Delete the block. |
| Database | 18 new tables (41 → 59), `automation:install`. Nothing existing altered. | Dump, then `automation:uninstall --all --yes` (never `migrate:rollback`). |
| Settings | User **#4 (Duncan) = `auto_course.*`**; gpt-4o-mini (0.15/0.60 per 1M); budget $2 a day / $20 a month; house style "Course Objectives"; module enabled; publishing **on** (auto-send off). | Settings page, or Emergency stop. |
| Index | 55,507 courses in 14 s. | — |
| Drive | `--setup-folder --yes` created "AI generated courses – Data-Afrique Consultancy" in the owner's My Drive (the same Google sign-in as SFA) and shared it with the robot (Viewer). `--check`: can add files, sheet layout matches. | Delete the 2 `.env` lines and the folder line in `CourseImport.php`. |
| Importer config | `Config/CourseImport.php`: `extraFolderIds = ['1r4mFs_zhZBJpu4j7UYMzT1GU7HJo4LJT']` (live + build), under the import lock. The scan afterwards was unchanged: 644 files, 79,092 courses, 1,011 with problems. The 3 shared importer files were copied earlier the same day (see GOLIVE_SFA.md). | Restore `files/CourseImport.php`. |
| Cron (08:36) | worker every minute, publish monitor at :05/:20/:35/:50, index 00:20, summary 04:00, with `da-` lock names and `writable/logs/cron-automation.log`. The worker was seen 9 s later. | `crontab -u www-data - < /root/automation-backups/crontab-www-data-202611280836-before-da.txt` |

## Pilot with the real AI (total ≈ $0.002)
1. **Recommendations** for Digital Transformation, Emerging Technologies & Industry 5.0 (area 19): 3 ideas (scores 65.7 / 54.7 / 49.1, the last a possible duplicate), $0.0007. They are still pending, apart from #2.
2. **#2 "Digital Ethics and Responsible AI Implementation Training Course"** (10 days) was approved from the command line as the pilot, and written at **quality 90 with every check passing and no revision** ($0.0013). I read it before approving: no fees, certificates or accreditation, and the "Course Objectives" heading is used.
3. **Sent → uploaded → posted by DA's importer as Course ID 55804 with 26 dates → monitor: Published, all 10 checks pass.** https://data-afriqueconsultancy.org/ke/course/digital-ethics-and-responsible-ai-implementation-training-course (200).

## Not done yet (needs the owner)
- **Alert / summary recipients** (Settings → Notifications), as on SFA.
- Recommendations #1 and #3 are waiting for a decision.

## Admin menu item (both sites, 28 Nov 08:38 UTC, owner: "Add nav item in the backend")
- `app/Views/templates/admin-header.php`: a new **AI Courses** item after FAQs, linking to Overview, Recommendations, Generated Courses, Pipeline, Published, AI Costs and Settings.
- It is shown only to staff with `auto_course.view`. Today that is Duncan (#4) on each site; grant others in Settings → Who may do what.
- The check is wrapped so the menu can never break: if the module is missing or errors, the item is simply hidden.
- Deployed to live and the build copy on both sites. DA's build copy also picked up live's newer TinyMCE key.
- **Undo:** restore from `/root/automation-backups/admin-nav-202611280838/{sfa,da}/` (`build/` for the build copies).
