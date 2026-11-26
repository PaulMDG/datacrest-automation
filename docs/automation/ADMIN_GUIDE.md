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
3. **Writing.** Choose **Generate approved courses** (you see the estimated AI cost first), or **Write a specific course** for a title you choose. The AI writes:
   - the introduction;
   - the audience;
   - the objectives;
   - the modules.

   It never writes fees, dates, venues, trainers or certificates.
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

## Pages
- **Overview:** what is waiting for you, what was published, AI spend against the budget, and the pause buttons.
- **Pipeline:** every course on its way, by stage. Red means it has waited longer than usual.
- **Recommendations** and **Generated courses:** the lists and the review pages.
- **Published:** the history, with a CSV download.
- **AI costs:** spend per day, per task and per published course.
- **Audit log:** who did what and when. It cannot be edited.
- **Settings** (administrators): limits, quality threshold, budget, AI models and prices, brand texts, alert e-mails, summary e-mail, and permissions.
- **Health:** technical checks.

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
