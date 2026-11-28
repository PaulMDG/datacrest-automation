# SEO/GEO opportunity register — 28 Nov 2026

**Evidence classes:**
- **V** (verified): seen today in an HTTP response, file, log or query.
- **I** (inferred): strongly suggested by evidence, not proven.
- **A** (needs access): cannot be checked without access we do not have.

**Severity:**
- **P0:** breaks crawling or users today.
- **P1:** large ranking or efficiency loss.
- **P2:** meaningful improvement.
- **P3:** hygiene.

**Effort:** S < ½ day · M 1–3 days · L > 3 days.

**Automation levels** (see PROPOSED_ARCHITECTURE §6):
- **L1:** safe to automate.
- **L2:** controlled, with validation and rollback.
- **L3:** an administrator must approve.

The evidence files are in `evidence/` (crawl summaries, log aggregates and the embedding scan, with no personal data).

## Fix first (P0)

> **Status 28 Nov 2026 15:04 EAT:** DA-P0-1, BOTH-P0-1 and DA-P0-2 are **fixed on live** (owner: "Yes, push to live"). The `/default/` links are gone (40 pages, 400 links checked per site, 0 broken); www returns 301 to the apex on both sites; the home canonical is apex; 358 DA and 650 SFA cached pages were cleared. Rollback: `/root/da-backups/p0-fixes-golive-*/rollback.sh`. **DA-P0-3 fixed on live 28 Nov 15:24 EAT**: `/sitemap.xml` is now an index of `sitemap-pages.xml` + `sitemap-courses-N.xml` (10k each). DA lists 55,193 courses (was 45,000), SFA 29,210 with 0 duplicates (BOTH-P1-3 sitemap part). Rollback `/root/da-backups/sitemap-golive-*/rollback.sh`.
| ID | Site | Finding | Evidence | Affected | Business impact | Recommended solution | Effort | Automatable | Approval |
|---|---|---|---|---|---|---|---|---|---|
| **DA-P0-1** | DA | **Every course page links to `/default/…` addresses that return 404.** About 170 links per page: menu, all 70 areas, contact, about, all courses. | **V**: on 150 of 150 sampled course pages, 25,730 `/default/` links; `/default/contact-us`, `/default/category/…` and `/default` all return 404. Root cause: `Home.php:1989` sets `$country = 'default'` for root course URLs and `da_nav.php` builds links from it. It most likely started on 16 Nov, when the Sprint 1 `ValidCountryPrefix` filter began returning 404 for unknown prefixes. | All 55,508 course pages (the canonical URLs Google crawls) | Visitors who land from search cannot navigate. Crawlers find no working internal links on course pages, and `/default/` is also disallowed in robots.txt. DA logs show 4,529 human requests for `/default/` yesterday. | Treat `default` as "no prefix" when building links (`da_cc()` → root links), then test every template on staging. Add a crawl check so this can never recur (L1 monitor). | S | Fix: no. Detection: yes | Yes (code change on live) |
| **BOTH-P0-1** | Both | **The whole site also answers on www and declares itself canonical there.** | **V**: `https://www.<site>/course/…` returns 200 with `rel=canonical` = the www URL, on both sites. `allowedHostnames` includes www, so `base_url()` follows the request host. | Every page, about 30k (SFA) and 55k (DA) duplicates | Two self-canonical copies of each site split signals. Google may index either; the sitemaps list only the apex. | 301 www → apex at Cloudflare (a redirect rule) or in the Apache vhost. Canonical always from the fixed `baseURL`. | S | Detection only | Yes (host policy) |
| **DA-P0-2** | DA | **The home page canonical, `og:url` and hreflang currently point to `https://www.data-afriqueconsultancy.org/`.** | **V**: 3 fetches, including a cache-busting one. The home HTML is cached for 1 hour under `home_da_v2_<cc>`, a key without the host, so whichever host renders first fills the cache for everyone. | DA home and country homes | The most important page tells Google to index the non-redirecting www host. It flips hourly. | Fixed by BOTH-P0-1, plus the host in the cache key or a canonical from config. | S | Detection: yes | Yes |
| **DA-P0-3** | DA | **The sitemap omits the 10,508 oldest courses.** | **V**: the sitemap has 45,000 course URLs while 55,508 are published. `Sitemap.php` has `orderBy courseID DESC ->limit(45000)`. | 10,508 courses (19%) | The oldest pages, usually the ones with links and history, lose sitemap discovery and lastmod signals. | A sitemap index with child sitemaps of ≤ 45k URLs, split by area or by ID range. | S | Generation: L1 | Yes (first rollout) |

## High value (P1)

