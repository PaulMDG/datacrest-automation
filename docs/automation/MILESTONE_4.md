# Milestone 4 — Sending approved courses to the website (built on staging, awaiting review)

Branch `milestone-4-publishing`, built on top of M1–M3. It runs on the staging copies only.
Live code, live databases, the live crontab and Google Drive/Sheets are untouched. No real Google call was made:
tests use a fake Drive and sheet, and the staging rehearsal runs the **real site importer** against an in-memory Drive and sheet.

## How a course reaches the website
The existing importer stays the **only** thing that writes courses, dates, meta text and FAQ jobs. AUTO_COURSE only:
- puts one Word file per course in a Drive folder the importer scans;
- reads the import sheet (it never writes to it);
- checks the result and alerts on problems.

```
Content approved → [Send to website] → upload job → "AI generated courses" folder
   → courseimport:run (existing, every 15 min) lists it in the sheet and posts it (autoPost)
   → automation:publish --monitor reads the sheet row (Key = fileId#1)
   → publication + schedule checks → Published (recommendation → Published, CoursePublished event)
```

1. **Sending.**
   - Default (review mode): someone with `auto_course.publish` presses **Send to website** on an approved course.
   - Automatic sending happens only if switched on:
     - `controlled_auto` mode sends as soon as the course is approved;
     - in review mode, `auto_course.publishing.auto_send = true` sends on approval.
   - `manual` mode never uploads. Staff download the Word file instead.
2. **Checks before upload** (run when sending and again inside the job):
   - publishing is switched on and the upload method and folder are configured;
   - **the importer scans that folder**;
   - the approved version passed every blocking check, and its content hash is unchanged since sending;
   - the importer's own title rules pass;
   - the duration is 5 or 10 days (all the importer accepts);
   - the importer's exact duplicate rule passes (same normalised title or slug);
   - the area still exists;
   - the uploaded document is read back with the site parser and must give the right area heading, one course and identical text.
3. **Upload job** (`auto_course.upload`):
   - **What is uploaded.** File `AC-<brand>-<id>-<slug>.docx`. Its first line is `<Area name> Courses`, so the importer files it under the approved area.
   - **No double uploads.** Each upload carries a private tag (`appProperties`). A retry first looks for its own tagged file, so a lost reply never creates a second copy.
   - **Failures.** Network or Google 5xx errors are retried with backoff. Configuration or permission errors stop at once as "Upload failed", with an e-mail. Nothing is posted.
4. **Monitor** (`automation:publish --monitor`, cron):
   - It reads the sheet once per run, after first checking that the header row is **exactly the importer's layout**. If the layout changed, it does not trust the sheet; it says so and falls back to looking for the exact title on the website.
   - Each sheet row is read like this:

     | The sheet row says | What happens |
     |---|---|
     | Added (with a Course ID) | the course is checked |
     | New – posts automatically | waiting |
     | Hold ticked | waiting (held) |
     | Approval-mode "New" | waiting; one e-mail asks someone to tick Approve |
     | Problem, Error, Already on the site, Duplicate, or No longer in Word file | **Import problem**, e-mailed once per distinct problem |
     | Fixed in the sheet afterwards | it goes back to waiting |

   - If the importer has not listed the file after `stall_minutes` (default 90), one e-mail is sent.
5. **Publication checks** (all read-only on the site tables):

   | Critical (must pass for "Published") | Warnings |
   |---|---|
   | course exists | standard fee |
   | title | meta description written |
   | area | FAQ job queued |
   | duration | course page loads and shows the title |
   | **course text identical to the approved version** | |
   | **upcoming dates ≥ 1** | |

   - Fees, venues and trainers are **never changed**. The fee check only reports.
   - A failure gives "Published – needs attention", e-mailed once. The monitor re-checks these on every run.
6. **Schedule recovery.**
   - **Create dates** appears only when a posted course has no upcoming dates.
   - It calls the site's own scheduler, the same call the importer makes: SFA ScheduleKeeper (9 cities), DA CourseScheduler (Nairobi).
   - It refuses if dates already exist.
7. **Withdraw.**
   - **What it does.** Before the importer posts a course, Withdraw moves *our own* file to the Drive bin. It checks the private tag, so it never touches a file it did not upload. The course goes back to "Content approved".
   - **When it is refused.** Withdraw is refused once the sheet says Added.
   - **If the importer gets there first.** If the importer posted the course in the seconds before the withdrawal, the monitor e-mails about it.

