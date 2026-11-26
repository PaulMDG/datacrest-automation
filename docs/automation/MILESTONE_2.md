# Milestone 2 — Catalogue analysis and Recommended Courses (built on staging, awaiting review)

Branch `milestone-2-recommendations`, built on top of Milestone 1. It is installed on the two staging copies only.
Live code, live databases and the live crontab are untouched. No real AI call was made: staging has no OpenAI key, and every test used canned AI answers.

## What exists now
| Part | Where | Notes |
|---|---|---|
| 3 new tables | `2026-11-27-090000_CreateAutoCourseRecommendations.php` | `course_catalogue_index` (FULLTEXT on words), `course_recommendations`, `course_recommendation_history`. They create new tables only and have no FK to `courses`. |
| Catalogue index | `Modules/AutoCourse/Catalogue/CatalogueIndex.php`, `automation:index [--full]` | Reads `courses`/`faculties` only and never writes them. Incremental: new ids plus `dateModified` changes. `--full` re-reads everything and drops index rows of deleted courses. With `automation.crossBrandDatabase` set, it also reads the other brand's titles through a SELECT-only grant. SFA (29,811) plus DA (49,692) take about 20 s and 53 MB; an incremental run takes 0.3 s. |
| Area analysis | `CatalogueAnalysis.php` | See the profile breakdown below this table. The profile is the only catalogue data the AI ever sees, about 1–2k tokens per area. |
| Duplicate checks | `DuplicateDetector.php`, `automation:index --check "<title>" --area N` | See the layers below this table. A check takes about 0.2 s on the real catalogue. |
| Opportunity score | `OpportunityScorer.php` | See the scoring rules below this table. |
| Content checks on AI output | `ItemPolicy.php` | See the refusal list below this table. |
| Prompt | `Prompts/RecommendPrompt.php` (`recommend.v1`) | Strict JSON schema. Admin instructions are passed as quoted data. The "no market claims" rule is built in. |
| Statuses | `StatusMachine.php` | The 10 statuses from the spec. Each change locks the row, re-checks the current status, and writes history, audit and outbox entries in one transaction. A second click on the same action is refused, never repeated. |
| Requests and jobs | `RecommendationService.php`, `RecommendHandler`, `automation:recommend` | See the request modes below this table. |
| Approval centre | `/admin/automation/recommendations` | See the page list below this table. |

**Area analysis.** Each area profile contains:
- the number of courses;
- the 5-day and 10-day mix;
- the level mix (beginner/intermediate/advanced, taken from the title wording only);
- the characteristic keywords (TF-IDF);
- titles that may be outdated (they mention a year five or more years old);
- an evenly spread sample of 80 titles.

Gap discovery across the whole catalogue looks at the admin's priority areas first, then the least-covered areas.

**Duplicate check layers:**
1. Exact title, using the importer's own normalise rule (byte-identical; a test guards this).
2. Same slug.
3. Same set of words in a different order.
4. Fuzzy: word overlap plus spelling similarity.

The checks are category-aware: other areas need a higher score to count as a match. They compare against:
- the course index;
- the other brand's courses (shown for information only, never decisive);
- all recommendations, including rejected ones;
- earlier items in the same batch.

The checks only report matches. They never change a course.

**Opportunity score.** The weights are 30/25/20/15/10 and can be changed in settings.
- Catalogue gap and originality are measured from the catalogue.
- Industry relevance, professional relevance and feasibility are AI ratings, each with a stated reason.
- A criterion that can't be rated is marked unknown: it is left out of the score and lowers the separate confidence figure.
- Industry relevance is unknown whenever no priority industries are set.
- A possible duplicate lowers confidence by 15.
- Evidence is always shown as "catalogue + business priorities".

**Content checks on AI output.** A proposal is refused when it contains any of:
- an answer instead of a title;
- a link, price, accreditation or partnership claim, market-demand claim, guarantee, date or venue;
- HTML;
- a duration other than the allowed 5 or 10 days.

Refused items are listed in the request's result.

**Request modes:**
- A is a manual request.
- B is gap discovery for one area or the whole catalogue (split across areas).
- C is scheduled (`--scheduled`): it stays off until `auto_course.scheduled_recommendations` is turned on, then runs once per `schedule.every_days`.

Protections:
- A double submission within the same minute queues only one job.
- A daily limit applies.
- A job retried after it stored its results does not call the AI again.
- A job whose AI call fails stores nothing.

**Approval centre pages:**
- A list with status tabs, filters (area, source, minimum score, title search), bulk approve, reject, defer and regenerate with a note, recent requests with their results and cost, and the "Generate Approved Courses" button. The button is disabled until Milestone 3 adds generation.
- A detail page with the score breakdown, the similar courses (linked), the history, decision buttons, and "edit before approval". Saving an edit re-runs the duplicate check and re-scores; an edit that matches an existing course is refused; a stale form ("someone else changed this") is refused.
- A request form.

