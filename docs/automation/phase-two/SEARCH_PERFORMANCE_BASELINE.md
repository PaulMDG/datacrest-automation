# Search performance baseline (deliverable 6) and analytics (deliverable 7) — 28 Nov 2026

## 1. Search Console: not accessible (A)
**No search data appears in any Phase Two report.**
- We have no queries, impressions, clicks, CTR or positions.
- We have no country or device split, no sitemap status and no URL Inspection results.
- Nothing has been estimated or invented.

What we know:
| Fact | Evidence |
|---|---|
| Both sites are verified in Google Search Console, by the **same Google account**, as URL-prefix properties | The same verification file `googled8c9574d146df997.html` is in both web roots (V) |
| Both sites are verified in Bing Webmaster Tools | `BingSiteAuth.xml` on both; `msvalidate.01` meta on SFA (V) |
| The server's robot account (`course-importer@data-afrique-course-import.iam.gserviceaccount.com`) cannot read Search Console | API answer 403: "Search Console API has not been used in project 219666978946 before or it is disabled" (V) |
| The owner sign-in used for Drive has scope `drive.file` only | token file (V) |

## 2. Access required (owner actions, about 10 minutes)
1. **Google Cloud console**, project `219666978946` → APIs & Services → enable the **Google Search Console API**.
2. **Search Console**, for each property (`https://skillsforafrica.org/` and `https://data-afriqueconsultancy.org/`; also add **Domain properties** `sc-domain:` if possible, so www and http are covered) → Settings → Users and permissions → add `course-importer@data-afrique-course-import.iam.gserviceaccount.com` as **Restricted** (read-only).
3. **Bing Webmaster Tools**: Settings → API access → generate an **API key** for read access, and send it (it goes into `.env`, never into Git).
4. Optional: a **PageSpeed Insights API key** (Cloud console → Credentials) for lab Core Web Vitals. Field data comes from GSC.

**Quotas to respect** (Google's published limits; re-check at build time):
- Search Analytics returns up to 25,000 rows per request, about 16 months of history, and data is final after about 2–3 days.
- URL Inspection allows 2,000 calls a day and 600 a minute per property.
- Phase Two would pull daily deltas, not full history every night.

## 3. What will be computed once access exists (deterministic, no AI)
| Analysis | Definition |
|---|---|
| High impressions, low CTR | impressions ≥ the 80th percentile of the site and CTR below the site's expected CTR for that position |
| Near page one | average position 8–20 with impressions ≥ N in 28 days |
| Declining pages | 28-day clicks down ≥ 30% against the previous 28 days and against the same period last year (seasonality) |
| High-performing courses | top 5% of courses by clicks → protect from automatic changes (L3) |
| Under-performing categories | clicks per course in the area against the site median |
| Queries without a landing page | queries with impressions whose best page is a category, home or unrelated course, and no course covers the intent (embedding match) |
| Cannibalisation | queries where 2+ of our URLs get impressions in the same period |
| Geographic opportunities | country dimension: impressions by country against courses offered in that region |

## 4. Analytics and conversion tracking (deliverable 7)
| Item | SFA | DA | Class |
|---|---|---|---|
| GA4 property | `G-3XJ3776YK9` | **the same `G-3XJ3776YK9` (SFA's)** | V |
| GTM | `GTM-P8X3NHZ` noscript only (no GTM script) | none | V |
| GA4 events | `generate_lead` (registration, brochure, contact), `registration_start`, `trainer_application`, `whatsapp_click`, `phone_click`, `email_click` (`site-events.js`, since 16 Nov) | **none** (`site-events.js` not loaded) | V |
| Course-level events | first-party `/analytics/course-event` and `/category-event` (own tables) | the same | V |
| Organic traffic, sources and conversions inside GA4 | not visible (no GA4 access) | not visible | A |
| Lead source stored with the lead | **no**: courseapplications, pdf_downloads, contacts, enquiries, download_leads and brochure_requests have no source, UTM, referrer or landing-page column | **no** | V |
| Lead volume | 79–197 applications a month (Jun–Nov 2026) | 6 (Oct) and 3 (Nov) | V |

**Gaps:**
1. DA pollutes SFA's GA4.
2. DA has no conversion events.
3. Leads cannot be tied to organic search, a landing page or a course.
4. WhatsApp and phone leads are only counted as clicks.
5. No GA4 ↔ GSC link can be confirmed.

**Recommended measurement architecture:**
- A **separate DA GA4 property** (owner creates it; we add the ID).
- `site-events.js` on DA.
- GA4 ↔ Search Console link in GA4 admin (owner).
- **First-touch attribution stored with each lead:** landing page, referrer host, UTM source/medium/campaign and GCLID presence, captured in a first-party cookie on the first visit and saved into new nullable lead columns.
  - **No personal data goes to AI**; reports aggregate by course, area and channel only.
- Phase Two report "organic leads by course and area" = GSC clicks (page) joined with leads (landing page / course ID).
