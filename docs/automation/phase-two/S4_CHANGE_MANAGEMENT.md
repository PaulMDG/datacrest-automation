# Phase Two — milestone S4: change management (AUTO_SEO_GEO)

**Status:** built and tested on the isolated staging copies (127.0.0.1:8096 SFA, :8097 DA) on 30 Nov 2026; full suite 186 tests OK. **LIVE on both sites since 30 Nov 2026 19:37 UTC** (applying switched off until the owner names approvers). Branch `phase-two-s4-changes`.

S4 turns an **approved** duplicate-course decision (S7) into a change on the website, keeps a version of every step and undoes it with one click.
Measuring the effect 28 and 56 days later needs Search Console (S3) and is not part of this build.

## What S4 does
| Decision (S7) | Applied as |
|---|---|
| **Merge** (keep one) | The other courses are **unpublished** (`courses.status` 1 → 0) and each of their addresses **301-redirects** to the kept course (country prefix kept: `/ke/course/a` → `/ke/course/b`). |
| **Keep one, unpublish the others** | The other courses are unpublished and their addresses answer **410 Gone** (the site's “page not found” page, `noindex`). |
| Same-address groups | The courses share one address, so no rule is needed: after the change the address opens the kept course, even when that is a newer one. |
| Keep all / not a duplicate / retitle | Nothing to apply. Retitling stays in the course editor (S5 will propose titles). |

Nothing is ever deleted. Only `courses.status` changes; title, text, dates, fees, venues and applications stay as they are, and stay attached to the course.

## Safety rules (checked again at the moment of applying)
- Only an **approved** decision, applied by someone with `auto_seo_geo.approve`; the module must not be paused; the setting **“Allow approvers to apply…”** (`auto_seo_geo.changes.enabled`) must be on. It is **off by default**.
- Every course in the group still exists, is still published and still has the address it had when the search found it. Otherwise: “run the duplicate search again”.
- The kept course must open at its own address afterwards (no older published course sharing its slug).
- **No redirect chains:** a course whose address already receives redirects from an earlier change is not redirected again; an address with an active rule is not given a second one.
- **Daily limit:** at most 100 courses unpublished a day per site (Settings → SEO, 1–500).
- **Cool-down:** a course changed by an applied change is not changed again within 28 days (0–90; undone changes do not count).
- **Preview:** the group page lists exactly what will happen (keep / unpublish / 301 / 410) and warns about upcoming dates and applications of the courses being unpublished.
- **All or nothing:** one database transaction; the group row is locked so two approvers cannot apply it twice.
- **Address check:** right after applying, each address is requested (301 to the right place, 410, and the kept course 200); the result is shown on the change and can be re-run (“Check the addresses now”, or `automation:seo changes check ID`).
- **Undo** republishes the courses and removes the rules — only if nobody changed them since (otherwise nothing is undone and the page says why). Undo works even when applying is switched off or the module is paused.
- The module cannot be uninstalled while changes are applied (the S4 migration refuses; undo them first), so courses are never left unpublished without their redirect.

## Records
| Table (new) | Holds |
|---|---|
| `seo_change_requests` | One row per applied change set: source (duplicate group), who approved, who applied and when, undo (who, when, why), last address check |
| `seo_change_versions` | One row per step with the **before** and **after** values (course status, or the rule) and whether it was undone |
| `seo_redirects` | The address rules (301 to a slug, or 410). Only one active rule per address; removed rules are kept for the history |

Audit log: `seo.change_applied`, `seo.change_reverted`, and on the group `seo.duplicate_applied` / `seo.duplicate_reverted` (shown in the group's history).
The weekly duplicate search keeps applied groups as **applied** (they are no longer found because the duplicates are unpublished); after an undo they are **approved** again.

## Admin
- Duplicate courses → group page: **Apply to the website** panel (preview, warnings, problems, confirm button).
- SEO → **Changes**: every change with its status and last check; change page with each step's before and after, the address check, **Undo** (with reason) and **Check the addresses now**.
- The staff course list (`admin-allcourses`) marks unpublished courses.
- Command line: `automation:seo changes` (list), `automation:seo changes check ID`, `automation:seo changes undo ID [--note "why"]`. There is deliberately no command to apply: applying is an L3 approval in the admin.

## Site patch (one-time, both sites) — `tools/site-patches/s4_published_only.py`
Today every course on both sites has `status = 1`, and only the sitemap looked at the status. Unpublishing therefore needs the site to respect it. The patch (22 small edits in 9 files on SFA, 16 in 8 files on DA, each marked `S4-PUBLISHED`):
1. **Course page:** the oldest *published* course owns an address. When an address has no published course, the S4 rule is honoured (301 / 410); an unknown address stays 404. Old numeric links (`/course/123`) of an unpublished course go straight to where its address now leads.
2. **Public lists and counts only show published courses:** all-courses list, area pages, home page blocks and counts, quick search (same alphabetical order as before), inline search, city pages, llms.txt, navigation and footer area counts. The sitemap already did.
3. **Date top-ups** (SFA ScheduleKeeper, DA CourseScheduler) skip unpublished courses.
4. **Staff course list** shows every course and marks unpublished ones.

The script changes a file only if every edit matches exactly once (trailing spaces ignored) and skips files already patched, so it is safe to re-run; `--check` only reports. It matched the live code of both sites unchanged on 30 Nov.

**Proof that the patch alone changes nothing:** 18 SFA and 12 DA pages (home, all courses, search, areas, city pages, llms.txt, quick search, a course page with and without country prefix, the course sitemap, a 404) were fetched before and after the patch on staging: **identical** (status, size and content hash). After the staging changes were undone, the pages were identical again.

## Test results
**Automated:** 5 tests in `tests/AutoSeo/ChangesTest.php`:
- merge applied with versions (before/after), rules, group “applied”, only the status column touched, cache cleared once, audit; the site's rule lookup (`SiteRules`) sees the rule; applying twice and re-deciding refused; undo restores everything; re-apply after undo works;
- same-address group keeping the newer course: no rule needed;
- refusals change nothing: not approved, switched off, course changed since the search, daily limit, redirect chain, non-applicable decision;
- undo refused (all or nothing) when someone republished a course by hand; uninstall refused while changes are applied;
- the duplicate search keeps applied groups; the address check (301 to the right place, wrong answer flagged, kept course 200).

`MigrationTest` updated (9 module migrations; the newest step removes only the S4 tables). `tests/_support/AutomationTestCase` clears applied changes left by a crashed test before re-installing.

**Staging (30 Nov):**
- **SFA, merge** (group 526: keep #13133, retire #2 “GIS for Natural Resource Management Seminar”): `/course/…-seminar` → 301 → the kept course, `/ke/course/…-seminar` → `/ke/course/…`, `/course/2` → straight to the kept course; #2 gone from the area list, search, quick search and sitemap; “unpublished” in the staff list; address check OK.
- **SFA, same address keeping the newer course** (group 1: keep #21948, retire #21897): the address now shows #21948's dates; no rule.
- **DA, keep one, unpublish the other** (group 305: keep #254, retire #255 “Advanced AML/CFT”): the address answers **410** with `noindex`; address check OK.
- **Undo** from the admin (SFA) and from the command line (DA): courses published again, rules removed, groups back to approved, pages identical to the baseline.
- Note: the address check run *inside* the admin request times out on staging because PHP's built-in test server handles one request at a time; from the command line it passes. Live runs Apache + PHP-FPM (many workers).

The isolated staging copies were first brought up to date with the live site code (they lacked the 28 Nov SEO fixes; backup `/root/automation-backups/s4-staging-202611301916/`).

## Going live (needs approval)
1. Backup (automation tables, crontab, the site files the patch touches on both sites). Release, `automation:install` on both sites (3 new tables), `systemctl reload php8.5-fpm`.
2. Site patch on both live sites (and the `new.*` staging sites and build copies), with the same before/after page comparison on live as on staging; `php-fpm8.5 -t` then reload.
3. Leave **“Allow approvers to apply…” off** until the owner names who approves; grant `auto_seo_geo.approve` to those people. Then switch it on.
4. Suggested start: a handful of same-address groups (no redirects needed), then merges, watching the Changes page and the nightly technical check.

## Go-live — 30 Nov 2026 (both sites, owner approved "Yes, push to live")
Times UTC.

| Time | Step |
|---|---|
| 19:33 | Backup → `/root/automation-backups/s4-golive-202611301933/`: www-data crontab, `migrations` + `seo_dup_groups` of both sites, the site files the patch touches (live SFA, live DA, new.skillsforafrica.org, new.data-afriqueconsultancy.org), the SFA package zip. Live page baseline: 23 SFA and 18 DA pages (real courses incl. a shared-address one, with and without `/ke/`), fetched twice: stable. |
| 19:36 | Full suite 186 tests OK; commit 98f827e, tag `release-2026-11-30d`, release switched in. `automation:install` on both sites: 9 module migrations, 29 tables (health OK). `systemctl reload php8.5-fpm`. Changes / Duplicate courses / group pages render (200) for an admin; 302 to the login otherwise. |
| 19:37 | Site patch `s4_published_only.py` on live SFA (9 files) and DA (8 files); lint OK; FPM reload. **All 23 SFA and 18 DA pages identical to the baseline** (status, size, content hash). No new errors in the site or PHP logs. Date top-ups dry-run: SFA `schedules:maintain` 264,120 course/location pairs checked, 0 to add; DA `courses:top-up-dates` 0 to add. |
| 19:40 | Same patch on new.skillsforafrica.org, new.data-afriqueconsultancy.org (PHP 8.5, pages OK) and both `upgrade/build` copies; the SFA package (`upgrade/package/skills` + zip) got the live versions of the 9 files (4 of them were already behind live). |

**Not switched on:** `auto_seo_geo.changes.enabled` is **off** on both sites, so no one can apply yet. Nothing on the websites has changed for visitors. To start: grant `auto_seo_geo.approve` to the named approvers, then `automation:setting set auto_seo_geo.changes.enabled true` (or Settings → SEO).

**Rollback:** `/root/automation-backups/s4-golive-202611301933/rollback.sh` warns if changes are still applied (undo them first), restores the patched site files on the four sites, points `current` back to 2026-11-30c and reloads PHP; `--tables` also drops the 3 S4 tables.

**30 Nov, after go-live:** owner decided “only user #4 for now”. `auto_seo_geo.changes.enabled` switched **on** on both sites; user #4 (holds `auto_seo_geo.*`) is the only person who can decide, approve, apply and undo. Still nothing applied.
