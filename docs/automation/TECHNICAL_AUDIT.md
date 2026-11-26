# AUTO_COURSE — Milestone 0 Technical Audit

Audit date: 2026-11-26. Inspected on the production server (read-only; nothing was changed).
Both sites were accessible:

| | Skills for Africa (SFA) | Data-Afrique Consultancy (DA) |
|---|---|---|
| Code (outside web root) | `/var/www/skillsforafrica.org/core` | `/var/www/data-afriqueconsultancy.org/core` |
| Web root | `…/skillsforafrica.org/public_html` | `…/data-afriqueconsultancy.org/public_html` |
| Build master copy | `…/upgrade/build` (+ `upgrade/package/skills`) | `…/upgrade/build` |
| Staging | `new.skillsforafrica.org` — **shares the LIVE database** | `new.data-afriqueconsultancy.org` — **shares the LIVE database** |
| Framework | CodeIgniter 4.7.6 | CodeIgniter 4.7.6 |
| PHP (web + cron) | 8.5 (FPM pool `skills85`, `/usr/bin/php8.5`) | 8.5 (pool `dataafrique85`) |
| PHP CLI default | 7.4 (`/usr/bin/php`) — cron always calls `php8.5` explicitly | same |
| composer platform | php 8.2; deps: CI4, dompdf, fpdf (no PHPWord, no Google SDK, no OpenAI SDK) | identical |
| Database | MySQL 8.0.46, DB `skills_connect` (4.4 GB) | MySQL 8.0.46, DB `dataafrique_db` (separate user; SFA user cannot read it) |
| Sessions / cache | Redis (db 2/3) | Redis (db 4/5) |
| Version control | **None** (no `.git` anywhere) | **None** |
| Automated tests | **None** (no `tests/` dir) | **None** |

## 1. Catalogue

| | SFA | DA |
|---|---|---|
| Courses (all `status=1`) | 29,811 | 49,452 |
| 5-day / 10-day | 9,818 / 19,978 | 25,132 / 24,318 |
| Added by the importer (`createdBy=0`) | 2,898 | 41,531 |
| Training areas (`faculties`) | 64 (66 ids in use) | 70 |
| Course names used more than once | 521 | 303 |
| Average `introText` size | 9.3 KB | 8.7 KB |
| `targetAudience` / `courseObjectives` columns filled | 0 | 0 |

Key facts:
- `courses` stores the whole course (intro, audience, objectives, modules) as **one HTML blob in `introText`**. The separate
  columns `targetAudience`, `methodology`, `courseObjectives` are empty everywhere. DA renders sections by re-parsing the
  blob (`Libraries/CourseContent.php`); SFA renders it as-is.
- Category = `courses.facultyID` → `faculties` (one level, no sub-categories).
- `slug` and `courseName` are indexed but **not unique** (521 / 303 duplicate names exist). A unique constraint cannot be
  added to `courses` without a clean-up, and this plan does not propose one.
- There are no course relationships, levels (beginner/advanced) or industry tags in the data. These must be inferred.
- Size matters: ~79k courses in total. Sending catalogues to the AI is impossible; analysis must be local + sampled.

## 2. Existing course publishing pipeline (the one to preserve)

The "Word → Drive → Sheet → website" pipeline **is code inside these two sites**, not an external tool:

```
Staff upload .docx → Drive "Course documents" folder
   └─ cron */15  spark courseimport:run   (flock lock, CourseImportRun)
        1. CourseImporter::scan()      downloads/caches each Word file, CourseDocParser splits it into courses,
                                       writes one row per course to the "Courses" tab (15 columns, whole tab rewritten)
        2. CourseImporter::addApproved()  for up to perRun rows (SFA 25, DA 60):
             - re-reads the course from the cached Word file, blocks on title/duration/area problems
             - last-moment duplicate check (exact slug or exact courseName)
             - CourseMetaWriter → OpenAI meta description + keywords (rules fallback)
             - INSERT courses (+ unique slug suffix -2, -3 …)
             - schedules created in the SAME transaction (SFA ScheduleKeeper 9 cities / DA CourseScheduler Nairobi)
             - INSERT ai_faq_queue (FAQs generated later by faq:generate cron)
             - commit, mark row "Added" with Course ID + link, cache()->clean()
```

