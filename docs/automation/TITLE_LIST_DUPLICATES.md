# Title list: duplicates, repeated clicks, subject wording (3 Dec 2026)

**LIVE on both sites since 3 Dec 2026 10:19 UTC** (release `2026-12-03a`, owner approved "Yes, push to live"). Branch `title-list-duplicates` (from release `2026-12-02b`). Full suite 219/219 OK (3 Dec).

## Why
On 3 Dec 07:20 UTC the same 500-title list (Trade and Trade Policy) was sent twice, 45 s apart. The second copy was correctly
not added, but the page listed all of it under "Not added (504)", mixed with the 3 real refusals, so it looked as if 500 titles had failed.

## What changed
1. **Duplicates shown apart.** A title already on the list (waiting, starting, or started and its course not rejected/failed) is saved as
   status `duplicate`, tab **"Already in the list"**, with "Not added again. The original (#ID) is waiting / started: #course status".
   "Not added" now holds only real refusals. The message after adding says "N were already on the list and were not added again".
2. **Repeated click ignored.** The same person sending the same list for the same area within 3 minutes (`TitleList::REPEAT_SECONDS`)
   is refused as a whole ("This list was already added at HH:MM:SS UTC … Nothing was added twice"). The button also disables itself
   and says "Adding… (a long list takes up to a minute)".
3. **Subject wording in a title a person typed.** "guarantee", "accreditation" and "market demand / high demand" in the *title* (Title list or
   "Write a specific course") are accepted with a warning; in the note to the writer they are still refused. Such a course is
   flagged like a specialist topic ("title wording: a guarantee"), so it is **always held for a person**, also with "Publish as generated";
   the approver names who checked it. The title's own word does not fail the content claims check (otherwise it could never be approved).
4. Page text says courses are published as written when "Publish as generated" is on.

Code: `TitleList::add()/original()/assertNotRepeated()/rows()/counts()`, `ItemPolicy::hits()/TOPIC_WORDS`,
`ContentValidator::titleWording()` (+ `specialistHits()`, claims check), `GenerationService::checkDirect()`, controller + view.
Tests: `TitleListTest::testTheSameListSentTwiceIsNotAddedTwiceAndDuplicatesShowTheirOriginal`,
`testATitleNamingGuaranteesOrAccreditationIsAcceptedButAlwaysHeldForAPerson` (+ updated duplicate test).

## Staging (SFA, user #4)
Same 4-line list posted twice: second refused, 4 rows only. Re-sent 10 min later: "0 added. 2 were already on the list…", tab
"Already in the list (2)", each row "The original (#1009) is started: #8 Queued". Guarantee/accreditation titles accepted.

## Go-live plan (needs approval)
Release only, no migration. Data: SFA's 501 rows of 3 Dec with reason "already in the title list" → status `duplicate`
(backup of `course_title_requests` first; undo = restore). The 2 refused titles (transit guarantee, accreditation) can then be re-added.

## Go-live — 3 Dec 2026 (times UTC)
| Time | Step |
|---|---|
| 10:19 | Backup `/root/automation-backups/titledup-golive-202612031019/` (`course_title_requests` of both sites) + `rollback.sh`. Tag `release-2026-12-03a` (066394a), worktree, `current` → `2026-12-03a`, `php-fpm8.5 -t`, reload. |
| 10:20 | SFA: 499 rows "already in the title list" → `duplicate` (DA: none). SFA list: Waiting 297, Started 399, Not added 5, Already in the list 499. |
| 10:21 | 7 module pages × 2 sites 200 for user #4, logged out 302, home 200; duplicate rows show their original. Health OK (queue empty, worker running). No new errors. |

**Rollback:** `rollback.sh` (release `2026-12-02b`, reload, duplicate rows back to "skipped").