## Staging changes in this milestone
- Both staging `.env` files have `automation.crossBrandCode` and `automation.crossBrandDatabase` set.
- Each staging DB user was given SELECT on 7 columns of the other staging site's `courses` and 2 columns of `faculties`. They have no write access.
- On SFA staging:
  - AUTO_COURSE is enabled and user 4 has `auto_course.*`;
  - the test prices for gpt-4o-mini are 0.15 / 0.60 USD per 1M tokens;
  - the budget is 1 USD a day and 10 USD a month;
  - three priority industries are set.
- DA staging stays disabled.
- `/var/www/auto-stg/stg_seed_fake_ai.php` is a staging-only helper. It runs one recommendation request with canned AI answers.

## Verified
- **81 PHPUnit tests (312 assertions).** The new tests cover:
  - the importer normalise and slug rules (identical);
  - tokens and levels;
  - full and incremental indexing;
  - area analysis;
  - every duplicate layer;
  - the full flow: scored, flagged as duplicate, refused by checks, outbox entries;
  - only the chosen area is sent to the AI;
  - an unknown rating lowers confidence;
  - a retried job does not call the AI again;
  - double submission;
  - validation, permissions and the daily limit;
  - the gap-discovery split;
  - decisions and their history;
  - double approval refused;
  - generation blocked until M3;
  - a rejected title is not re-suggested until reconsidered;
  - edit revalidation and the optimistic lock;
  - regeneration;
  - the schedule switched off, then interval-driven;
  - an AI failure leaves no partial rows.
- **Staging, real catalogue:**
  - The duplicate verdicts are sensible. For example, "Participatory Evaluation and Monitoring" matches an existing course at 100%.
  - On HTTP:
    - a missing CSRF token is refused;
    - a cross-site post gets 403;
    - a valid request queues one job;
    - the real worker stops it with "API key not set" at $0.
  - With canned AI answers:
    - 2 recommendations were created;
    - 1 was flagged as a duplicate of an existing SFA course;
    - 1 was refused by the content checks.
  - Approve, second approve (refused), edit to an existing title (refused, with the match named), a valid edit, bulk defer (a duplicate skipped with its reason), reject and Generate (blocked until M3) all behave as expected.
  - A staff member without permission gets 403.
- **Live:** `skills_connect` and `dataafrique_db` have no new tables and no new grants.

## Configuration needed before real use (CLI for now; a settings page arrives in M5)
```
php8.5 spark automation:setting set ai.prices '{"gpt-4o-mini":{"input_per_1m":<from OpenAI price page>,"output_per_1m":<…>}}'
php8.5 spark automation:setting set ai.budget.daily_usd 2        # and ai.budget.monthly_usd
php8.5 spark automation:setting set auto_course.brand.priority_industries '["…","…"]'
php8.5 spark automation:setting set auto_course.brand.audiences '["…"]'
php8.5 spark automation:setting set auto_course.brand.writing_guidelines '"…"'
php8.5 spark automation:setting set auto_course.priority_areas '[<facultyID>, …]'   # optional; avoid_areas likewise
php8.5 spark automation:permission grant <userID> auto_course.view   (… recommend / approve_recommendation)
```
Cron lines to add at go-live (installed by the owner):
```
15 2 * * *  cd <core> && php8.5 spark automation:index --full >> writable/logs/automation-index.log 2>&1
30 6 * * *  cd <core> && php8.5 spark automation:recommend --scheduled >> writable/logs/automation-worker.log 2>&1
```
For live, each site's DB user needs a SELECT grant on the other site's `courses` and `faculties` columns before cross-brand matching can work. That grant needs explicit authorisation. Without it, cross-brand matching is simply off.

## Rollback
`php8.5 spark automation:uninstall --steps 1 --yes` drops only the 3 Milestone 2 tables, when M2 is the newest installed (corrected in M6). Never use `spark migrate:rollback` for the module: it rolls back by batch, ignores `-n`, and can undo the site's own migrations (see MILESTONE_6.md).
On staging, `REVOKE` the cross-brand SELECT grants.

## Decisions taken (change if you disagree)
- Embeddings are not used. The lexical layers find the real duplicates tested so far; revisit after the first real AI pilot.
- Rejected titles block re-suggestion until an admin reconsiders them or edits the title materially.
- Editing is allowed only before approval. To change an approved item, reopen it first; this keeps approved items stable for generation.
- The area profile is computed on demand (milliseconds), not stored. No extra table.
- Regenerate creates one new idea per selected item and rejects the original once the new one exists.
- Outbox gains `CourseRecommendationRejected`, alongside Created and Approved.