Shared files (byte-identical on both sites; must stay identical): `Libraries/CourseImporter.php`, `CourseDocParser.php`,
`GoogleApi.php`, `CourseMetaWriter.php`, `Services/OpenAIService.php`, `Config/OpenAI.php`. Site differences live only in
`Config/CourseImport.php` (sheet id, folder id, perRun, scheduler, site name/URL texts, key path).

Mode: `autoPost = true` on both sites (column A = "Hold"; every problem-free row posts automatically).

### Word document format the parser accepts (`CourseDocParser`)
```
[optional first line]  <Training area> Courses [n]     ← sets the area (else taken from the file name)
Course title
1–3 intro paragraphs
Duration: 5 Days | 10 Days        (or "Duration"/"Course Duration" + "5 Days" on next line)
Target Audience     + bullet list
Objectives          + bullet list
Course Modules
Module 1: …         + bullet list  …
```
- Every `Duration:` line anchors one course; one file may hold many courses.
- Only paragraphs, bold/italic/underline and Word bullet/numbered lists survive; everything else is stripped.
- Blocking issues since 2026-11-21: title missing/looks wrong, duration not 5/10, no area. Missing intro/audience/
  objectives/modules are reported but do not block.
- Recognised section labels: target audience, who should attend, objectives, course objectives, learning outcomes,
  course modules, modules, course outline, course content, methodology, training methodology.

### Google Sheets mapping (both sites, `CourseImporter::COLUMNS`)
`Hold|Approve, Status, Course title, Duration, Training area, Word file, # in file, Meta description (optional),
Keywords (optional), Course ID, Course link, Added on, Notes, Key (hidden = fileId#position), Content check (hidden hash)`.
Statuses: New – posts automatically / New – tick Approve, Problem, Already on the site, Duplicate in sheet, Added,
Error, No longer in Word file. The tab is rewritten by the site every run — **adding columns means changing shared code**.

### Google integration
- Own minimal client `Libraries/GoogleApi.php` (service-account JWT, curl; Drive list/download/info, Docs get, Sheets
  read/write/batchUpdate). No upload method yet. Scopes include full `drive` — upload is possible without new consent.
- One service account for both sites; key in `core/google-service-account.json` (SFA path is used by both).
- Drive folders/sheets are owned by a different Google account than the one connected to this Claude session.

### Current health of the pipeline (observed today)
- DA: running; last run added 60 courses (3,120 dates), AI meta for all 60.
- SFA: `38 files, 3,899 courses, 0 new, 1000 with problems` on every run. Worth checking separately — not caused by and
  not in scope of AUTO_COURSE, but generated documents would flow through the same importer.

## 3. AI integration (existing)
- `Services/OpenAIService` — Chat Completions, `response_format: json_object`, model `gpt-4o-mini` (Config/OpenAI),
  timeout 30 s, 3 retries with fixed 2/4 s sleeps, 429 = sleep 10 s. Key from `.env OPENAI_API_KEY` (set on both live sites).
- Returns token usage, but **nothing records usage or cost** except the FAQ generator's own `ai_faq_generation_log`.
- No JSON-schema (strict structured output) validation, no per-task models, no budget limits, no prompt versions.
- Users: `CourseMetaWriter` (meta), `CourseFaqGenerator` (7 FAQs per course; its prompt forces the last FAQ to be about
  **certification** — open question to the owner whether certificates are actually issued; conflicts with the
  "no unsupported accreditation claims" rule if not).

## 4. SEO metadata (existing)
- `CourseMetaWriter` writes `meta_desc` (≤160 chars, checked) + `meta_keywords` at import; staff may pre-fill them in the sheet.
- `Views/partials/head_meta.php` (SFA) / `partials/da_head.php` (DA) build titles, description, canonical, hreflang.
- Canonical/hreflang/404 fixes went live 16 Nov (SEO sprint 1). AUTO_COURSE must not touch these.
- Sitemap: `/sitemap.xml` generated from the DB (cached 24 h) — new courses appear automatically.

## 5. Scheduling (existing)
- **SFA** `Libraries/ScheduleKeeper.php`: 9 cities with centerIDs and standard fees (`CITIES`), Nairobi perpetual rolling
  block (54 × 5-day / 26 × 10-day), other cities fixed Nth-Monday weeks (`LOCATION_DATES`).
  `scheduleNewCourse()` skips dates already present (idempotent). Nightly `schedules:maintain` keeps targets.
- **DA** `Libraries/CourseScheduler.php`: Nairobi only (centerID 1), fees 5d = 1750 / 10d = 3500, a year ahead;
  nightly `courses:top-up-dates`; `courses:schedule-missing` fills courses that have none.
