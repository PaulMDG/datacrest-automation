# AUTO_COURSE — Implementation Plan (Milestone 0, awaiting approval)

## Prerequisites (before any code)
1. Git repository for the module (`/var/www/datacrest-automation`) + Git for each site's `upgrade/build` copy, so site
   edits are diffable. Branch per milestone, tags per deploy.
2. Isolated staging databases: `skills_connect_stg`, `dataafrique_stg` with `courses`, `faculties`, `courseschedules`
   (future rows only), `centers`, `users`(staff only) — no analytics, applicants or invoices. Point both `new.` sites
   (or a new `auto.` vhost) at them. Today both staging sites write to the live DB.
3. A separate Drive test folder + test sheet per brand, shared with the service account.
4. A fresh DB dump of both live DBs before the first migration (no working backups exist).
5. PHPUnit dev dependencies + a test DB for automated tests.

## Milestones and estimate (working days, one developer; reviews/pilots add calendar time)
| Milestone | Scope | Days |
|---|---|---|
| 0 | Audit + architecture (this) | done |
| 1 | Foundation: repo, migrations, brands, registry, entitlements, permissions, settings, AI client + usage/budget, job queue + worker, audit, outbox, notifications skeleton, health | 7–9 |
| 2 | Catalogue index + analysis, recommendations (A/B/C), scoring, duplicate layers 1–3, Recommended Courses UI + approval centre + bulk actions | 9–11 |
| 3 | Generation (3 modes), schema, validation + quality scoring, revisions, specialist flag, content approval centre, optional embeddings | 9–11 |
| 4 | DOCX + parser round-trip, Drive upload, importer multi-folder change, sheet monitor, publication verifier, schedule verifier/recovery, stage retries | 7–9 |
| 5 | Overview, pipeline view, published history, cost reports, digests, pause controls, audit viewer | 5–6 |
| 6 | Unit/integration/E2E (mocked OpenAI/Google), concurrency + budget tests, staging deploy, docs, admin guide | 6–8 |
| **Total** | | **≈ 43–54 working days (9–11 weeks)** + pilots A–D (≈ 2–4 weeks elapsed, mostly admin review time) |

## Files expected
### New (module repo `/var/www/datacrest-automation/src`)
```
Config/Automation.php                     defaults; brand values from .env
Foundation/Brand/{BrandRepository,Brand}.php
Foundation/Modules/{ModuleRegistry,ModuleGate,EntitlementRepository}.php
Foundation/Auth/{PermissionService,AutomationFilter}.php
Foundation/Settings/SettingsRepository.php
Foundation/Ai/{AiClient,OpenAiProvider,AiRequest,AiResult,JsonSchemaValidator,PriceTable,BudgetGuard}.php
Foundation/Jobs/{JobQueue,Worker,JobHandler,RetryPolicy}.php
Foundation/Audit/AuditLogger.php  Foundation/Events/Outbox.php  Foundation/Notify/Notifier.php
Foundation/Health/HealthCheck.php
Modules/AutoCourse/Services/{CatalogueIndex,CatalogueAnalysis,RecommendationService,OpportunityScoring,
  DuplicateDetection,GenerationService,ValidationService,DocumentService,DriveAdapter,PublishingMonitor,
  PublicationVerifier,ScheduleAdapter,StatusMachine}.php
Modules/AutoCourse/Jobs/*.php             one handler per job type (Analyse, Discover, Generate, Validate, Revise,
                                          BuildDocument, Upload, MonitorImport, VerifyPublication, VerifySchedules, Report)
Modules/AutoCourse/Prompts/*.php          versioned prompt templates + JSON schemas
Modules/AutoCourse/Controllers/{Overview,Recommendations,Generate,ContentApproval,Pipeline,Published,Settings}.php
Modules/AutoCourse/Views/*.php            uses the site's admin-header/admin-footer
Modules/AutoCourse/Commands/{Work,Recommend,IndexCatalogue,Health,Report,Install}.php
Database/Migrations/*.php
tests/…                                   PHPUnit, mocked AiClient + GoogleApi
docs/automation/*.md
```
### Modified in each site (small, reversible)
| File | Change |
|---|---|
| `core/app/Config/Autoload.php` | add psr4 namespace `Datacrest\Automation` |
| `core/app/Config/Routes.php` | one route group `admin/automation` |
| `core/app/Config/Filters.php` | alias `automation` |
| `core/app/Views/templates/admin-header.php` | one menu link, shown only with `auto_course.view` (single-file deploy; DA live file differs from build) |
| `core/app/Libraries/GoogleApi.php` (shared) | add `uploadFile()` + `findByAppProperty()` |
| `core/app/Libraries/CourseImporter.php` + `Config/CourseImport.php` (shared) | scan a list of folders; default = current single folder (no behaviour change until configured) |
| `core/composer.json` | add `phpoffice/phpword` (or no dependency — see decision 5) |
| `.env` | `automation.*` keys (no secrets in Git) |
| www-data crontab | `automation:work` every minute (flock), nightly index refresh, digest |
Nothing in `public_html` changes.

## Administrator configuration needed
- Brand writing guidelines, approved target audiences, priority industries, areas to prioritise/avoid, per brand.
- Who may view / recommend / approve / generate / publish / change settings (user accounts per site).
- AI: models per task and current prices (from OpenAI's price page), daily and monthly budget per brand.
- Limits: recommendations/day, generations/day, batch size, revision attempts (default 2), quality threshold (85).
- A Drive folder "AI generated courses" per brand shared with the service account (Editor), plus test folders.
- Notification recipients; daily/weekly report on/off.
- Specialist topics that always need expert review.
- Whether certificates are issued (affects FAQ text, and the validator's allowed wording).
- Module-count rules for 5- and 10-day courses if they differ from 5–8 / 10–14.

## Rollback
Feature flag off → menu hidden, routes 404, worker idle. Remove crontab line. Migrations' `down()` drops only new
tables. Site file changes are 4 small edits, backed up before deploy with a `rollback.sh` like previous go-lives.
Courses already published stay (normal courses); nothing deletes them.
