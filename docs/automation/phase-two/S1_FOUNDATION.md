# Phase Two — milestone S1: AUTO_SEO_GEO foundation

**Status:** built and tested on the isolated staging copies (127.0.0.1:8096 SFA, :8097 DA) on 30 Nov 2026. **Not on live.**
Branch `phase-two-s1-foundation`.

## What S1 adds
| Part | Detail |
|---|---|
| Module | `AUTO_SEO_GEO` v0.1.0 in the existing package, namespace `Modules\AutoSeo`. Registered by `automation:install`; **off for the brand until enabled**. Same gate, queue, worker, audit log and settings as AUTO_COURSE. |
| Permissions | `auto_seo_geo.view` (see the SEO pages), `auto_seo_geo.manage` (Refresh now), `auto_seo_geo.*`. AUTO_COURSE rights do **not** include SEO. |
| Settings | `auto_seo_geo.enabled`, `auto_seo_geo.paused` (pause switch on the Settings page), `auto_seo_geo.inventory.schedule` (nightly refresh, Settings → SEO, default off). |
| Tables | Migration `2026-12-01-090000_CreateAutoSeoFoundation`: `seo_urls`, `seo_crawl_runs` (used now), `seo_page_snapshots`, `seo_issues`, `seo_crawler_daily` (empty until S2). New tables only. Removed with `automation:uninstall --steps 1 --yes`. |
| URL inventory | `UrlInventory` + `SitemapReader`. Reads the site's own `/sitemap.xml` (index or single file) over HTTP, and the published course slugs, active areas and published news from the site tables (read-only). Upserts one row per path with `in_db` / `in_sitemap`; URLs in neither source become `gone` (and come back if they reappear, keeping their first-seen date). |
| Job | `auto_seo_geo.inventory` (the Refresh button queues it; the existing worker runs it). |
| CLI | `automation:seo` (status) · `automation:seo inventory [--dry-run] [--scheduled]` · `automation:seo examples db_only|sitemap_only|gone` |
| Admin | `/admin/automation/seo`: URLs by type and source, examples of each gap, recent refreshes, Refresh now. An "SEO" tab on the AI courses pages when the user may see it. |
| Health | `automation:health` lists AUTO_SEO_GEO; the table check now expects 24 tables. |

## Safety
- **Read-only towards the website:** the site's tables are only read, and the sitemap is fetched like any visitor fetches it (one file at a time, 0.3 s apart, 60 s timeout, at most 60 files, no redirects followed).
- **A partial sitemap never counts.** If any sitemap file cannot be read or parsed, the run is marked failed and no URL rows change, so thousands of URLs are never wrongly shown as "missing from the sitemap".
- **One run per brand at a time** (MySQL named lock). A second job retries 10 minutes later.
- **No AI, no external services, no personal data.**
- **Gating:** paused or off means no runs (CLI, job and button), while the pages stay readable when paused. Off returns 404, a missing permission 403, and a POST while paused 409. The site's staff login and CSRF filters still apply.

## Test results
**Automated:** 8 new tests in `tests/AutoSeo/SeoFoundationTest.php`, all with a mocked network, covering:
- registration, gating and permissions;
- path classification;
- index and single-file sitemaps, duplicates, other hosts and the null-lastmod case;
- gone and back again;
- unreadable or invalid sitemaps;
- dry run;
- the lock;
- the job only running when the module is on.

`MigrationTest` was updated: 6 module migrations, and the newest step removes only the SEO tables.

**Staging, SFA (127.0.0.1:8096):**
- Install registered AUTO_SEO_GEO as disabled.
- Dry run: 29,288 URLs; the old single-file sitemap lists 602 URLs twice (as the audit found).
- Real run: 8 s. A second run found 0 new and 0 gone.
- The page renders; Refresh now queued job #12 and the worker ran it (run #3, trigger `job`).
- A POST without a CSRF token was rejected, and no job was created.
- Staff without the permission got 403; logged out was sent to the login page.
- Paused: the page shows the notice, a POST got 409, and the CLI refused.
- Module off: 404, and the SEO tab is hidden.

**Staging, DA (127.0.0.1:8097):**
- 49,457 URLs in 16 s.
- It shows **4,392 published courses missing from the sitemap**: this staging copy still has the old 45,000 cut-off (fixed on live on 28 Nov as DA-P0-3). This is the kind of fault S1 makes visible.
- A user with view permission only does not get the Refresh button.

## Going live (needs separate approval)
1. Deploy a release that includes this branch to `/opt/datacrest-automation/releases/…` and switch `current`, as in Phase One.
2. Run `php spark automation:install` on each site. This adds 5 tables and registers the module as disabled.
3. Grant permissions, then `automation:module enable AUTO_SEO_GEO`, then run `automation:seo inventory` once.
4. Optional: a nightly cron line `automation:seo inventory --scheduled` (for example 02:40 EAT, after the backups), plus switching on the setting.
5. Optional: an "SEO" item in the site admin menu (`templates/admin-header.php`) for users with `auto_seo_geo.view`.

**Rollback:** disable the module, or `automation:uninstall --steps 1 --yes` (drops the 5 SEO tables only), then switch `current` back.
