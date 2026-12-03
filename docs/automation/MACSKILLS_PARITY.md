# Macskills parity with SFA (owner request, 3 Dec 2026)

> "Check everything in SFA and duplicate it in both Macskills .org and .com. All rules in Course generation and
> SEO/GEO should be added to both sites. … Every aspect … updated/added or done with SFA should be replicated in
> Macskills."

This page is the hand-over from the SFA server to the Macskills server. Everything the Macskills session needs is in this
repo (code, docs, site-patch tools). Nothing on the SFA server has to be copied by hand. Macskills runs the same
release line, so a feature reaches Macskills by moving its release to the SFA one, plus the settings and site patches
below.

**State on 3 Dec 2026**
- SFA live: `release-2026-12-03b` (6eadfdb). `main` = 8808e63 (that release + its go-live log).
- Macskills live .org + .com: `release-2026-11-30d-msk2` (95aedd2), 40 commits behind, with 2 new migrations missing.

The work splits into three layers.

---

## Layer 1: engine release (code)

Move Macskills from msk2 to **`release-2026-12-03b`** or later. It already contains the Macskills adapters (schedulers
`comcentres`/`nairobiweekly`, `tools/macskills/*`) because `macskills-adapters` was merged into `main` on 1 Dec. Run it
on staging first, using the usual pattern: new frozen worktree, `automation:install`, health check, then the suite on
PHP 8.4.

What it adds (each item has its own doc in this folder):

| Area | Feature | Doc |
|---|---|---|
| Course generation | Title list: staff-chosen titles, up to 1,000; duplicates shown apart; fix / check again / bulk actions / search and sort | `TITLE_LIST_AND_CONTENT_RULES.md`, `TITLE_LIST_DUPLICATES.md` |
| Course generation | Content checks: days not mentioned in the intro, avoid words, exact counts stated in the prompt | `TITLE_LIST_AND_CONTENT_RULES.md` |
| Course generation | Prompt generate.v6: 110–120 words per intro paragraph | (commit 6a336a0) |
| Course generation | Publish as generated (`auto_course.publishing.as_is`): no AI revisions and no review; only safety checks and specialist topics hold a course | `PUBLISH_AS_GENERATED.md` |
| Course generation | Rectify + **Edit with AI** for courses already on the website (applied only when checks pass, undoable) | `RECTIFY_AND_AI_EDIT.md` |
| Course generation | Training-area lists come from the site's active areas | `AREA_LIST_FIX.md` |
| Admin | Whole title in Word file names, Select2 dropdowns, shared page bar on every list | `ADMIN_UX_SELECT2_PAGINATION.md` |
| Admin | Settings page shows every house-style rule, the avoid words and the title-list switch | `phase-two/S8_HARDENING.md` |
| SEO/GEO module | **AUTO_SEO_GEO**: S1 inventory, S2 nightly technical crawl + crawler log stats, S7 duplicate-course workbench, S4 change management (merge/unpublish with 301/410 and undo), bulk duplicate decisions, S8 hardening | `phase-two/S1_FOUNDATION.md`, `S2_TECHNICAL_MONITOR.md`, `S7_CATALOGUE_TOOLS.md`, `S4_CHANGE_MANAGEMENT.md`, `BULK_DUPLICATE_DECISIONS.md`, `S8_HARDENING.md` |
| CLI | `publish --recheck` wording; `apply_a2.php` fails loudly | (msk3/msk4) |

**Engine notes for Macskills**
- New migrations: `2026-12-05-090000_CreateAutoCourseTitleList`, `2026-12-06-090000_CreateAutoCourseLiveEdits`, plus all
  the AUTO_SEO_GEO ones from S1/S2/S4/S7 if `automation:install` hasn't added them yet. Install with `automation:install`.
  **Never `spark migrate:rollback`.**
- **Edit with AI writes to the site's `courses` table** (that's what it's for). Check on staging that the Macskills
  `courses` columns it writes exist and that `CourseModel::$allowedFields` permits them. The .com model lacked
  `feeKshs`/`feeUsd` until 1 Dec, so other fields may be missing too.
