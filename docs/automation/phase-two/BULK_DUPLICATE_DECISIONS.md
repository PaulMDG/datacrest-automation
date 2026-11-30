# Phase Two — bulk decisions for safe same-address duplicates (S7 + S4)

**Status:** built and tried on the isolated staging copies; **LIVE on both sites since 30 Nov 2026 22:49 UTC** (release `2026-12-01b`, owner approved "Yes, push to live"). Nothing decided yet.
Branch `phase-two-bulk-decisions`.

## Why
SFA has 525 and DA 303 groups of published courses that share one web address. Only the oldest opens at the address; the others are
hidden copies that still show in lists, search, area pages and city pages (with their own dates), all linking to the same page.
Deciding them one by one is hundreds of clicks; nearly all are the same, safe case.

## What it does
Duplicate courses → **Bulk: safe same-address groups** (`admin/automation/seo/duplicates/bulk`). Three separate steps, each with its own button:

| Step | Permission | What happens |
|---|---|---|
| 1. Decide | `auto_seo_geo.decide` | Records “merge, keep the course that opens at the address” on every safe open group. Nothing changes on the website. |
| 2. Approve | `auto_seo_geo.approve` | Approves the bulk decisions (only those made by step 1). Nothing changes on the website. |
| 3. Apply | `auto_seo_geo.approve` + “Allow approvers to apply…” on | Applies approved bulk decisions through S4: each group is its own change (versions, undo one by one under SEO → Changes), until today's limit (Settings → SEO, default 100 courses a day). The rest waits for the next day. |

Merging a same-address group needs **no redirect**: the address keeps opening the kept course; the hidden copies are unpublished
(nothing deleted; dates, applications and history stay attached to the course).

## “Safe” (checked against the live tables when the page opens and again when a button is pressed)
- every course in the group is still published under the group's address, and no other published course shares it;
- the course kept is the one that opens at the address (the oldest) — the suggestion of the duplicate search;
- the hidden copies have **no applications**;
- all titles are the same (ignoring capitals and spaces);
- nobody loses the only upcoming dates: if a hidden copy has dates, the kept course has dates too;
- the address has no redirect rule from an earlier change.
Anything else is listed with the reason and left for a person (open the group and decide as before).

## Safeguards
- **The list shown is the list acted on:** each form carries a fingerprint of the groups shown. If anything changed in between (a new
  application, a course edited, someone deciding by hand), nothing is done and the page asks to review the new list.
- Later steps only pick up decisions made by step 1 (marked with a fixed note), and check them again: a group that got an application
  after it was decided is held back.
- One press works for at most 45 seconds (the proxy cuts web requests at about 100 s) and always handles at least one group; what is left stays listed — press again.
- The site cache is cleared once after a bulk apply (not once per group). The first applied change gets the address check; the rest can
  be checked under SEO → Changes or with `automation:seo changes check ID`.
- Audit log: every group decision/approval/change as before, plus one summary entry per press (`seo.duplicates_bulk_decided|approved|applied`).
- Command line: `automation:seo bulk` prints the three lists (read-only). Deciding, approving and applying are admin-only.

## Numbers (live data, 30 Nov; staging copies give the same picture)
| | Same-address groups | Safe | Hidden copies to unpublish | Left for a person |
|---|---|---|---|---|
| SFA | 525 | 520 (staging 520 of 524) | 597 | 4 (titles differ) |
| DA | 303 | 302 | 314 | 1 (only the hidden copy has dates) |
In 219 SFA / 165 DA groups a hidden copy is filed under another training area: it disappears from that area's list too (the kept course
stays in its own area). At 100 courses a day this takes about 6 days on SFA and 4 on DA (or raise the daily limit in Settings → SEO).

## Tests
`tests/AutoSeo/BulkDecisionsTest.php` (6 tests): the three steps end to end (only safe groups, nothing changes on the site before
apply, hidden copies unpublished, no rules, cache cleared once, one change undone alone); the fingerprint refuses a changed list;
later steps re-check and ignore hand-made decisions; the daily limit leaves the rest waiting; apply switched off changes nothing;
the time budget leaves the rest listed. `ChangeService::applyGroup` gained `$refresh` (default unchanged), plus `refreshSite()` and `roomToday()`.

## Staging trial (1 Dec 2026, SFA, through the admin as user #4)
- Page opens in 0.2 s: 520 safe groups, 597 hidden copies, 4 left (titles differ).
- Decide: 520 groups in 17 s; approve: 520 in 18 s; no course changed by either.
- Apply: 81 groups (exactly the 98 courses left of today's limit) in 34 s, including the in-request address check, which times out on
  the single-threaded staging server (known since S4; the same check from the command line: OK). 439 wait for the next day.
  No redirect rules created. All-courses count 29,813 → 29,715 (−98); area counts match the published courses; the address of the first
  group opens the kept course.
- All 81 changes undone from the command line (81 of 81): courses published again, count back to 29,813.
- DA staging preview: 302 safe groups, 314 hidden copies, 1 left (only the hidden copy has dates).

## Going live (needs approval)
New release of the module (no database changes, no site patch), `php-fpm8.5 -t` + reload. Then, as user #4: decide, approve, and apply
day by day (or raise the daily limit first). Watch SEO → Changes and the nightly technical check.

## Go-live — 30 Nov 2026 (times UTC)
| Time | Step |
|---|---|
| 22:38–22:48 | Full suite: 191 of 192 OK; the one failure was the new time-budget test (with no time left the first group could still slip through). Made deliberate — every press handles at least one group — and the test fixed; bulk + S4 tests 11/11 OK. Commit 326e8c1, tag `release-2026-12-01b`. |
| 22:49 | Backup `/root/automation-backups/bulk-golive-202611302249/` (seo_dup_groups, seo_change_requests, seo_change_versions, seo_redirects of both sites). `current` → `2026-12-01b`, `php-fpm8.5 -t`, reload. Health OK on both sites. |
| 22:50 | Live preview: **SFA 521 safe groups (598 hidden copies), 4 left (titles differ); DA 302 safe (314), 1 left (only the hidden copy has dates).** Room today 100 on both. Bulk, Duplicates, Changes and SEO pages 200 for user #4; bulk page 302 to the login otherwise; no new errors; no course changed (0 unpublished on both). |

**Rollback:** `rollback.sh` in the backup folder (points `current` back to 2026-11-30d and reloads PHP). Changes already applied with the tool are ordinary S4 changes: undo them under SEO → Changes.
