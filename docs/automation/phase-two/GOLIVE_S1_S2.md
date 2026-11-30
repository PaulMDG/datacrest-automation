# AUTO_SEO_GEO S1 + S2 go-live — 30 Nov 2026 (both sites)

Times UTC. Approved by the owner ("Yes, push to live").

| Time | Step |
|---|---|
| 10:32 | Pre-change backup: automation tables + `migrations` of both DBs, www-data crontab, previous `current` → `/root/automation-backups/seo-golive-202611301032/`. (The nightly full backup had completed at 02:03.) |
| 10:33 | Release `2026-11-30` (tag `release-2026-11-30`, commit 52b4dc4) switched in as `current`. |
| 10:33 | `automation:install` on SFA and DA: 7 module migrations, 24 automation tables; AUTO_SEO_GEO registered (disabled). |
| 10:34 | User #4 granted `auto_seo_geo.*` on both sites; `automation:module enable AUTO_SEO_GEO`; first URL inventory. **SFA 29,288 URLs, DA 55,271: every published course, area and news page is in the sitemap, with no extras and no duplicates** (confirms the 28 Nov sitemap fix). |
| 10:34 | First full check started on both sites. |
| 10:40 | Cron: nightly check SFA `30 22 * * *` (01:30 EAT), DA `45 23 * * *` (02:45 EAT), with flock; setting `auto_seo_geo.crawl.schedule` on. |
| 10:45 | **PHP 8.5 FPM graceful reload.** The new routes were not live on the web: FPM (running since 27 Nov) kept compiled module files under the `…/current/…` paths. The worker and cron always load the current release; **web requests were most likely still on release 2026-11-27d** until this reload. After the reload: home, course pages and automation pages are OK on both sites. **From now on, every module release that changes web-facing code needs `systemctl reload php8.5-fpm`.** |
| 10:50 | First checks finished: SFA 277 pages and 579 requests, DA 278 pages and 580 requests, about 10 minutes each. |
| 11:00 | Release `2026-11-30b` (two fixes from the first run, see below) switched in; second check on both sites: **0 P0/P1 on both**; both false P0s closed; the next 200 courses checked (rotation), main pages unchanged (no new snapshots). No new errors in the site or PHP logs. |

## Findings of the first live check
| Site | Issue | Verdict |
|---|---|---|
| Both | P0 link to `/cdn-cgi/l/email-protection` (404) | **False alarm.** It is Cloudflare's e-mail obfuscation. `/cdn-cgi/` links are now skipped (release b). |
| DA | P0 link to an area's `?page=2` | **False alarm.** It got a 503 at 10:45:33, the moment of the FPM reload; it loads now. Server errors and connection failures are now retried once after 2 s (release b). |
| Both | P2: about 276 (SFA) / 70 (DA) pages link to `/ke/`, which redirects (to `/ke`) | Real. A menu or country link; low priority. |
| SFA | P2: 17 pages share the title "Kenya - Skills for Africa" (gallery, several area pages) | Real; worth fixing in the templates. |
| Both | P3: long titles (221 SFA / 264 DA of the pages checked) | Real, minor. |

There were no P0/P1 page problems (status, canonical, noindex, lang, structured data) on any page checked on either site.

## Not done (needs owner decision)
- **Crawler statistics:** www-data cannot read the access logs (`root:adm 640`). Choose between adding www-data to `adm`, or an ACL on the two site logs. Then set `automation.seoAccessLog` and add the `automation:seo logs` cron line.
- **Alert recipients:** `notify.recipients` is empty on both sites, so P0 alerts only show in the admin.
- **Optional:** an "SEO" item in the site admin menu. The SEO tab is already in the AI courses pages, and the address is `/admin/automation/seo`.

## Rollback
`/root/automation-backups/seo-golive-202611301032/rollback.sh`:
- turns the module off;
- restores the crontab;
- points `current` back to 2026-11-28;
- with `--tables`, also removes the SEO tables and columns.

Then run `systemctl reload php8.5-fpm`.

## Crawler statistics switched on (30 Nov 2026, owner chose the narrow access rule)
- **Package:** installed Ubuntu's `acl` package (setfacl).
- **Access:** `www-data` may read **only** `/var/log/apache2/skillsforafrica_access.log` and `dataafrique_ssl_access.log` (plus their rotated copies), using `setfacl -m u:www-data:r`. Other logs stay unreadable to it (checked with n8n's log).
- **Rotation:** `/etc/logrotate.d/apache2` postrotate re-applies the rule to the new files every night, so yesterday's `.1` file is always readable. The original config is backed up in `/root/automation-backups/seo-golive-202611301032/logrotate-apache2.before`.
- **.env:** `automation.seoAccessLog` added on both sites (backups `env-*.before` in the same folder).
- **Cron:** `automation:seo logs` at 00:20 (SFA) and 00:25 (DA) UTC, after the 00:00 rotation.
- **Data:** 29 Nov loaded, and 23–28 Nov backfilled from the compressed logs. SFA reads 855k lines in 6 s; DA reads 1.86M lines.

**First week, SFA:**
- Googlebot's share on `/analytics/` fell from 43–49% a day to **0%** on 29 Nov (robots.txt change of 28 Nov).
- Bingbot went from about 12k to **25k** requests a day after the Crawl-delay was removed.
- OAI-SearchBot went from 15–30k to **83k**.
- The redirect share rose on 29 Nov (Googlebot 56%, Bing and OpenAI 89%) as crawlers recheck old country-prefixed and www addresses. Watch this fall on the Crawlers page.

**Undo:**
1. `setfacl -x u:www-data` on the files.
2. Restore `logrotate-apache2.before`.
3. Remove the two cron lines and the `.env` keys.
