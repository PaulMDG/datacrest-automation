# AI courses — guide for staff

Everything is under **Admin → AI courses** (`/admin/automation`). What you can do depends on the permissions an
administrator gave you (Settings → Who may do what).

## The journey of a course
1. **Recommendation.** You ask for course ideas for a training area, or the schedule does. Each idea comes with:
   - a score that explains itself;
   - the closest existing courses;
   - a duplicate warning where one applies.

   The ideas come from your own catalogue and the brand priorities. They are **not** market or search data.
2. **Decision.** You approve, reject, defer or edit each idea. Nothing is written until an idea is approved.
3. **Writing.** Choose **Generate approved courses** (you see the estimated AI cost first), **Write a specific course** for one title you choose,
   or paste many titles into the **Title list** (see below). The AI writes:
   - the introduction;
   - the audience;
   - the objectives;
   - the modules.

   It never writes fees, dates, venues, trainers or certificates. It follows the house style set in Settings → Generation → House style
   (since 1 Dec 2026: 2 introduction paragraphs of about 6 lines, 11 audience items, 12 objectives, 10 modules for 5 days and 18 for
   10 days, 5 bullets per module). The introduction never mentions the number of days, and the words in Settings → Generation → "Words never used" (Kenya) never appear.
4. **Checks.** Every course is checked automatically:
   - **Rules:** the right structure, no prices or claims, not a copy of an existing course, and the Word file reads back correctly.
   - **Quality:** it gets a quality score.

   If it falls short, the AI tries again, at most twice. After that it waits for a person.
5. **Content approval.** You read the preview exactly as the website will show it. Then you either:
   - **approve**;
   - **reject**;
   - **ask the AI to revise** (say what to change);
   - **edit the text yourself** (free and checked again at once).

   Specialist topics (medical, aviation safety, legal and similar) need the name of the expert who checked them.
6. **Send to website.** This puts the Word file in the "AI generated courses" folder. Your usual course import posts it within about 15 minutes, with its dates, meta text and FAQs.
   - To stop it at the last moment, tick **Hold** on its row in the import sheet, or press **Withdraw** on the course page.
7. **Published.** The system checks the result on the website:
   - title, area and duration;
   - the course text is identical to what was approved;
   - there are upcoming dates;
   - the page loads.

   Anything wrong shows as **Published – needs attention** and is e-mailed.

## Title list (client requests, experience in the industry)
**AI courses → Title list.** Paste titles, one per line; choose the training area, the duration (a line ending in `| 10` or `| 5` gets
its own), where they come from, and an optional note for the writer.
- The wording is kept and "Training Course" is added at the end; list numbers and bullets are dropped.
- A title that matches an existing course, a rejected idea, a course being written, or a title already waiting is refused with the reason.
- The rest start straight away while today's limit has room (10 a day); the others start by themselves the next days, oldest first.
- Each becomes a normal generated course: checks, review and approval as above. A waiting title can be removed.

## Pages
- **Overview:** what is waiting for you, what was published, AI spend against the budget, and the pause buttons.
- **Pipeline:** every course on its way, by stage. Red means it has waited longer than usual.
- **Recommendations** and **Generated courses:** the lists and the review pages.
- **Published:** the history, with a CSV download.
- **AI costs:** spend per day, per task and per published course.
- **Audit log:** who did what and when. It cannot be edited.
- **Settings** (administrators): limits, quality threshold, budget, AI models and prices, brand texts, alert e-mails, summary e-mail, and permissions.
- **Health:** technical checks.

Long lists have a page bar at the bottom ("Showing 51–100 of 980", first/last page). Dropdowns with many options (training areas,
users) can be searched by typing.

## SEO (AUTO_SEO_GEO): **AI courses → SEO**
- **Overview:** pages known to the site and the sitemap; the nightly technical check and its issues by priority (P0 most urgent).
- **Issues:** problems found on the pages (missing titles, long titles, broken links…). Open a rule to see its pages; **Ignore** one
  that is fine as it is.
- **Duplicate courses:** courses that compete with each other: the **same address** (only the oldest opens) or the **same meaning**.
  Open a group, **decide** (merge into one course, keep both, unpublish one…), then someone with the approve permission **approves**.
  Deciding and approving change nothing on the website.
- **Bulk: safe same-address groups:** decide, approve and apply hundreds of identical, safe cases in three presses (each checked again
  against the live site). Anything unusual is left for a person.
- **Apply / Changes:** an approved merge or unpublish can be **applied** to the website (only when "Allow approvers to apply" is on,
  at most 100 courses a day). Every change is listed under **Changes** with what it did and can be **undone** there (the courses are
  published again). Nothing is ever deleted.
- **Crawlers:** which search and AI bots visited, per day.

## When something goes wrong
| You see | What to do |
|---|---|
| **Failed** (while writing) | Press **Retry**. If the AI budget is used up, it waits until the next day by itself. |
| **Needs manual review** | The AI could not meet the checks. Edit the text, ask for a revision, or reject. |
| **Upload failed** | Nothing was posted. Read the reason (often the Drive folder access), then **Retry upload**. |
| **Import problem** | The import sheet reported a problem. Read the note, fix it in the sheet, or **Withdraw**. |
| **Published – needs attention** | It is on the website, but a check failed. If it has no dates, press **Create dates**. If the text differs, compare it with the approved version. |
| Nothing is moving | Look at the Overview's **Background work**. If the worker has not been seen for minutes, tell the administrator (cron). |

## Stopping everything
- **Pause AUTO_COURSE** (Overview or Settings) stops new work at once. Pages stay readable.
- **Emergency stop** does the same for all automation.
- **Resume** with the same button. Every switch is recorded in the audit log.

## Good to know
- Nothing here ever deletes or changes an existing course, its fees, venues or trainers.
- AI costs are capped by the daily and monthly budget; calls beyond it are refused.
- No customer or registration data is ever sent to the AI.
