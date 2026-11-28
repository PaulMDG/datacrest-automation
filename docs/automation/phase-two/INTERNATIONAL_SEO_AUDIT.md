# International SEO assessment (deliverable 4) — 28 Nov 2026

## Numbers
| | SFA | DA | Class |
|---|---|---|---|
| Supported country prefixes | 194 | 194 | V (code) |
| Published course URLs (root) | 29,812 (29,210 distinct slugs) | 55,508 (55,193 distinct slugs) | V |
| Category + static root pages | 64 + about 12 | 70 + about 8 | V |
| **URLs that answer 200** (root + 194 prefixes × every page) | **about 5.8 million** | **about 10.8 million** | V (computed; every tested prefix answers 200) |
| …that are canonical (worth indexing) | about 29,900 | about 55,600 | V |
| Genuinely localised pages | **3 city pages** (`/courses-in-nairobi`, `-kigali`, `-dubai`) | **0** | V |
| What changes between `/ke/`, `/ng/`, `/gb/`, `/ae/` versions of a course | only the country name in the title | the same | V: page text identical (hash) once the country name is removed; same currency (USD), same venues, same dates |

## Assessment
1. **The country variants add no unique value.**
   - The fees, venues, dates and text are identical.
   - Canonicalising every `/{cc}/` URL to the root URL (live since 16 Nov) is therefore **correct**.
   - A hreflang per country would be wrong: it would point at non-canonical, identical pages.
2. **Canonical and hreflang are consistent today**, apart from the www problems (BOTH-P0-1 and DA-P0-2).
   - Every prefixed page names the root URL as canonical.
   - hreflang `en` + `x-default` both point at that canonical.
3. **The crawl overhead is real and measurable.**
   - The variants are not indexed, but internal links still point to them.
   - Yesterday 10,320 Bingbot, 12,913 OAI-SearchBot and 2,524 Googlebot requests on SFA were redirects from `/{cc}/course/` (BOTH-P1-1).
   - 5.8 M and 10.8 M crawlable addresses are a permanent trap for any crawler that follows the prefixed links.
4. **Search engines cannot identify a regional audience from the URLs.**
   - The signals that do exist: `<html lang="en-ke">` on most pages, Nairobi head office, "in Nairobi" in descriptions.
   - Google determines country relevance mainly from content, links and Search Console data; there is no geotargeting setting for gTLDs any more.
   - **Country-specific sitemaps would not help**: they would list non-canonical URLs.
5. **What does carry regional value** is content that really differs by place:
   - venues and dates per city;
   - travel and visa notes;
   - local regulators and frameworks in the course text (e.g. CBK, CBN, SARB for central banking);
   - local case studies.
   
   SFA's three city pages are the right pattern.

## Recommended strategy (no URL changes until approved)
| Step | What | Why | Approval |
|---|---|---|---|
| 1 | Keep **one canonical English URL per course** (root). Keep the prefixes working for visitors, never in the sitemap. | Consolidates signals; no new duplicates. | (current policy) |
| 2 | Internal links always point to canonical root URLs (country chosen by cookie or session, not by path). | Removes the redirect crawl waste. | Yes |
| 3 | Fix the www host, then the DA `default` links. | P0. | Yes |
| 4 | Grow **real location pages** only where the business runs classes (SFA: Nairobi, Kigali, Dubai + venues in ScheduleKeeper; DA: its 4 locations). Each with unique venue, logistics, dates and FAQs. | Real regional relevance without duplication. | Yes |
| 5 | Measure demand by country from GSC (country dimension) before creating any further regional page. | No fabricated demand. | — |
| 6 | Later, only if one country shows strong separate demand *and* the content differs (currency, local venue, local regulation): a proper regional version with its own hreflang (e.g. `en-NG`) for those pages only. | Hreflang only for real alternates. | Yes (L3: hreflang policy) |

**Not recommended:**
- 194 country sitemaps;
- per-country hreflang on identical pages;
- removing the prefixes abruptly (they carry existing links and bookmarks — any change needs 301s and approval).
