# Milestone 3 — Course generation, validation and content approval (built on staging, awaiting review)

Branch `milestone-3-generation`, built on top of M1 and M2. It runs on the staging copies only.
Live code, live databases and the live crontab are untouched. No real AI call was made: staging has no OpenAI key, so every run used canned AI answers.

## How a course is made
1. **Mode A (from a recommendation).** An admin selects approved recommendations and presses "Generate Approved Courses".
   - A confirmation page shows the estimated AI cost and today's generation count first.
   - The recommendation moves to "Queued for generation" in the same transaction that creates exactly one generation and one job.
   - A recommendation can never be queued twice.
2. **Mode B (a specific course).** An admin types a title, area, duration, audience and instructions, then presses **Check**.
   - The check covers content rules, area, duplicates (with the matches listed), any active generation with the same title, the daily limit, the cost estimate, and a specialist-topic warning.
   - **Confirm** re-runs the checks, then queues the course.
3. **Mode C (bulk)** is Mode A with several selected recommendations.
   - All three modes use the same job, validation and approval path.
   - Courses are always written in the background, never inside a web request.
4. **The job** (`auto_course.generate`):
   - The AI writes the course body (`generate.v1` (v2 since go-live: explicit length limits), strict JSON). The title, area and duration come from the approved brief, and the AI cannot change them.
   - An independent AI review follows (`review.v1` (now v2); a cheaper model can be set for it).
   - Then come the rule checks and the quality score.
   - If a blocking check fails or the score is under the threshold, the AI revises (`revise.v1` (now v2)) with the exact problems listed. This happens at most `auto_course.generation.max_revisions` times (default 2); after that the course goes to **manual review**. It never loops forever.
   - A retried job resumes from the last saved draft rather than writing it again.
   - If the AI review fails, the score falls back to rules only, and the page says so.
5. **Routing** (`auto_course.publishing_mode`):
   - **review** (default) or **manual**: the course goes to "Awaiting content approval".
   - **controlled_auto**: the course is approved automatically, but only when every blocking check passes, the score meets the threshold, and it is not a specialist topic.
   - Failing courses always go to "Needs manual review".
   - Milestone 4 takes over from "Content approved".

## Content = the sites' Word layout, nothing more
- **Plain-text fields:** introduction (2–3 paragraphs), Target Audience, Objectives (the label is set per brand, with a "By the end…" lead line), optional Learning Outcomes and Training Methodology, and modules made of a title plus topics.
- **Default sizes** follow recent courses: 5 days = 10 modules, 10 days = 18, with 4–6 topics each. They can be changed in `auto_course.content.style`.
- **Brand style:** DA staging uses "Course Objectives"; SFA uses "Objectives".
- **Not generated:** fees, dates, venues, trainers, FAQs and meta tags. Those come from the sites' own records, the importer's meta writer and the existing FAQ queue.
- **AI text is never HTML.** Our renderer escapes it. Sections the brand does not publish are dropped, so they are never stored or checked.
- **The `.docx` is real.** `DocxWriter` builds it with no new dependency. `ParserRoundTrip` reads it back with **the site's own `App\Libraries\CourseDocParser`**. A course passes only when the importer sees exactly one course with the same title, days and module count, reports no issues, and would publish the same text the preview shows. This was verified with both the SFA and the DA parser.

## Checks
**Blocking checks** (any failure blocks approval and publishing, whatever the score):
- required sections present;
- the area exists;
- the duration is allowed;
- the structure sizes are within range, with no duplicate module titles;
- the introduction covers at least 60% of the title's words and is the right length;
- no HTML, Markdown, control characters, personal data or keys;
- no unsupported claims (see the list below);
- no organisation or brand name;
- the parser round trip passes;
- originality: the title is not an existing course, and no module text shares 60% or more of its phrasing with the closest existing courses.

The claim patterns target statements about *this course*, so legitimate topics pass. Examples that pass: "hospital accreditation standards", "user fee policies", "budgets approved by parliament", "hotel management". The claims that are blocked:
- fees and prices;
- dates and venues;
- accreditation or approval of the course, endorsements and partnerships;
- certificates and CPD;
- trainer qualifications;
- testimonials, statistics and guarantees;
- market-demand claims;
- links.

**Quality score** (0–100; weights 25/20/20/15/10/10; threshold 85; all configurable):

| Criterion | How it is measured |
|---|---|
| relevance | AI review blended with title coverage |
| structure | AI review blended with size and repeated-topic rules |
| practical | AI review blended with the share of modules that have a case study or exercise |
| originality | Rules only: content shingles and title similarity |
| writing | AI review blended with filler phrases and repetitive objectives |
| seo | Rules only: title length, topic named in the first paragraph, first paragraph length |