Course statuses added: Sending to the website, Upload failed, Waiting for the importer, Import problem,
Published – needs attention, Published. Each send is one row in `course_publications` (attempt 1, 2, … after withdraw or retry).

## The one change to the shared importer (staging copies only; identical on both sites)
- **`CourseImporter`**:
  - takes an optional 5th argument, `$extraFolderIds`;
  - `scan()` lists those folders too and reads a file found in two folders only once;
  - **if an extra folder cannot be listed, that run does not mark any row "No longer in Word file"**.
  
  Without extra folders, the behaviour is exactly as before (tested).
- **`CourseImportRun` and `CourseImportScan`** pass `(array) ($cfg->extraFolderIds ?? [])`. They therefore still work with a site config that does not have the new property.
- **`Config\CourseImport`** (per site) gets `public array $extraFolderIds = [];`.
- **Backups:** `*.pre-m4` next to each file on staging. The diff is 27 lines.

## Google access (trusted configuration only, never from AI output or the settings page)
| `.env` key | Meaning |
|---|---|
| `automation.googleUploadMode` | `service_account` (Shared Drive; robot is Content manager) or `oauth_owner` (owner sign-in, scope `drive.file`) |
| `automation.generatedFolderId` | the "AI generated courses" folder; must also be in `Config\CourseImport::$extraFolderIds` |
| `automation.googleKeyFile` | robot key path; empty = the path the import already uses (`Config\CourseImport::$keyFile`) |
| `automation.googleSecretsDir` | owner sign-in files (default `/etc/datacrest-automation`) |

- **The sheet is read as the robot** with the read-only Sheets scope.
- **Uploads:**
  - Shared Drive mode: the robot uploads with the Drive scope, limited by its membership of the Shared Drive.
  - Owner mode: uploads are made with `drive.file` (the app only sees what it created).
- **Every request passes `supportsAllDrives`.**
- **Tokens stay in memory only.** Error messages never contain tokens, keys or the refresh token (tested).

## Commands and cron
```
php8.5 spark automation:publish --check            # configuration + read-only Google checks (folder access, sheet layout)
php8.5 spark automation:publish --monitor          # cron, every 15 minutes, a few minutes after courseimport:run
php8.5 spark automation:publish --send <id>        # same checks as the button
php8.5 spark automation:publish --recheck <id>
php8.5 spark automation:publish --setup-folder --yes   # owner mode only: creates "AI generated courses – <brand>", shares it (Viewer) with the robot
```
The worker (`automation:work`) runs the upload jobs. The cron lines (installed by the owner) are in DEPLOYMENT notes at go-live.

## Settings (defaults: everything off)
- `auto_course.publishing.enabled` (false): the publishing kill switch.
- `auto_course.publishing.auto_send` (false)
- `auto_course.publishing.stall_minutes` (90)
- `auto_course.publishing.min_dates` (1)
- `auto_course.publishing.verify_page` (true)

## Fixed along the way: a transaction bug in M1–M3 (found by the staging rehearsal)
- **The cause.** In CodeIgniter 4.7, a failed query *inside a transaction* does not throw. It returns false and only marks the transaction failed, so `transCommit()` then commits whatever succeeded.
- **What it broke.** The module's duplicate-title protection and its all-or-nothing status changes relied on exceptions, so in the rare races they guard against they could leave partial changes.
- **The staging symptom.** A course was marked "waiting for the importer" while its publication row was not updated.
- **A second effect.** CodeIgniter keeps the "failed" flag on the shared connection. The site importer in the same process then rolled back its own insert and still reported "Added".
- **Fix:** every automation transaction goes through `Foundation/Support/Tx`:
  - exceptions are switched on only for our transaction;
  - the failed flag is reset at the start and at the end;
  - the connection is handed back to the site's code in CodeIgniter's default mode.
- **Two catch-and-continue paths were rewritten:**
  - the job queue's idempotency race inside a caller's transaction;
  - recommendations stored as "duplicate" after a race.
- **Regression tests:** `tests/Foundation/TxTest.php`.