- S2 crawler stats need read access to each site's Apache access log for www-data (ACL, re-applied in the logrotate
  postrotate) and `automation.seoAccessLog` in `.env`.
- After every release switch, reload FPM, or make sure OPcache revalidates (Macskills uses the defaults, so it does).

---

## Layer 2: settings (per site, in `automation_settings`)

SFA live values on 3 Dec. They are copied here so the Macskills session can compare without reaching the SFA DB.

| Key | SFA live | Macskills today | Copy? |
|---|---|---|---|
| `ai.models` | default gpt-4o-mini; **generate + revise gpt-4o** | gpt-4o-mini for all | **Owner decision** (gpt-4o costs ~16× per token) |
| `ai.budget.daily_usd` / `monthly_usd` | 4 / 100 | 1 / 5 | **Owner decision** (gpt-4o needs more than $5/month) |
| `ai.prices` | gpt-4o 2.5/10, gpt-4o-mini 0.15/0.6, embedding-3-small 0.02 | SFA prices (pilot) | Copy (add gpt-4o if missing) |
| `auto_course.content.style` | intro 2 paragraphs, 170–230 words; audience 11; objectives 12; modules 5 days→10, 10 days→18; 5 topics per module | intro_heading=false + defaults | Copy the numbers, **keep `intro_heading=false`** (required on Macskills) |
| `auto_course.brand.writing_guidelines` | SEO-friendly key phrase in the first sentence; searchable wording without stuffing; 2 intro paragraphs of 90–110 words; no duration or number of days in the intro; **never mention Kenya**; keep the title exactly | MSO: "<Topic> Training Course" title rule | Merge: SFA rules + the MSO title rule; the Kenya rule is an **owner decision** |
| `auto_course.content.avoid_words` | `["Kenya"]` | — | **Owner decision** (both Macskills sites sell Nairobi dates) |
| `auto_course.publishing.as_is` | true (no AI revisions, no review) | false (review) | **Owner decision** |
| `auto_course.publishing.enabled` | true | true (both) | Already done |
| `auto_course.embeddings` | true | ? | Copy (costs very little) |
| `auto_course.limits.generations_per_day` | 200 | default | Copy, but the budget is the real limit |
| `auto_course.title_list.enabled` | (default) | — | Copy SFA |
| `auto_seo_geo.enabled`, `.crawl.schedule`, `.duplicates.schedule` | true | off | Copy after Layer 1 (+ cron lines) |
| `auto_seo_geo.changes.enabled` | true, user #4 only | off | **Owner decision**: it unpublishes courses; needs the Layer 3 S4 site patch first |

Permissions: on SFA, user #4 has `auto_course.*` and `auto_seo_geo.*`. On Macskills, use user 779 (.org) and user 4
(.com) unless the owner names others.

---

## Layer 3: site code (SEO/GEO fixes made directly in the SFA/DA site code)

These are **not** in the engine. They were edits to the SFA and DA CodeIgniter sites, each with a backup and rollback
on the SFA server. The Macskills sites are a sister codebase and may already have some of them. A 18 Nov check found
that Macskills already had the `en` + `x-default` = canonical hreflang pattern. So each item is **check first**, and
patch only if it's missing. Two of them have a reusable script in this repo; the rest are described well enough here to
redo by hand.