> **Status 28 Nov 2026: LIVE on both sites since 18:43 UTC** (owner: "Yes, push to live"; rollback `/root/da-backups/p1-golive-*/rollback.sh`). Verified live: 0 country-prefixed course links, valid Course/FAQPage JSON-LD, robots.txt served (Cloudflare block + origin rules), DA `site-events.js` loaded, 40 pages and 400 links per site OK, no new errors. Originally staged as:
> - **BOTH-P1-1:** course listings (home, all courses, categories, SFA city pages, registration forms) now link `/course/{slug}`; 0 country-prefixed course links remain.
> - **SFA-P1-1 + BOTH-P1-2:** robots.txt disallows `/analytics/`; Crawl-delay is removed for search engines and kept only for SEO-tool bots.
> - **BOTH-P1-5:** Course + CourseInstance JSON-LD from database facts (next 10 dates, venue or online, USD fee, duration).
> - **DA-P1-2:** FAQPage JSON-LD on DA.
> - **BOTH-P1-6 (part):** DA loads `site-events.js` with confirmation markers; its GA4 ID comes from `.env` `ga4.measurementId`, still the shared ID until the owner creates DA's property.
> - **BOTH-P1-3/4:** staff decision lists in `reports/`.
> - **Not done:**
>   - IndexNow (would ping Bing from staging; planned for S6);
>   - lead source columns (staging uses the live database);
>   - DA-P1-1 (owner decision);
>   - BOTH-P1-7 (owner access).
> - **Backup, diff and rollback:** `/root/da-backups/p1-staging-*`.
| ID | Site | Finding | Evidence | Affected | Business impact | Recommended solution | Effort | Automatable | Approval |
|---|---|---|---|---|---|---|---|---|---|
| **BOTH-P1-1** | Both | **Crawl budget is spent on redirects.** Category and other listing pages link to `/{cc}/course/…`, which 301s bots to `/course/…`. | **V**, logs from 27 Nov (user-agent claimed, not reverse-DNS verified). SFA: Bingbot 10,320 of 12,469 hits were 301s; OAI-SearchBot 12,913 of 15,283; Googlebot 2,524 of 10,298. DA: Bingbot 1,315 of 1,613; Googlebot 517 of 1,591. Crawl: SFA category pages carry a median 50 `/{cc}/course/` links, DA 100. | Category, listing and home pages | Bing (which also feeds Copilot and ChatGPT search) and OpenAI spend more than 80% of their visits on redirects. New courses are discovered slowly. | Internal links point to the canonical `/course/{slug}` (the country stays in the session or cookie, not the link). | M | No (template change) | Yes |
| **SFA-P1-1** | SFA | **44% of Googlebot requests go to `/analytics/…` tracking endpoints.** | **V**: 4,544 of 10,298 Googlebot hits on 27 Nov. Googlebot renders the page and fires `sfa-analytics.js` beacons. | Crawl budget | Nearly half of Google's daily crawl is wasted. | `Disallow: /analytics/` in robots.txt. The beacons are not page content, so rendering is unaffected. | S | No | Yes (robots change) |
| **BOTH-P1-2** | Both | **Crawl-delay: 10 for every crawler.** | **V**: robots.txt. Bing honours it, and its own guidance prefers Crawl Control in Bing Webmaster Tools. Google ignores it. | Bing, Applebot, Claude-SearchBot and others | At most about 8,640 Bing fetches a day: 3.5 days for SFA's sitemap and 5+ days for DA's, before country variants and redirects. | Remove Crawl-delay (or limit it to abusive bots) and manage Bing through Bing Webmaster Tools Crawl Control. Add IndexNow pings for new or changed courses. | S | IndexNow: L1 | Yes |
| **BOTH-P1-3** | Both | **Duplicate course URLs: published courses share a slug.** | **V** (SQL). SFA: 525 slug groups, 1,127 courses (602 duplicate sitemap entries). DA: 303 groups, 618 courses. 524 / 304 exact duplicate titles. | about 1,700 courses | Only one course per slug can be reached. The others are invisible, and their dates and enquiries are wasted. | Report the groups to staff, then per group: keep, merge (301) or rename. Never automatic. | M | Detection: L1. Change: L3 | Yes, per group |
| **BOTH-P1-4** | Both | **Near-duplicate courses** (same meaning, different wording). | **V**, embedding scan of every title against its own area. Pairs with similarity ≥ 0.92: SFA 1,119 pairs covering 1,734 courses (6%); DA 5,004 pairs covering 8,412 courses (15%). Examples: "Digital Marketing" / "Digital Marketing Masterclass", "Advanced Process Engineering" / "… Masterclass", "Advanced LLM Governance in / for Healthcare". | about 10k course pages | Keyword cannibalisation: pages compete for the same queries, and the catalogue looks mass-produced. | Consolidation candidates for staff, ranked by search data (needs GSC). Merge with 301, or differentiate. | L | Detection: L1. Change: L3 | Yes |
| **DA-P1-1** | DA | **The catalogue grew from 23,468 to 55,508 courses in 12 days** (50,463 created in November, up to 5,783 a day). | **V** (SQL by day). Googlebot fetched 1,591 URLs on 27 Nov. | The whole DA domain | Google's guidance treats mass-produced, low-differentiation pages as possible *scaled content abuse*. At today's crawl rate a single pass over DA takes more than 35 days. Very low demand to match: 9 applications Oct–Nov. | Phase Two quality gate: score new pages (uniqueness, demand, cannibalisation) before they enter the sitemap. Consider `noindex` for unproven pages until they earn demand. Slow the bulk import. A **business decision**. | M | Scoring: L1. Indexing policy: L3 | Yes |
| **BOTH-P1-5** | Both | **No Course / CourseInstance structured data.** | **V**: course pages have only FAQPage and BreadcrumbList (SFA) or Organization and BreadcrumbList (DA). | All course pages | Not eligible for Google's course rich results. Weaker machine-readable facts (provider, dates, mode, price) for AI answers. | `Course` + `hasCourseInstance` (startDate, location or online, courseMode, offers) built from the database — never from AI text. | M | Generation: L1. Rollout: L2 | Yes (first rollout) |
| **DA-P1-2** | DA | **The FAQs shown on course pages have no FAQPage markup, and the page language is invalid.** | **V**: "Questions people ask" is shown, but there is no FAQPage JSON-LD; `<html lang="en-default">` and `og:locale en_DEFAULT` on 150 of 150 course pages (same root cause as DA-P0-1). | All DA course pages | Invalid language and locale signals. FAQ content is not machine-readable. | Fix the `default` handling; output FAQPage the way SFA does. | S | L1 after the fix | Yes |
| **BOTH-P1-6** | Both | **Measurement cannot connect search to revenue.** | **V**: DA still sends to **SFA's GA4 property** `G-3XJ3776YK9` and loads no event script. No lead table stores a source, UTM, landing page or referrer (both databases). GA4 itself: **A**. | All leads | Organic ROI cannot be shown; SFA's GA4 is polluted by DA traffic. | Separate DA GA4 property (owner creates it); `site-events.js` on DA; lead source capture (first-touch landing, referrer, UTM) stored with each lead — no personal data to AI. | M | L1 once built | Yes |
| **BOTH-P1-7** | Both | **Search Console and Bing Webmaster data are not connected.** | **V**: the robot account gets a 403 — "Search Console API has not been used in project 219666978946". Both sites have the same `google…html` verification file (one owner account) and `BingSiteAuth.xml`. | — | No queries, impressions, index coverage or field Core Web Vitals. Phase Two depends on this. | See SEARCH_PERFORMANCE_BASELINE §2 for the exact steps (enable the API, add the robot as a Restricted user). | S (owner) | — | Owner action |

