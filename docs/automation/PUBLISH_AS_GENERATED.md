# Publish as generated (1 Dec 2026)

**LIVE on both sites since 1 Dec 2026 18:17 UTC** (release `2026-12-01g`, send fix `2026-12-01h` 18:23). Owner's instruction:
"Publish all queued content without revisions. When content is generated autopublish as it is without need to review or revision."

## What it does (setting `auto_course.publishing.as_is`, Settings → Publishing; ON for SFA and DA)
- **No automatic AI revisions.** The first draft is the course.
- **No review.** Every course whose **safety** checks pass is approved and sent to the website by itself, even when it misses
  the house-style lengths/counts (`intro_length`, `structure`, `title_relevance`) or scores below the quality threshold.
  Its history says "Published as generated (no review)", with what was not met.
- **Still held for a person** (status "Needs manual review"/"Needs review"), never published by themselves:
  fees/prices/accreditation/certificate/trainer claims, unsafe HTML, the brand name, a Word file the importer would misread,
  a copy of an existing course (originality), words never used (Kenya), days in the introduction, and specialist topics
  (Settings → Generation → specialist topics; e.g. medical, aviation safety). These are the master-prompt safeguards.
- A person can still approve such a held course if only house-style checks fail; safety failures must be edited first.

Code: `GenerationService::STYLE_CHECKS`, `asIs()`, `onlyStyleFails()`; routing in the generation job; `approve()`;
`PublishService::afterApproval()` and `preflight()`. Tests: `GenerationTest::testPublishAsGeneratedSkipsRevisionsAndReviewButNotSafetyChecks`,
`PublishTest::testPublishAsGeneratedSendsACourseThatMissesOnlyTheHouseStyle`. Full suite 214/214 (before the send fix; Publish + Generation 22 + 27 after).

## Go-live (UTC)
| Time | Step |
|---|---|
| 18:17 | Backup `/root/automation-backups/asis-golive-*/` (automation_settings + course_generations, both sites) + `rollback.sh`. Release `2026-12-01g`, reload. Setting ON on SFA and DA. |
| 18:18 | Waiting drafts approved as user #4 ("Published as generated"): SFA #4–#12 (all failed only the introduction length, 106–158 words vs 170–230), DA #2–#3 (passed). DA sent at once; SFA not sent: the send pre-check still required every check. |
| 18:23 | Fix released (`2026-12-01h`); SFA #4–#12 sent (`automation:publish --send`). |

**Turning it off:** Settings → Publishing, untick "Publish as generated" (or `spark automation:setting set auto_course.publishing.as_is false`).
Courses already published stay; withdraw one from its course page if needed. Code rollback: `rollback.sh` (setting off, release `2026-12-01f`).
| 18:37–18:50 | Published: SFA courses 29994–30002 (9, 40 dates each), DA 55805 and 55806 (52 dates each). |
