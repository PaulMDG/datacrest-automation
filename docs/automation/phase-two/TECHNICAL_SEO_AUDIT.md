# Technical SEO audit — Skills for Africa and Data-Afrique (28 Nov 2026)

Covers deliverables 2 (SFA) and 3 (DA). The findings are numbered as in SEO_OPPORTUNITY_REGISTER.md.

## Method (read-only)
- **Crawl:** a rate-limited sample crawler (`evidence/crawl.py`). One request per second, GET only, through Cloudflare like a real visitor. For each site it fetched:
  - 26 edge cases;
  - every static page;
  - every category page (SFA 64, DA 70);
  - 150 random course URLs from the sitemap;
  - 4 pages as Googlebot;
  - then 250 internal and 60 external links found on those pages.
  
  In total about 570 requests per site over about 25 minutes. That is well below normal crawler load: Bing alone made 12,469 SFA requests that day.
- **Sitemaps:** downloaded and parsed in full (SFA 29,889 URLs, DA 45,078 URLs).
- **Server logs:** one full day, 27 Nov (`skillsforafrica_access.log.1`, 445,921 lines; `dataafrique_ssl_access.log.1`, 1,377,741 lines), counted by crawler user-agent (`evidence/logscan.py`). User-agents are **claimed** and were not verified by reverse DNS. Only aggregates were kept; no IP addresses.
- **Databases:** `SELECT` only, in `READ ONLY` sessions, aggregates only.
- **Title similarity:** the title embeddings built on 28 Nov, compared within each area (`evidence/simscan.js`).
- **Not possible:**
  - Core Web Vitals: Lighthouse needs system libraries that are missing, and the PageSpeed API returns 429.
  - Search Console data: no API access.
  
  Both are listed under "needs access".

## Shared architecture (both sites)
- **Stack:** CodeIgniter 4.7.6 on PHP 8.5, behind Cloudflare (HTML not cached at the edge). Apache serves `public_html`.
- **URLs:**
  - root URLs `/course/{slug}`, `/category/{slug}` and static pages;
  - **194 country prefixes** `/{cc}/…` (`BaseController::COUNTRIES`). An unknown prefix returns 404 (`ValidCountryPrefix` filter, since 16 Nov).
  - every prefixed page canonicalises to the root URL;
  - hreflang = `en` + `x-default`, both pointing at the canonical;
  - `.htaccess` sends bots from `/{cc}/course/x` with a 301 to `/course/x` (since 16 Nov).
- **SEO code:**
  - `Controllers/Sitemap.php` (one flat sitemap) and `Controllers/LlmsTxt.php`;
  - head partials: `partials/head_meta.php` (SFA) and `partials/da_head.php` (DA), which hold the canonical, hreflang, OG and meta;
  - `CourseMetaWriter` (descriptions of 160 characters at most);
  - breadcrumbs with BreadcrumbList;
  - AI FAQ generation (`ai_faq_queue`, `course_faqs`).
- **robots.txt:**
  - Cloudflare "managed content" blocks AI **training** crawlers (GPTBot, ClaudeBot, Google-Extended, Applebot-Extended, CCBot, meta-externalagent and others) and sets `Content-Signal: search=yes, ai-train=no`;
  - the origin rules then add `Crawl-delay: 10` and disallow `/applyonline/`, `/applycourse/`, `/default/`, `/admin`, `/portal`, `/filterSchedules` and `/ajaxSearch`;
  - **search and answer crawlers are allowed:** Googlebot, Bingbot, OAI-SearchBot, ChatGPT-User, Claude-SearchBot, Claude-User and PerplexityBot.