## Found during the P1 go-live
| ID | Site | Finding | Evidence | Recommended solution | Effort | Approval |
|---|---|---|---|---|---|---|
| BOTH-P1-8 | Both | **New courses show no FAQs for up to 24 hours.** `Home::viewCourse` caches the FAQ list for 86,400 s, *including an empty list*; courses get their FAQs about 1 hour after import. | **V**: SFA course 29988 has 7 FAQs (created 11:00) but live shows none, while staging (separate cache) shows them. With DA importing thousands a day, many new pages lack FAQs and FAQ markup on day one. | Do not cache an empty list (or cache it for 10 minutes); clear `course_faqs_{id}` when the FAQ job saves. | S | Yes | **Staging fixed 28 Nov 19:57** (empty list cached 10 min; cache cleared on FAQ save and on admin edit, delete and hide; SFA model now clears on save like DA). Backups: `/root/da-backups/faq-cache-staging-202611281957/`. **LIVE on both sites 28 Nov 19:59 UTC**; 18,100+ cached FAQ lists cleared; SFA 29988 now shows its 7 FAQs. Rollback: `/root/da-backups/faq-cache-golive-202611281959/rollback.sh`. |

## Improvements (P2)
| ID | Site | Finding | Evidence | Recommended solution | Effort | Automatable | Approval |
|---|---|---|---|---|---|---|---|
| BOTH-P2-1 | Both | Title tags are long and carry the brand and country on root pages. | **V**: course titles median SFA 91 and DA 85 characters, 100% over 60. DA is brand-first ("Data-Afrique Consultancy - … \| Kenya"); SFA is "… \| Kenya - Skills for Africa" on the global root URL. | Title = course name (+ "Training Course") + short brand, no country on root pages. | S | L2 (template) | Yes |
| SFA-P2-1 | SFA | 16 of 64 category pages have the generic title "Kenya - Skills for Africa". | **V**: crawl, e.g. `credit-and-risk-management-courses`, `sacco-courses`. | Fall back to the area name when the area has no meta title. | S | L1 | Yes |
| BOTH-P2-2 | Both | No `og:image` on course, category or most static pages. | **V**: 0 of 141 / 0 of 150 course pages. | Area image as `og:image` (DA already has area images). | S | L1 | Yes |
| DA-P2-1 | DA | 10,650 of 10,800 images on sampled course pages have no `alt` (flag picker). | **V** | `alt=""` on decorative flags; real alt text on content images. | S | L1 | Yes |
| DA-P2-2 | DA | Heading levels skip on 59 of 70 category pages. | **V** | Fix the template heading order. | S | — | Yes |
| BOTH-P2-3 | Both | llms.txt links 119–125 `/ke/…` URLs, not the canonical root URLs. | **V** | Use canonical URLs. Low priority: Google says no AI text files are needed (GEO_READINESS §2). | S | L1 | Yes |
| BOTH-P2-4 | Both | Thin institutional trust signals. | **V**: SFA About has no founding year, registration, named trainers or verifiable partners. DA says "since 2011", nothing more. Organization schema has no `foundingDate`, `address` or `contactPoint`. | Owner supplies verified facts → About page + Organization schema. **Never AI-written claims.** | M | No | Yes (content) |
| BOTH-P2-5 | Both | AI-written FAQs make claims that must stay true, e.g. "Yes, participants will receive a certificate of completion". | **V** on a sampled SFA course. This matches the owner's statement (the company issues certificates physically after completion), but no review process exists for 208,684 SFA and 388,536 DA FAQ rows. | Rule-based check of FAQ answers for accreditation, certification or guarantee claims; staff review list. | M | L1 detect, L3 change | Yes |
| BOTH-P2-6 | Both | Out-of-range pagination returns 302 to the last page. | **V**: `?page=999` → 302 → `?page=7` / `?page=21`. | 404 (or 301) for out-of-range pages. | S | — | Yes |
| SFA-P2-2 | SFA | Bing 404s on relative-link mistakes: `/nav/course/…`, `/{cc}/course/assets/vendors/…`. | **V**: 1,187 Bingbot 404s on 27 Nov. | Make the offending links absolute; find the source template. | S | Detection: L1 | Yes |
| BOTH-P2-7 | Both | HTML is never cached at Cloudflare. | **V**: `cf-cache-status: DYNAMIC` on all pages. Origin TTFB is good: median 0.06–0.17 s from the server. | Optional edge caching for anonymous course pages. Low priority while TTFB is fine. | M | — | Yes |
| BOTH-P2-8 | Both | Duplicate meta descriptions. | **V**: SFA 62 groups (130 courses), DA 23 groups (46). | Regenerate per course (existing AI meta job) after the duplicate-course decisions. | S | L2 | No (within existing rules) |

## Hygiene (P3)
| ID | Site | Finding | Evidence |
|---|---|---|---|
| BOTH-P3-1 | Both | `/index.php/about-us` and upper-case course URLs return 200 (canonical correct). | **V** — fine for Google, but they could 301. |
| BOTH-P3-2 | Both | 811,577 (SFA) and 81,389 (DA) past schedule rows kept. | **V** — not shown on pages; database size only. |
| BOTH-P3-3 | Both | Old Universal Analytics IDs in vendor demo HTML (`assets/js/classycountdown/*.html`) and 13 theme demo pages on DA. | **V** — remove the junk files. |

## Risks found on the way (not SEO, reported for the owner)
| ID | Finding | Evidence |
|---|---|---|
| OPS-1 | **DA application pages are hammered by a distributed scraper.** | **V**: 728,000 requests on 27 Nov to `/applycourse` and `/applyonline` from 303,029 IP addresses with browser user-agents; 516,360 were served with 200. The Cloudflare challenge rule recommended on 17 Nov is still not in place. |
| OPS-2 | Core Web Vitals cannot be measured from this server. | Lighthouse needs system libraries that are not installed; the PageSpeed API returns 429 (shared anonymous quota). **A**: a PageSpeed API key, or GSC → Core Web Vitals. |