**Specialist topics** (`auto_course.specialist_topics`, a default list of medical, aviation safety, nuclear, legal, high-voltage and similar topics) are flagged. They are never auto-approved. To approve one, the name of the subject expert who reviewed it is required.

## Content approval centre (`/admin/automation/courses`)
**List:** status tabs, area and specialist filters, quality score, pass/fail on the checks, versions and AI cost.

**Course page:**
- a preview exactly as the website will show it;
- every blocking check with its reason;
- the quality breakdown with the reasons and the reviewer's notes;
- the closest existing course;
- all versions (each one can be viewed) and the history.

**Actions:**
- **Approve content** is disabled while blocking checks fail. A specialist topic needs the expert's name.
- **Reject** sends the recommendation back to "Approved", so it can be generated again or rejected.
- **Ask the AI to revise** takes instructions, with a limit of 3 per course.
- **Edit content** uses simple text boxes; modules are written as `# Module title` followed by topic lines. Saving creates a new version and re-runs every check with no AI cost. A stale form is refused.
- **Retry** is available after a failure.

**Permissions:**
- `auto_course.generate` covers queueing, revising and retrying.
- `auto_course.approve_content` covers approving, rejecting and editing.

## Verified
- **104 PHPUnit tests (411 assertions), all passing.** 23 of them are new for this milestone and cover:
  - the round trip through the real site parser for 5 and 10 days and two brand styles;
  - a misread line being caught;
  - every blocking rule;
  - legitimate topics not blocked;
  - an existing title blocked;
  - specialist flagging;
  - low AI ratings lowering the score without blocking;
  - the mode A happy path, including its events;
  - an automatic revision fixing a problem;
  - the revision limit leading to manual review, with approval refused;
  - controlled_auto approving, but never a specialist topic without the expert;
  - permissions;
  - reject followed by a new run;
  - a staff revision and its limit;
  - a staff edit (new version, no AI call, stale form refused);
  - mode B check and queue, with the same title refused;
  - failure, then retry;
  - resume after a saved draft;
  - the bulk estimate;
  - the daily limit.
- **Staging (SFA, real catalogue, canned AI answers):**
  - Mode A: a course was generated with quality 90, all checks passing, at an AI cost of $0.0052.
  - Edit, then approve, worked; the course is now "Content approved".
  - Bulk generate showed its confirmation page with the estimate and correctly skipped a rejected recommendation.
  - With no API key, the run failed with a clear error and the recommendation was marked failed. Retry over HTTP worked.
  - A run that kept getting claim-filled answers stopped after 2 automatic revisions and went to manual review. Its approve button was disabled.
  - An edit over HTTP fixed it, the stale form was refused, and a requested AI revision produced version 5 with quality 91, awaiting approval.
  - DA's layout round-trips through DA's own parser with "Course Objectives".
- Live `skills_connect` and `dataafrique_db` have no new tables.

## Bugs found and fixed during staging
- The course was checked against its own source recommendation for originality, which capped the score at about 85. It is now excluded.
- A failed course with no draft did not show Retry.
- Text in sections the brand does not publish could block a course. Those sections are now dropped.
- The edit handler crashed (a static closure). Fixed.

## Configuration before real use (CLI until the settings page in M5)
```
php8.5 spark automation:setting set ai.models '{"default":"gpt-4o-mini","auto_course.generate":"<stronger model>","auto_course.revise":"<stronger model>","auto_course.review":"gpt-4o-mini"}'
php8.5 spark automation:setting set ai.prices '{…every model used…}'
php8.5 spark automation:setting set auto_course.content.style '{"objectives_label":"Course Objectives"}'    # DA
php8.5 spark automation:setting set auto_course.specialist_topics '[…]'     # review the default list
php8.5 spark automation:setting set auto_course.quality.threshold 85
php8.5 spark automation:permission grant <userID> auto_course.generate      # and auto_course.approve_content
```
Still to confirm with the owner: **are certificates issued?** If yes, the certificate rule can allow neutral wording.

## Rollback
`php8.5 spark automation:uninstall --steps 1 --yes` drops only the 4 Milestone 3 tables, when M3 is the newest installed (corrected in M6). Never use `spark migrate:rollback` for the module: it rolls back by batch, ignores `-n`, and can undo the site's own migrations (see MILESTONE_6.md).
The M2 recommendation statuses added in this milestone (`content_rejected`, `retry_system`) are code only.

## Decisions taken (change if you disagree)
- **The .docx writer is part of this milestone,** without PHPWord. This settles the open M0 decision: no new dependency in the sites. Milestone 4 adds the upload.
- **Embeddings are still off.** The lexical checks and content shingles caught everything in testing; revisit after the first real pilot.
- **Staff edits keep the title, area and duration fixed.** To change those, reject the course and edit the recommendation.