- Both importers create dates in the same transaction as the course. AUTO_COURSE therefore needs **no schedule logic of
  its own** — only verification and a recovery call to these existing functions.
- Fees/venues/trainers come only from these libraries — never from AI.

## 6. Authentication and permissions (existing)
- Login `Home::login`, `Models/UserModel` (`password_verify`, legacy md5 upgrade). Session in Redis.
- `Filters/AdminAuth` guards one route group: logged in AND `userType ∈ {1,4}`. Same-site check (Sec-Fetch-Site /
  Origin / Referer) instead of CSRF tokens; global `csrf` filter is off.
- **No roles or permissions beyond "staff".** Staff accounts: SFA 2 (type 4) + 1 type 3; DA 2 (type 4) + 2 type 3.
- Admin layout: `Views/templates/admin-header.php` / `admin-footer.php` (live DA admin-header has a different TinyMCE
  key than the build copy — deploy single files, never blind-sync).

## 7. Background processing (existing)
- No queue framework. Pattern in use: cron + `flock -n` + spark commands + small status tables (`ai_faq_queue`:
  queued/processing/done/failed, attempts, unique courseID).
- www-data crontab holds both sites' jobs (SFA block + "Data-Afrique" block).
- Email: `Services/EmailService`, `AdminNotificationService` (hard-coded recipient), `email_queue` + per-minute cron.

## 8. Logging / errors
- CI4 file logs in `core/writable/logs/`; cron logs per job, deleted after 14 days. No audit log of admin actions.

## 9. Environments and operations — risks found
| # | Finding | Impact on this project |
|---|---|---|
| R1 | No Git on either site or build copies | Mandatory rule "use Git branches" cannot be met today. Needs a repo before code. |
| R2 | Both staging sites read and write the **live** DB | Migrations or test generation on "staging" would hit production. Needs isolated staging DBs. |
| R3 | No working server backups (nightly tar fails, noted 17 Nov) | Any migration must be preceded by a manual dump; recommend droplet backups first. |
| R4 | No automated tests / PHPUnit not installed in vendor | Test suite has to be bootstrapped (dev dependencies, separate test DB). |
| R5 | Only "staff" permission level | New per-module permissions needed (cannot rely on menu hiding). |
| R6 | `courses` has no unique slug/name; 521/303 duplicate names already | Duplicate prevention must live in new tables + checks, not rely on `courses`. |
| R7 | `autoPost=true`: anything dropped in the docs folder is posted within 15 min | Generated documents must only be uploaded **after** content approval. |
| R8 | Importer rewrites the whole sheet tab each run | Do not add sheet columns; track in our DB and read the existing Key/Course ID columns. |
| R9 | Live files are sometimes overwritten by manual SFTP uploads (DA 13 & 17 Nov) | Keep module code in its own directory; deploy script + checksums. |
| R10 | FAQ prompt asserts certification | Confirm with owner; otherwise adjust prompt (outside AUTO_COURSE). |
| R11 | `created_at` columns are Kenya time, MySQL `NOW()` is UTC | New tables store UTC explicitly (`UTC_TIMESTAMP()` / PHP UTC). |
| R12 | SFA import reports 1000 problem rows every run | Pre-existing; check before Pilot B on SFA. |
| R13 | Unknown URLs on DA render the homepage (country catch-all) with 200 | Publication check must verify page content, not HTTP 200. |
| R14 | **Google robot has 0 bytes Drive quota; both "Course documents" folders are in a personal My Drive (owner skillsforafricaseo), not a Shared Drive** (checked 2026-11-26, read-only) | The robot can list/read but **cannot upload** .docx files there. Milestone 4 needs one of: a Shared Drive (Google Workspace), OAuth upload as the folder owner, or posting through the importer code directly. **Decided 2026-11-26: folders move to a Workspace Shared Drive (robot uploads directly); OAuth as owner kept as fallback** (ARCHITECTURE §4). |
| R15 | Build copies had drifted from live (SFA 28 files incl. shared importer files, DA 24) | Both are now in Git with a `live-snapshot` branch; reconcile before the first module deploy. |
| R16 | A Google service-account key sits in DA `core/app/Services/data-afrique-course-import-*.json`, mode 644 (readable by every local user) | Not web-served (core is outside the web root), but should be removed or set 640 root:www-data. Owner decision. |
