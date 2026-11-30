# Phase Two — milestone S2: technical monitor (AUTO_SEO_GEO)

**Status:** built and tested on the isolated staging copies on 30 Nov 2026. **Not on live.** Branch `phase-two-s1-foundation` (S1 + S2).

## What S2 adds
| Part | Detail |
|---|---|
| Nightly technical check | `CrawlService`. It refreshes the URL list (S1) if older than 6 h, then loads every main page, training area and news page, plus N course pages (default 200, least recently checked first, so all courses rotate). It checks each page, then the unknown internal link targets (default 300), then site-wide checks. Runs in resumable ~40 s steps (one worker job per step, each queuing the next); `automation:seo crawl` runs it to the end in one process. |
| Page parser | `PageParser` (DOM): lang, title, canonical(s), robots meta, description(s), H1s, hreflang, JSON-LD types and broken blocks, og:url, internal links, external count, images without alt. |
| Rules | `PageRules`: 36 deterministic rules (no AI), each with severity P0–P3, a plain label and what to do. They cover status (5xx, 404, other, fetch failure), redirects, noindex, canonical (missing, several, www/other host, other page), invalid `lang`, title and description, H1, broken JSON-LD, Course page without Course markup, hreflang, og:url host, slow first byte, internal links (broken, redirecting, www), sitemap (unreadable, missing, extra and duplicate URLs), robots.txt (unreadable, blocks all, no sitemap line), www not redirected, duplicate titles, and crawler server errors. |
| Issues | `IssueStore`: one row per problem. Seen again → count + 1. Not seen when its page or scope is rechecked → closed. Comes back → reopened. People can **Ignore** (it stays ignored) or put it back; both are audited. |
| Snapshots | Stored **only when something on the page changed** (status, canonical, title, description hash, H1, markup types, link counts, …). |
| Alerts | After each check, one e-mail listing new **P0** problems (to `notify.recipients`, at most one per hour, as for AUTO_COURSE). |
| Crawler statistics | `AccessLogAggregator`: yesterday's Apache log → hits per day × crawler × status class × URL type (no IPs, user agents or URLs stored). Re-running a day replaces it. Opens `bot_errors` when Googlebot, Bingbot or OAI-SearchBot get > 5% server errors. |
| Admin | SEO → **Overview** (open issues by severity, check status, Check now, URL list), **Issues** (by rule → pages with evidence, Ignore / Put back; Open / Ignored / Fixed), **Crawlers** (14 days per crawler with redirect and error share, and where crawlers went on the latest day). |
| CLI | `automation:seo crawl [--scheduled]`, `automation:seo logs [--file F] [--day D]`, `automation:seo issues [rule]` (and the S1 commands). |
| Settings (Settings → SEO) | Nightly check on/off; courses per night (0–5000, default 200); pause between requests (500–10000 ms, default 1000); link targets per run (0–2000, default 300). `.env`: `automation.seoAccessLog` (trusted config). |
| Database | Migration `2026-12-02-090000_ExtendAutoSeoForMonitor`: adds `last_crawled_at`, `last_status`, `last_snapshot_id` to `seo_urls` and `state` to `seo_crawl_runs` (module tables only). The S1 tables are now in use. |

## Safety and load
- **Read-only towards the website.**
  - GET requests only, one at a time, with a pause (default 1 s; 0.5 s on staging) and an honest user agent (`DatacrestSEO/1.0`).
  - It does not pretend to be Googlebot.
  - Redirects are followed only on the brand's own hosts (at most 5).
  - Bodies are capped at 3 MB and requests time out after 30 s.
- **Not checked:** application forms (`/applyonline`, `/applycourse`, `/xx/apply`), `/analytics/`, `/admin` and files. They are not SEO pages, and loading the per-date application links would waste the link budget on noindex forms.
- **Default nightly load:**
  - about 280 pages plus up to 300 link targets plus 3 site requests;
  - about 600 requests at 1 per second, about 10 minutes;
  - all courses covered in about 5 months on SFA and about 9 months on DA at 200 per night (the number can be raised).
- **Worker-friendly:** each step lasts about 40 s inside the 55 s worker run, so a check never blocks course jobs for long and never outlives its lease.
- **No AI, no external services, no personal data.** Log statistics keep counts only.

## Test results
**Automated:** 12 tests in `tests/AutoSeo/MonitorTest.php`, all with a scripted website and no network, covering:
- the parser and rules (including the audit's `lang="en-default"`, www canonical and noindex cases);
- robots.txt parsing and the issue lifecycle;
- a crawl that finds a 500, a `/default/…` 404 link (P0), a country-prefixed redirect link and a www link, sends one alert, then closes it all when fixed with only the changed pages re-stored;
- a crawl in one-unit steps;
- site checks on the real domain (robots blocks all, www not redirected, missing sitemap URLs);
- an unreadable sitemap;
- the job chaining its steps;
- log statistics (filtered by day, replaced on re-run, bot_errors opened and closed);
- the skipped link types.

Full suite: see the commit (S1 suite alone: 162 tests OK).

**Staging, SFA (copy of 26 Nov):**
- 137 pages and 438 requests in 5 minutes. No P0/P1. Found 60 course pages without Course markup (that staging copy predates the 28 Nov fix), duplicate sitemap entries, and 17 area pages sharing the title "Kenya - Skills for Africa".
- Second run: the next 60 courses (120 different courses after two runs); only the 60 new pages stored a snapshot.
- Admin pages render; Ignore and Check now work and are audited.

**Staging, DA (copy of 26 Nov):**
- 138 pages. It found the audit's P0 faults **on its own**: `/default/`, `/default/about-us` and `/default/contact-us` linked from every course page (404s); `lang="en-default"` on every course page checked; 4,392 courses missing from the sitemap.

**Crawler statistics** (a temporary copy of the live SFA log of 29 Nov; the copy was deleted):
- 855,613 lines in 6.3 s, 283,368 crawler requests.
- Claude-SearchBot 129k, OAI-SearchBot 83k, Bingbot 25k, Applebot 17k, Googlebot 12k.
- 89% of OAI-SearchBot's and 84% of Bingbot's requests still went to old country-prefixed URLs that redirect. The site stopped linking to them on 28 Nov, so this should fall; the Crawlers page now tracks it.

## Going live (needs separate approval; with S1)
1. Release and switch `current`. Then on each site run `automation:install` (S1 tables + S2 columns), grant `auto_seo_geo.view` / `.manage`, and run `automation:module enable AUTO_SEO_GEO`.
2. Run the first check by hand: `automation:seo crawl` (about 10 min per site).
3. Cron (www-data), off-peak (EAT):
   - `30 1 * * *` → `automation:seo crawl --scheduled` (DA at `45 2`);
   - plus switching on the setting.
4. **Crawler statistics need read access to the access logs** (now `root:adm 640`). Options:
   - add `www-data` to the `adm` group (it can then read all Apache and system logs in that group);
   - or a narrower ACL on the two site log files, kept across rotation by a logrotate `create` / `postrotate` rule.
   
   Then set `automation.seoAccessLog` in each `.env` and add a cron line `automation:seo logs` at 00:20.
5. Alert recipients (`notify.recipients`) are still empty on both sites: SEO alerts need them too.
6. Optional: an "SEO" item in the site admin menu.

**Rollback:** `automation:module disable AUTO_SEO_GEO` stops everything. `automation:uninstall --steps 2 --yes` removes the S2 columns and the S1 tables, and touches nothing else.