| # | Fix on SFA/DA | How to check on Macskills | Tool |
|---|---|---|---|
| 1 | Canonical + og:url from the root path (no country prefix, lowercase, `?page` kept) on every page; home canonical = `/` | view-source of home, an area page and a course page, with and without `/ke/` | by hand (SFA `partials/head_meta.php`) |
| 2 | hreflang `en` + `x-default` = canonical | same pages | by hand (likely present already) |
| 3 | `ValidCountryPrefix` filter on the `{locale}` route group, so unknown 2-letter prefixes return 404 (no soft-404s) | `/zz/`, `/abc` → 404? | by hand (SFA `Filters/ValidCountryPrefix.php`, `BaseController::COUNTRIES`) |
| 4 | www → apex 301 (path and query kept), scoped to the live hosts | `curl -I https://www.<host>/x?y=1` | `.htaccess` rule |
| 5 | Bots get a 301 from `/{cc}/course/<slug>` to `/course/<slug>`, not a 403 | curl with a Googlebot UA | `.htaccess` rule |
| 6 | Listing and home links point at `/course/<slug>` directly (no `/{cc}/course` redirects) | count `/{cc}/course/` links on home and all-courses | by hand (5 SFA views) |
| 7 | Sitemap **index**: `/sitemap.xml` → `sitemap-pages.xml` + `sitemap-courses-N.xml` (10k each, one URL per slug, real lastmod) | does `/sitemap.xml` list every course? count against the DB | by hand (SFA `Sitemap.php` + 2 routes; deploy Routes first, wait 60 s, then the controller) |
| 8 | robots.txt: no Crawl-delay for `*`, `/analytics/` disallowed, SEO bots keep Crawl-delay 10, sitemap line | `/robots.txt` | copy and adapt |
| 9 | Course JSON-LD (`Course`) + `FAQPage`, shared helper `seo_schema_helper.php` | Rich Results test / view-source | by hand (SFA `app/Helpers/seo_schema_helper.php`) |
| 10 | Breadcrumbs + BreadcrumbList; meta description ≤ 160 characters with no "…" (`CourseMetaWriter::fit`) | course page source | by hand |
| 11 | FAQ cache: an empty FAQ list is cached 10 minutes (was 24 h); `forgetCache()` on FAQ save, edit, delete or hide | admin FAQ edit then page | by hand (`Home::viewCourse`, `CourseFaqModel`) |
| 12 | P2: home links `/ke/` → `/ke`; area pages without an alias get a title from the area name | page titles of areas | `tools/site-patches/p2_home_links_titles.py` (SFA/DA anchors; adapt or redo by hand) |
| 13 | **S4 "published only"**: course page, lists, counts, search, llms.txt, sitemap and date top-ups respect `courses.status` | needed before `auto_seo_geo.changes.enabled` | `tools/site-patches/s4_published_only.py` (SFA/DA anchors; add a Macskills variant, `--check` first) |
| 14 | GA4 events (`site-events.js`: generate_lead, trainer_application, click events; no PII) | check the head and the JS | copy and adapt; GA4 IDs are an owner decision |
| 15 | Page-cache keys include the host (www copies never poison apex) | — | check how the Macskills caches are keyed |

Every live site patch follows the usual order: backup, staging patch, before/after page comparison (status + size + hash
on about 20–40 pages), then the owner's OK, the live patch, a lint + FPM reload, clearing the page caches, and the
same comparison on live.

---

## Order

1. **Read-only gap audit on Macskills**: Layer 1 diff (already known: msk2 → 03b), Layer 2 current settings, and
   Layer 3 items 1–15 checked on both live sites. Output: a yes/no/partial table.
2. **Staging**: release 03b on both staging sites, install, suite (PHP 8.4), settings, AUTO_SEO_GEO first crawl, Edit
   with AI tried on one staging course, title list tried, missing Layer 3 patches applied with page comparisons.
3. **Owner decisions** (Layer 2 table) + go-live OK.
4. **Live**: .org then .com (or both, as the owner says): release, install, settings, cron lines for AUTO_SEO_GEO
   (crawl, logs, duplicates), site patches, checks. One root action at a time.

## Owner decisions needed
1. Models and budget: keep gpt-4o-mini at $1/$5, or match SFA (gpt-4o for writing, with a larger budget)?
2. "Never mention Kenya" / avoid word "Kenya": SFA sells across Africa; both Macskills sites sell Nairobi dates.
3. Publish as generated (no review), as on SFA, or keep the review step?
4. AUTO_SEO_GEO change applying (unpublish/merge duplicates): on, user-limited as on SFA, or monitor only?
5. GA4: do the Macskills sites have their own GA4 property IDs?
