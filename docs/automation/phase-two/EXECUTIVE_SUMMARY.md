# Phase Two — Pre-implementation SEO/GEO audit: executive summary (deliverable 1)

**Date:** 28 Nov 2026 · **Mode:** read-only; nothing on either site was changed.

## How the audit was done
- crawl samples;
- full sitemaps;
- one day of server logs;
- read-only database queries;
- the title embeddings from Phase One.

Earlier findings (16 Nov audit, `/var/www/skillsforafrica.org/seo-audit/`) were re-checked live.

## Reports
| # | Deliverable | File |
|---|---|---|
| 1 | Executive summary | this file |
| 2–3 | Technical SEO audit (SFA, DA) | TECHNICAL_SEO_AUDIT.md |
| 4 | International SEO | INTERNATIONAL_SEO_AUDIT.md |
| 5 | Course catalogue and content | CONTENT_AND_CATALOGUE_AUDIT.md |
| 6–7 | Search Console baseline; analytics and conversions | SEARCH_PERFORMANCE_BASELINE.md |
| 8 | GEO readiness | GEO_READINESS_AUDIT.md |
| 9 | Phase One integration | PHASE_ONE_INTEGRATION.md |
| 10 | Prioritised opportunity register (every issue: site, evidence, URL, severity, impact, fix, effort, automation, approval) | SEO_OPPORTUNITY_REGISTER.md |
| 11–13 | Architecture, database changes, automation policy | PROPOSED_ARCHITECTURE.md |
| 14–16 | Roadmap, costs, risk register | IMPLEMENTATION_ROADMAP.md |
| 17 | Client business case | CLIENT_BUSINESS_CASE.md |
| — | Evidence (aggregates, scripts) | evidence/ |

## Verified findings that matter most
1. **DA course pages link to about 170 error pages each.** On all 55,508 course pages the menu, area, contact and about links go to `/default/…` → 404. Most likely a side effect of the 16 Nov country-prefix fix. *(DA-P0-1)*
2. **Both sites are fully duplicated on www**, with self-canonicals on www. DA's home page currently names the www address as canonical. *(BOTH-P0-1, DA-P0-2)*
3. **DA's sitemap drops 10,508 courses** (a hard 45,000 cut-off). SFA's lists 602 URLs twice. *(DA-P0-3)*
4. **Crawl waste**, from yesterday's logs:
   - redirects make up 83% of Bingbot visits and 85% of OpenAI-search visits to SFA;
   - 44% of SFA's Googlebot visits hit `/analytics/` tracking addresses;
   - Crawl-delay 10 throttles Bing.
   
   *(BOTH-P1-1/2, SFA-P1-1)*
5. **Duplicate and near-duplicate courses:**
   - about 1,700 courses share a URL slug;
   - by meaning, 1,734 SFA courses (6%) and **8,412 DA courses (15%)** have a near-twin in the same area.
   
   *(BOTH-P1-3/4)*
6. **DA grew from 23,468 to 55,508 courses in 12 days**, while Googlebot fetched about 1,600 DA URLs a day. *(DA-P1-1)*
7. **Measurement gaps:** DA reports into SFA's GA4 with no conversion events, and no lead stores its source. *(BOTH-P1-6)*
8. **No Course structured data**; DA shows FAQs without FAQPage markup. *(BOTH-P1-5, DA-P1-2)*
9. **Not SEO, but urgent:** DA's application pages took 728,000 scraper requests from 303,000 IP addresses yesterday. *(OPS-1)*

**Fixed since 16 Nov and confirmed:**
- soft-404s;
- the DA `/default/` course canonical;
- SFA missing canonicals;
- 195-tag hreflang;
- bot 403s;
- legacy 302 redirects;
- long meta descriptions;
- breadcrumbs.

## Inferred (not proven)
- Keyword cannibalisation among the near-duplicates.
- Templated AI text weakening quality signals.
- Weak category pages.
- Scaled-content risk on DA.

Each needs GSC data or a human sample review (CONTENT §2).

## Needs access (blockers)
| Missing | Needed for | How to grant |
|---|---|---|
| Google Search Console API | queries, impressions, CTR, positions, countries, devices, index coverage, sitemap status, URL inspection, field Core Web Vitals | Enable the API in Cloud project 219666978946; add the robot as **Restricted** user on each property (SEARCH_PERFORMANCE_BASELINE §2) |
| Bing Webmaster Tools API | Bing and Copilot index and queries | API key from BWT settings |
| GA4 (both) | real organic sessions and conversions | Viewer access; create a **separate DA property** |
| Core Web Vitals | LCP, INP, CLS | GSC (field data) or a PageSpeed API key; Lighthouse cannot run on this server without new system packages |
| Backlinks and brand mentions | authority, citation analysis | GSC Links export (free) or one SEO tool account |

## Recommendation
1. **Now** (separate approval, staging first, about 1 day): the five quick fixes in IMPLEMENTATION_ROADMAP §0, plus the owner access grants.
2. **Then build AUTO_SEO_GEO in 8 milestones (S1–S8, about 6–7 weeks):**
   - first the technical monitor (S2), which stops regressions like DA-P0-1;
   - then the Search Console data (S3) and a 4-week baseline;
   - only then optimisation with versioned, reversible changes (S4–S5);
   - and the search-informed course recommendations (S6).
3. **Owner decision needed:** the rate of the Word-file course import on DA, and whether unproven new pages should wait before entering the sitemap.

Nothing will be implemented without your explicit authorisation.
