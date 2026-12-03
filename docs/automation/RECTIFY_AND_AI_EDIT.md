# Rectifying the Title list, and AI edits of courses on the website (3 Dec 2026)

Branch `rectify-ai-edit` (from release `2026-12-03a`). Full suite 223/223 OK (3 Dec). Owner's request: "Create an option of rectifying errors: clear duplication,
edit long titles, add sort by, and bulk rectification. Also AI-edit course details if need be (e.g. course 30349)."

## 1. Title list (AI courses → Title list)
| Tool | What it does |
|---|---|
| **Fix / edit** (under every waiting, not added, duplicate or removed title) | Change the wording (e.g. shorten a title over 150 characters) and the duration, then **Save and check**: passes → "Waiting"; still failing → stays "Not added" with the new reason. |
| **Ticked titles** (checkbox per row, tick-all per page) | Check again · set to 5 / 10 days and check again · move to another area and check again · remove. Long selections are fully checked for ~40 s; the rest wait and are checked when they start. |
| **Clear all duplicates** (tab "Already in the list") | Moves the duplicate records to "Removed" (the originals stay). |
| **Search + sort** | Title contains …; newest / oldest / title A–Z / Z–A / status / reason. Filters are kept on every page link. |
Started titles cannot be changed here (open their course instead).

## 2. Edit with AI (a course already on the website)
On a published course's page: **Edit with AI** with a ready instruction (bring it to the house style · fix the introduction only ·
more search-friendly · more practical topics) and/or your own words. In **Generated courses**, tick courses (filter
"House style not met", sort by title/quality…) and **Queue AI edits** for all of them at once (up to 200).
- A background job has the AI revise the version that is on the website; the result is saved as a new version and checked like a new course.
- **Applied by itself** when "Publish as generated" is on, the safety checks pass and it is not a specialist topic (house-style misses
  allowed, as for new courses). Otherwise **Ready to apply** (someone with publish rights clicks Apply) or **Held** (a safety check
  fails: fee, claim, words never used… — cannot be applied; discard or ask again).
- **Only the course text changes** (`courses.introText`, built by the site's own importer parser from the Word file, exactly as on import).
  Never the title, address, area, duration, fee, dates or meta text. The website version is updated in the publication record, so
  the publication checks keep matching.
- **Undo** puts the previous text back — refused if the text was changed by hand since (nothing is overwritten silently).
- Each edit is in the course's history and the audit log; about $0.01–0.02 per edit (gpt-4o).
- A course's own page no longer counts as a duplicate of itself in the originality check (needed to re-check published courses).

New table `course_live_edits` (migration `CreateAutoCourseLiveEdits`; `automation:install` on both sites). New job `auto_course.live_edit`.

### Course 30349 (Internet of Things and Intelligent International Trade Logistics)
Its introduction is 2 paragraphs of 100 words (200 in total), inside the 170–230 rule; the generation passed every check. If it
still reads too long, either ask "Fix the introduction only" with e.g. "about 80 words per paragraph", or lower the house-style
introduction range (Settings → House style) so every new course is shorter.

## Tests
`TitleListTest::testNotAddedTitlesCanBeFixedCheckedAgainClearedAndSorted`; `PublishTest::testAiEditReplacesTheCourseTextOnTheWebsiteAndCanBeUndone`,
`testAiEditIsHeldWhenASafetyCheckFailsAndWaitsForAPersonWithoutPublishAsGenerated`, `testOnlyCoursesOnTheWebsiteCanBeEditedThisWay`
(real site importer parser); MigrationTest (11 migrations).

## Staging (SFA, user #4)
Course page shows "Edit with AI" for a published course; request queued (job `auto_course.live_edit`, no AI key on staging, so not run).
Generated courses: checkboxes on published rows, filter + sort pages 200. Title list: a skipped title fixed (moved to area 72 → it was
a duplicate there), ticked titles set to 10 days and checked again (one now waiting, one still matching an existing course), 3 duplicates cleared.
