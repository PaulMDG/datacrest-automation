# AUTO_COURSE — Proposed Architecture (Milestone 0, awaiting approval)

## 1. Choice: shared module installed into each site (option B, with a thin hybrid element)

| Option | Verdict |
|---|---|
| A. Central orchestrator publishing into both sites | Rejected. Needs write credentials to both databases or a new publish API on each site — more attack surface, a new single point of failure, and duplicates the importer. |
| **B. One shared CodeIgniter module, installed into each site** | **Recommended.** Same pattern the sites already use for the importer (identical shared files), but packaged properly: one Git repository, one namespace, per-site config. |
| C. Hybrid | Only one hybrid element is used: a **read-only** cross-brand lookup (SELECT on the other site's `courses` titles) for cross-brand similarity. |

Modular monolith inside each site. No microservices, no new daemons (cron + flock workers, as today).

```
/var/www/datacrest-automation/            ← NEW Git repo (outside both web roots), branch per milestone
  src/Foundation/   brands, module registry, entitlements, permissions, settings, AI client, jobs, usage,
                    audit log, outbox, notifications, health
  src/Modules/AutoCourse/   all course-specific logic, controllers, views, commands, migrations
  docs/automation/  these documents
Each site:  Config/Autoload.php  psr4 'Datacrest\Automation' => '/var/www/datacrest-automation/src'
            Config/Routes.php    one line: AutomationRoutes::register($routes) → /admin/automation/... (adminauth + csrf + automation filter)
            .env                 automation.* settings (no secrets in Git)
            its own DB           its own automation_* / course_* tables (brand isolation by construction)
```
Why a separate directory: live `core/app` files have been overwritten by manual uploads twice this month; module code
outside `core/app` is not touched by those, and both sites run exactly the same commit.

Brand = the site the code runs in. The brand record (`automation_brands`, one row per install) holds the trusted
publishing destination; nothing the AI returns can change it. The brand row is a fixed config + DB row, not user input.

## 2. Shared foundation (Milestone 1)

| Component | Implementation |
|---|---|
| Brand config | `automation_brands` row + `Config\Automation` (domain, base URL, Drive folder for generated docs, sheet id = existing `CourseImport`, scheduler type, timezone Africa/Nairobi, writing guidelines, audiences, priority industries, limits). |
| Module registry | `automation_modules` (code, name, version, installed_at, enabled, depends_on). Only `AUTO_COURSE` registered. Future modules are documented, not created. |
| Entitlements | `automation_module_entitlements` (module_code, brand_code, enabled, config JSON, paused). Local only — no remote licence server, no kill switch over existing site features. |
| Permissions | `automation_user_permissions` (userID, permission). Permissions: `auto_course.view`, `.recommend`, `.approve_recommendation`, `.generate`, `.approve_content`, `.publish`, `.settings`. Checked in a route filter, every controller action, every job and every CLI command (`ModuleGate::assert(code, permission)`). |
| AI client | `AiClient` (budget, data policy, schema re-validation, usage) over an `AiProvider` interface + `OpenAiProvider` (Chat Completions with `response_format: json_schema` strict). Per-task model map in settings, timeouts, retry with exponential backoff + jitter, honours `Retry-After` on 429, prompt version ids, per-call usage row. Existing `OpenAIService` stays untouched for the importer/FAQs. |
| Usage + budget | `ai_usage_logs` (brand, module, task, model, prompt_version, tokens in/out, est. cost, job id, ok/error). Price table in settings (not hard-coded). Daily/monthly caps checked **before** each call; at 100 % new AI jobs pause (stay queued), alerts at 50/80/95/100 %. |
| Jobs | `automation_jobs` + `automation_job_attempts`: type, payload JSON, priority, status, available_at, reserved_by/until (lease), attempts/max, idempotency_key UNIQUE, last_error. Claim with `SELECT … FOR UPDATE SKIP LOCKED` (MySQL 8). Worker `spark automation:work --max-seconds 55 --max-jobs N` every minute under flock; stale leases recovered; dead-letter = status `dead`. Emergency pause checked before each job. |
| Audit log | `automation_audit_logs` (who, action, entity, before/after JSON, IP, UTC time). |
| Outbox | `automation_event_outbox` written in the same transaction as the state change. No consumers in Phase One; rows kept 90 days. |
| Notifications | Reuse `EmailService`; recipients from settings; failures grouped per type per hour (no storms); daily/weekly digest command. |
| Health | `spark automation:health` + Settings page: OpenAI reachable, Google token, Drive folder writable, worker heartbeat, queue backlog. |
| Feature flags | Settings keys: `auto_course.enabled`, `.scheduled_recommendations`, `.auto_queue_on_approval`, `.publishing_mode` (review / controlled_auto / manual), `.embeddings`, `.paused`. |

## 3. AUTO_COURSE services

| Service | Responsibility | Reuses |
|---|---|---|
| CatalogueIndex | Builds/refreshes a local index per brand: normalised title, slug, token set, area, duration, title fingerprint, optional embedding. Incremental by `courseID > last` + nightly refresh. | `CourseImporter::normalise/slug` |
| CatalogueAnalysis | Per area: course count, 5/10-day mix, topic clusters (TF-IDF keyword clusters of titles), level coverage (title cues: introduction/fundamentals/advanced/…), industry cues. Produces a compact area profile (≤ ~2k tokens) that is what the AI sees — never the full catalogue. | — |
| RecommendationService | Modes A (manual), B (gap discovery), C (scheduled). Cheap model; returns lightweight proposals only. | AiClient |
| OpportunityScoring | Weighted score (gap 30, industry 25, relevance 20, originality 15, feasibility 10 — configurable). Originality + gap computed locally; others AI-rated with stated reasons. Unratable criterion = `unknown`, lowers **confidence**, not invented. Evidence type always `catalogue+business priorities` in Phase One — never "market demand". | — |
| DuplicateDetection | Layers: exact normalised title → slug → token Jaccard / trigram → (optional) embedding cosine → category-aware thresholds. Checks: live courses, other brand (read-only, flagged differently), pending/approved recommendations, jobs, generated versions, Drive uploads, sheet rows. Never deletes/merges anything. DB unique keys on `title_fingerprint` per brand for active items. | importer `normalise()` |
| GenerationService | Full course in a strict JSON schema mapped 1:1 to the Word layout the parser accepts. Stronger model. | AiClient |
| ValidationService | Mandatory checks (fields, area exists, 5/10 days, module count fits duration, HTML-safe, no fees/dates/venues/accreditation/partnership/testimonial claims, parser round-trip) + quality score (relevance 25, structure 20, practical 20, originality 15, writing 10, SEO 10; threshold 85 configurable). Max 2 AI revisions, then manual review. Specialist topics (medical, legal, aviation safety, nuclear, etc.; list in settings) flagged for expert review. | — |
| DocumentService | Builds the `.docx` in the exact parser layout; **round-trips it through `CourseDocParser` before upload** and refuses on any blocking issue or title mismatch. | `CourseDocParser` |
| DriveAdapter | Upload (multipart) into the brand's configured folder with `appProperties.automationId` (invisible in the document) — looks the id up first so a retry never uploads twice. | `GoogleApi` (+ upload, query methods) |
| PublishingMonitor | Waits for the importer: reads sheet rows whose Key starts with the Drive fileId → `Added` + Course ID, or `Problem/Error` + Notes. | `CourseImporter::readRows()` |
| PublicationVerifier | Confirms `courses` row (id, name, area, duration), fetches the public URL and checks the course title is in the page (not just HTTP 200 — DA shows the homepage for unknown URLs). | — |
| ScheduleAdapter | Verifies `courseschedules` count for the course ≥ expected per scheduler; if missing, enqueues a schedule-only job calling `ScheduleKeeper::scheduleNewCourse()` (SFA, skips existing dates) / DA's `courses:schedule-missing` logic. Never recreates the course. | ScheduleKeeper / CourseScheduler |

## 4. Publishing route (recommended: keep the existing importer as the only publisher)

```
approved content → DOCX (parser round-trip OK) → upload to Drive folder "AI generated courses" (per brand)
   → existing courseimport:run (≤15 min) lists it, posts it (autoPost), writes meta + dates + FAQ queue
   → PublishingMonitor reads the sheet row (Key = fileId#1) → PublicationVerifier → ScheduleAdapter → CoursePublished event
```
- One course per DOCX, file name `AC-<brand>-<generationId>-<slug>.docx`, first line `<Area name> Courses` so the
  importer's area matcher picks the configured category (validated before upload against `faculties`).
- Needs one small, backward-compatible change to shared importer code: scan **a list** of folders
  (`docsFolderIds = [existing, generated]`). Existing files, sheet layout and statuses are unchanged.
- The importer already does the last-moment exact duplicate check; AUTO_COURSE does its own fuzzy check before upload.
- Upload happens only after content approval (review mode) or after validation + threshold (controlled auto mode),
  because `autoPost=true` posts anything in the folder.
- **Update 2026-11-26 (owner): the course folders will move to a Google Workspace Shared Drive later.** In a Shared
  Drive files belong to the drive, not to the uploader, so the robot service account (added as a Content manager
  member) can upload directly and **no owner sign-in is needed**. The upload adapter is therefore built with two
  credential modes chosen per brand in config: `service_account` (Shared Drive, preferred) and `oauth_owner`
  (fallback, below). Until the move, Milestones 1–3 do not need either.
  - After the move, run `bin/drive-check.php` (read-only). Folder ids survive a move, but the existing importer lists
    folders without `corpora=allDrives`; if the check shows 0 files listed, the shared `GoogleApi::listFolder()` needs
    that parameter before the next import run, or importing stops silently.
- **Fallback — who uploads if the folders stay in My Drive (owner chose "sign in as owner" first):** the robot service account has no Drive storage
  (quota 0) and cannot create files in the owner's My Drive. Uploads therefore use a one-time OAuth sign-in by the
  account that owns the course folders, with the narrowest scope `drive.file` (the app only sees files and folders it
  created itself — not the rest of the owner's Drive).
  - The app creates its own folder per brand ("AI generated courses – SFA" / "– DA") and shares it with the robot as
    Viewer, so the existing importer can list and read it. The owner may move these folders anywhere; access is kept.
  - Refresh token stored outside every web root and outside Git: `/etc/datacrest-automation/google-oauth-token.json`
    (root:www-data 640). OAuth client file alongside it. The robot key stays as it is for the importer.
  - The OAuth app must be in "In production" status: Google expires refresh tokens after 7 days for apps left in
    "Testing". `drive.file` is a non-sensitive scope, so no Google verification is needed.
  - If the owner revokes access or changes the password, uploads fail safely (job stays at the Upload stage, admins are
    notified, nothing is posted) until `google-oauth-setup.php` is run again.
  - Setup tool: `bin/google-oauth-setup.php start|finish|check`.
- Alternative (not recommended for Phase One): call an extracted `CourseImporter::postOne()` directly — faster, but
  creates a second path into `courses`.
- Meta description/keywords: left to the importer's `CourseMetaWriter` (no second AI call). AUTO_COURSE's SEO check
  validates title/headings/keyword overlap only.

## 5. Generated content schema (maps to what the site stores today)
`title, area (facultyID from list), duration (5|10), intro[1–3 paragraphs], target_audience[list],
objectives[list], learning_outcomes[list, rendered under "Objectives" if the parser has no separate label → decision],
methodology[paragraph, label "Training Methodology" is recognised], modules[{title, topics[list]}]` — 5-day: 5–8
modules, 10-day: 10–14 (configurable). FAQs are **not** generated here (the existing FAQ queue does it). No fees,
dates, venues, trainers, certification text.

## 6. Recommendation flow and statuses
`Pending Review → Approved | Rejected | Deferred | Duplicate`; `Approved → Queued for Generation → Generating →
Generated → (Awaiting Content Approval) → Content Approved → Uploading → Awaiting Import → Published`; any stage →
`Failed` (stage recorded, retry from that stage). Transitions enforced in one `StatusMachine` class with row-level
locking; every transition writes `course_recommendation_decisions`/history + audit + outbox.
Rejected items keep their title fingerprint; the recommender is given recent rejected titles and the duplicate check
blocks re-suggestion unless an admin reconsiders.

## 7. Proposed tables (new only; no existing table altered)
Foundation: `automation_brands`, `automation_modules`, `automation_module_entitlements`, `automation_settings`,
`automation_user_permissions`, `automation_jobs`, `automation_job_attempts`, `automation_audit_logs`,
`automation_event_outbox`, `ai_usage_logs`.
AUTO_COURSE: `course_catalogue_index` (courseID PK, brand, area, normalised title, fingerprint, tokens, level/industry
cues, embedding BLOB NULL, indexed_at), `course_recommendations`, `course_recommendation_history`,
`course_generations` (one per generation run: recommendation_id NULL for mode B, idempotency key UNIQUE, stage
statuses, drive_file_id UNIQUE, course_id UNIQUE, published_url), `course_generation_versions` (content JSON per
version/revision, edited_by), `course_validation_results`.
All: utf8mb4, `created_at/updated_at` UTC, status indexes, brand column, FK to each other only (no FK to legacy tables
such as `courses`, so the module can never block or cascade into existing data). CI4 migrations in the module namespace, `up()` creates only,
`down()` drops only these tables.

Embeddings (optional flag): 512-dim `text-embedding-3-small` style vectors of title + first 300 chars: ≈ 80 tokens ×
79k courses ≈ 6–7 M tokens one-off (cents at current small-embedding prices; exact cost shown from the price table),
≈ 2 KB per course (~60 MB SFA, ~100 MB DA). Cosine search in PHP over one area (≤ ~1.5k vectors) is milliseconds.
Recommendation: build the lexical layers first (Milestone 2), turn embeddings on at Milestone 3 only if pilot A shows
lexical matching misses paraphrased duplicates.

## 8. Security
- Module routes: `adminauth` + `automation` filter (permission) + CI4 CSRF filter enabled **for these routes only**.
- All AI output treated as data: schema-validated, HTML built by our own renderer from plain strings (no AI HTML),
  `esc()` on output; destinations/categories resolved from config/DB ids only.
- Prompt-injection: admin "additional instructions" and existing course text are wrapped as quoted data with a fixed
  system prompt; outputs that mention URLs, fees, dates, accreditation bodies are rejected by validation.
- AI receives only course titles/area profiles/brand guidelines — never applicants, users, e-mails, invoices.
- Secrets stay in `.env`; Settings page shows them masked; logs never include keys or full prompts with secrets.
- Rate limit on generation endpoints; all actions audited.

## 9. Future module contracts (documented, not built)
Events (outbox, JSON, `event_id`, `event_type`, `brand_code`, `occurred_at` UTC, `correlation_id`, `payload`):
`CourseRecommendationCreated{recommendation_id, title, area_id}`, `CourseRecommendationApproved{…, approved_by}`,
`CourseRecommendationRejected{…}` (added in M2),
`CourseGenerationRequested{generation_id, source}`, `CourseGenerated{generation_id, version}`,
`CourseValidated{generation_id, quality_score, passed}`, `CourseApproved{generation_id}`,
`CourseDocumentUploaded{generation_id, drive_file_id}`,
`CoursePublished{course_id, area_id, title, url, published_at}`, `CourseSchedulesGenerated{course_id, count}`,
`CoursePublishingFailed{generation_id, stage, error_code}`.
Consumers later: AUTO_SEO_GEO (CoursePublished → SEO checks), AUTO_SOCIAL (published course pool), AUTO_CONTENT,
AUTO_MARKET (adds evidence type `market` to scoring via a `ScoringSignalProvider` interface), AUTO_LEAD (course/area ids).
Each needs its own spec + authorisation; none is registered, migrated or shown in menus in Phase One.