## Skills for Africa — results
| Check | Result | Class |
|---|---|---|
| HTTP status of sampled pages | 141 course, 64 category and 13 static pages, all 200 | V |
| Unknown page / unknown course / bad prefix `/zz/` | 404 / 404 / 404 (soft-404 fixed since Nov) | V |
| http → https | 301 | V |
| **www host** | **200, self-canonical on www** (BOTH-P0-1) | V |
| Trailing slash, legacy `/course/208` | 301 → canonical | V |
| Upper-case slug, `?utm_source=`, `/index.php/about-us` | 200 with the correct canonical (P3) | V |
| Pagination `?page=2` / `?page=999` | 200 self-canonical / 302 to the last page (BOTH-P2-6) | V |
| Canonical | 218 of 218 sampled pages have exactly one canonical, pointing at themselves (root URL) | V |
| Hreflang | `en` + `x-default` = canonical on every page; reciprocal by construction | V |
| Meta robots / X-Robots-Tag | none (all indexable) | V |
| Titles | course median 91 characters (100% over 60); **16 category pages titled "Kenya - Skills for Africa"** (SFA-P2-1) | V |
| Descriptions | median 144 characters, none missing or over 160 in the sample; DB: 9 of 29,812 over 160, 62 duplicate groups | V |
| Headings | one H1 everywhere; no level skips on course pages | V |
| Structured data | courses: FAQPage + BreadcrumbList (all valid JSON); one static page EducationalOrganization; **no Course** (BOTH-P1-5) | V |
| Open Graph | og:title, description and url present; **no og:image** on course pages | V |
| Images | 1 image without alt per course page | V |
| Page weight | HTML median 159 KB, about 19,900 visible characters, about 279 links per course page | V |
| Server response | TTFB through Cloudflare from the server: median 0.08 s, 90th percentile 0.10 s | V (not a user measure) |
| Core Web Vitals | not measured (OPS-2) | A |
| Internal links | course pages link to root URLs; **category pages link to `/{cc}/course/`** (median 50 per page, BOTH-P1-1). Links checked: all non-application links 200; application links 403 to non-browsers but robots-disallowed | V |
| External links | 59 of 60 return 200; LinkedIn returns 403 to automated checks (normal) | V |
| Sitemap | 29,889 URLs, **602 duplicate entries** (BOTH-P1-3); one flat file of 6.3 MB; every URL has priority and changefreq (ignored by Google); no sitemap index | V |
| Crawl (27 Nov logs) | Googlebot 10,298 (**4,544 to `/analytics/`**, 2,524 redirects); Bingbot 12,469 (10,320 redirects, 1,187 404s); OAI-SearchBot 15,283 (12,913 redirects); Claude-SearchBot 13,786; Applebot 5,819; ChatGPT-User 126 | V (UA claimed) |
| Expired schedules / courses without dates | 3 of 29,812 published courses have no future date; 1.46 M future date rows, 10 locations | V |
| JavaScript dependence | course content, dates and FAQs are server-rendered HTML; JS only adds search, filters and tracking | V |
| Mobile | viewport meta on every page; responsive templates (redesign 11 Nov). Field data needs GSC | V / A |

## Data-Afrique — results
| Check | Result | Class |
|---|---|---|
| HTTP status of sampled pages | 150 course, 70 category and 8 static pages, all 200 | V |
| Unknown page / unknown course / `/zz/` / legacy `/course/208` | 404 each | V |
| http → https | 301 | V |
| **www host** | **200, self-canonical on www** (BOTH-P0-1) | V |
| **Home canonical** | **`https://www.data-afriqueconsultancy.org/`**, also og:url and hreflang (DA-P0-2) | V |
| **Course page navigation** | **about 170 links per course page to `/default/…`, all 404** (DA-P0-1) | V |
| Canonical (other pages) | course and category pages: one self-canonical root URL | V |
| Hreflang | `en` + `x-default` = canonical | V |
| `<html lang>` / og:locale | `en-default` / `en_DEFAULT` on course pages (invalid); `en-ke` elsewhere | V |
| Titles | course median 85, category median 92 characters, brand first | V |
| Descriptions | median 143 characters; DB: none over 160, 23 duplicate groups | V |
| Headings | one H1; **59 of 70 category pages skip heading levels** | V |
| Structured data | Organization + BreadcrumbList; **no FAQPage although FAQs are shown; no Course** | V |
| Open Graph | no og:image; twitter:site `@Data-AfriqueConsultancy` (not a valid handle) | V |
| Images | 10,650 of 10,800 without alt (country-flag picker) | V |
| Server response | TTFB median 0.08 s (course), 0.17 s (category) | V |
| Internal links | category pages: median 100 `/{cc}/course/` links; one `/default/category/…` 404 in the link check (the same bug, also outside course pages) | V |
| Sitemap | 45,000 course URLs, **10,508 published courses missing** (DA-P0-3); every lastmod in Nov 2026 | V |
| Crawl (27 Nov) | Googlebot **1,591** (517 redirects, 25 404s); Bingbot 1,613 (1,315 redirects); OAI-SearchBot 13; Claude-SearchBot 12,203; Applebot 3,300 | V (UA claimed) |
| Abusive traffic | 728k application-page requests from 303k IP addresses (OPS-1) | V |
| Catalogue growth | +32,040 published courses since 16 Nov (DA-P1-1) | V |
| Expired schedules | 2 of 55,508 courses have no future date; 2.17 M future rows, 4 locations | V |

## Verified as fixed since the 16 Nov audit
- Soft-404s (both sites).
- DA course canonical `/default/course/…` → root.
- SFA missing canonicals.
- 195 hreflang tags pointing at 403 pages → `en` + `x-default`.
- Bot 403 on `/{cc}/course/` → 301.
- `/course/208` returns 302 → 301 (SFA).
- DA favicon canonical poisoning.
- Meta descriptions over 160 characters.
- Breadcrumbs added.

**New since then:** DA-P0-1 (`/default/` navigation) and DA-P0-2 (www home canonical). DA-P0-1 is very likely a side effect of the 16 Nov prefix filter.