## Verified
- **PHPUnit: 132 tests (all passing).** 28 tests are new for this milestone.
  - `PublishTest` (19) runs the **real `CourseImporter::scan()`** against a fake Drive and sheet. It covers:
    - the full path to Published, with events and the recommendation marked published;
    - the readiness, permission and switched-off guards;
    - automatic sending (review + auto_send, and controlled_auto);
    - manual mode never uploading;
    - a duplicate added by hand before the upload;
    - a retry after a lost reply (one file only);
    - a permanent error, then a retry as attempt 2;
    - an import problem mailed once, then cleared;
    - Hold;
    - a renamed sheet column (layout refused, fallback to the website);
    - the stall e-mail;
    - missing dates, then Create dates (permission-checked; refuses a second time);
    - course text changed on the site;
    - withdraw (trashes our file only, refused after posting, never touches a file it did not upload);
    - the importer change (unchanged without extra folders; an unreadable extra folder never marks rows as gone).
  - `GoogleTest` (6) uses a scripted transport. It covers:
    - the robot's JWT, with a signature check and token caching;
    - the owner refresh and a revoked sign-in, with no secrets in the messages;
    - the multipart upload format;
    - a 401 re-sign-in;
    - 5xx (retry) against 403 (stop);
    - escaped query quotes;
    - read-only sheet reads.
  - `TxTest` (3).
- **Staging rehearsal** (`/var/www/auto-stg/stg_publish_rehearsal.php`, real site importer with an in-memory Drive and sheet):
  - **SFA #1 (5 days):** uploaded, scanned, then posted as Course ID 29989 with 68 dates, meta text and an FAQ job. Monitor → **Published**, with all 10 checks passing. The staging course page was loaded and showed the title. The recommendation became Published.
  - **SFA #2 (10 days):** posted, then its dates were removed → "Published – needs attention" (Upcoming dates ✘). **Create dates**, using the real ScheduleKeeper, added 40 dates → Published.
  - **DA #1 (5 days, "Course Objectives"):** posted by DA's importer as Course ID 49989 with 52 dates (CourseScheduler) and a fee of 1750 → Published, all checks passing. The area name has commas and "&".
  - **Withdraw:** re-sending after a withdrawal produced attempt 2.
  - **Over HTTP (staff session):**
    - status page publishing row;
    - course page Website panel;
    - .docx download (correct type, valid Word file);
    - Check again;
    - withdraw refused once posted;
    - the CSRF-less POST refused.
- Live `skills_connect` and `dataafrique_db` have no new tables.

## Found on live (read-only look, nothing changed)
- **Orphan dates on live SFA.** `courseschedules` holds 68 dates for courseID **29987** ("another-sample-course"). That course was created by user 4 on 2026-11-26 08:38 UTC and then deleted, but its dates were not. Live's next course ID is 29988, so the importer is not affected. Those 68 rows are orphans, though, and could show up anywhere dates are listed without a join to `courses`. Cleaning them up is the owner's call.
- **The importer can report a rolled-back course as "Added".** `CourseImporter::addApproved()` rolls back when `transStatus()` is false but still marks the row Added with the course ID. AUTO_COURSE's verifier would catch that ("Course exists ✘"). For staff files, a small fix in the importer would be worth it: throw when the commit did not happen.

## Before the first real upload (owner)
1. **Shared Drive route (preferred):**
   - Create "AI generated courses" in the Shared Drive and add the robot as **Content manager**.
   - Set `automation.googleUploadMode = service_account` and the folder id.

   Until the move, use **owner sign-in**: the token already exists (scope `drive.file`). Run `automation:publish --setup-folder --yes` once per site, then set `oauth_owner` and the printed id.
2. Add the folder id to that site's `Config\CourseImport::$extraFolderIds` and deploy the 3 shared importer files (identical on both sites) + the config.
3. `automation:publish --check` must show: can add files = yes, sheet layout matches.
4. For a first real test: one course to a **test folder + test sheet** (Milestone 4 test items), then the real folder.
5. Turn on `auto_course.publishing.enabled`; add the monitor to cron.

## Rollback
- **Data:** `php8.5 spark automation:uninstall --steps 1 --yes` drops only `course_publications` (corrected in M6). Never use `spark migrate:rollback` for the module: it rolls back by batch, ignores `-n`, and can undo the site's own migrations (see MILESTONE_6.md).
- **Publishing:** setting `auto_course.publishing.enabled = false` stops all uploads at once. Files already uploaded stay in the folder. Withdraw any not yet posted.
- **Importer:** restore the `*.pre-m4` files. Without `$extraFolderIds`, the importer ignores the AI folder.
