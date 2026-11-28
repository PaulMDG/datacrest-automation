# Proposed AUTO_SEO_GEO architecture (deliverables 11, 12, 13; brief §9–12) — design only, nothing built

## 1. Shape
A second module, `AUTO_SEO_GEO`, inside the existing package `Datacrest\Automation` (namespace `Modules\AutoSeo`):
- the **same** container, queue, worker, AI client, budget, permissions, audit log, settings and admin layout as AUTO_COURSE;
- per-brand enable and pause;
- every job is incremental and rate-limited.

```
                ┌────────────── deterministic engine (no AI) ──────────────┐
 sitemap + DB ─►│ URL inventory → sampled crawler → page snapshots → rules │─► issues
 GSC / BWT  ───►│ performance store → calculations (CTR gap, decay, …)    │─► opportunities
                └───────────────────────────────┬───────────────────────────┘
                                                │ ranked, evidence attached
                ┌───────────── AI layer (budgeted, validated) ─────────────┐
                │ intent classification · clustering · proposals (text)    │─► change requests
                └───────────────────────────────┬───────────────────────────┘
                                                ▼
        change management (L1 auto · L2 validated + rollback · L3 approval) ─► site
                                                │
   AUTO_COURSE ◄── SearchSignalProvider ────────┘   (+ CoursePublished → post-publish SEO check)
```

## 2. Deterministic functions (brief §9) — rules, not AI
| Function | How | Existing pieces |
|---|---|---|
| Technical audit | Crawl sample: every template type daily, N random courses daily, full rotation over weeks; checks status, redirects, canonical, robots, hreflang, titles, descriptions, headings, JSON-LD validity, OG, alt, size, TTFB | `evidence/crawl.py` logic → PHP job; CurlTransport |
| Metadata validation | Length, emptiness, duplicates (hash), brand or country rules | `CourseMetaWriter::fit` rules |
| Canonical validation | One canonical, absolute, apex host, equals the sitemap URL, target 200 and indexable | — |
| Hreflang validation | Targets 200, canonical, reciprocal, valid codes | — |
| Sitemap monitoring | Daily: URL count against published courses, duplicates, lastmod sanity, size and 50k limit, missing courses | `Sitemap.php` output |
| Internal links | Links per page, links to non-canonical or redirecting or 404 targets (catches DA-P0-1 class bugs), depth from home | crawl snapshots |
| Search calculations | CTR gap, near page one, decay, cannibalisation, country split | GSC store |
| Content decay | Clicks trend with seasonality (YoY where available) | — |
| Duplicate detection | Slugs, titles, embeddings (≥ 0.92 / 0.95 bands) | DuplicateDetector, `course_title_embeddings` |
| Opportunity prioritisation | Score = impact (impressions × CTR gap or business value) × confidence × ease ÷ risk | OpportunityScorer pattern |
| Change tracking | Versioned before/after for every applied change, with the GSC delta at 28 and 56 days | audit log + new tables |
| Performance monitoring | TTFB from crawl; CWV from GSC/CrUX (or PSI with a key) | — |
| Log analytics | Daily crawler hits by bot, status and URL type (as in this audit) | `evidence/logscan.py` → job; aggregates only |

## 3. AI functions (brief §10) — only where judgement on text is needed
| Use | Input (data sent) | Output (JSON schema) | Validation | Est. volume / cost (gpt-4o-mini, $0.15/$0.60 per 1M) |
|---|---|---|---|---|
| Search-intent classification | Query text (GSC), area names | `{intent: informational/commercial/navigational/course-seeking, area_id, confidence}` | Enum + area must exist; low confidence → unclassified | ≤ 20k new queries a month per site, batched 200 per call → about $0.30 a month |
| Semantic clustering | Query embeddings (text-embedding-3-small) | clusters (computed, no AI text) | — | about $0.01 a month |
| Content-gap interpretation | Cluster label + top queries + nearest course titles | `{gap: bool, suggested_title, reason}` → goes to AUTO_COURSE as a recommendation seed | Duplicate check (Phase One), no invented numbers (numbers are injected, not generated) | about 100 a month → < $0.10 |
| Recommendation enrichment | Area signals (numbers from DB) | Explanation text only | Numbers in the text must match the inputs (rule check) | small |
| Content optimisation proposals | Page title, description, H1, intro excerpt, top queries for the page | Proposed title/description + rationale | Length rules, brand rules, no fees/dates/certificates/accreditation claims (Phase One validator), human review for L3 pages | about 500 pages a month → about $0.50 |
| Metadata improvements | Same, for CTR-gap pages | as above | as above | included |
| Internal-link recommendations | Page + candidate related pages (chosen by embeddings, not AI) | Ranked anchors and targets from the given list only | Targets must be in the candidate list and canonical | about $0.20 a month |
| Topical authority plan | Area query clusters + existing courses | Gap list for AUTO_CONTENT (later) | — | quarterly, cents |
| GEO readiness narrative | Scorecard facts | Plain-language summary | Facts only from input | cents |
| Strategy summary (monthly digest) | Aggregates | Text | — | cents |

**Total AI estimate: under $5 a month per site** at today's prices, inside the existing budget guard. The figures are estimates until GSC volumes are known.

**Hard rules:**
- AI never sees personal or lead data.
- AI never produces search volumes, rankings or market demand; all numbers come from GSC/BWT/DB and are injected as data.
- AI output is untrusted: schema-validated and rule-checked.

## 4. Database changes (deliverable 12) — new tables only, module migrations
| Table | Purpose | Size estimate |
|---|---|---|
| `seo_urls` | URL inventory (canonical URL, type, course or area ID, in sitemap, first and last seen) | about 30k SFA / 56k DA rows |
| `seo_crawl_runs` | One row per crawl batch (counts, duration, errors) | small |
| `seo_page_snapshots` | Latest + changed snapshots per URL (status, canonical, robots, title or description hash and length, H1, JSON-LD types, link counts, TTFB). **Store on change only** | about 100–300k rows a year |
| `seo_issues` | Open or closed issues (rule, severity, URL, evidence, first or last seen) | thousands |
| `gsc_page_daily` | brand, date, page, country?, device?, clicks, impressions, position — **page level** | depends on GSC: if 5k pages a day have impressions → about 1.8M rows a year a site (about 150 MB); retention 16 months |
| `gsc_query_page_weekly` | Query × page per week (top rows only) | capped by keeping the top 50k rows a week → about 2.6M a year; 12 months retention |
| `seo_query_clusters` / `seo_query_intent` | Clusters and intents (AI cached by query hash) | tens of thousands |
| `seo_opportunities` | Ranked opportunities with evidence JSON and status | thousands |
| `seo_change_requests` + `seo_change_versions` | Versioned change management (below) | small |
| `seo_crawler_daily` | Log aggregates per bot, status and URL type per day | about 30 rows a day |

Indexes: `(brand_code, date)`, `(brand_code, page_hash)`, `(brand_code, status)`. Brand column everywhere. UTC times. Uninstall via `automation:uninstall` (module migrations only).

## 5. Versioned change management (brief §11)
- A **change request** records:
  - the type: meta / title / schema / internal-link / robots / sitemap / redirect / canonical / merge;
  - the target;
  - a **before snapshot**;
  - the proposed **after**;
  - the risk level;
  - the evidence;
  - the requester (rule or AI or person).
- **Applying** writes a version row and the change itself. The change goes through the site's own tables or config, through the same paths staff use; for content, always via a stored version.
- **Rollback** = restore the before value from the version row. One click, audited.
- **Measurement:** GSC clicks, impressions and CTR for the target at 28 and 56 days after, compared with before → kept, flagged or auto-reverted (L2 only).
- **Freeze rules:** top 5% pages by clicks are never changed automatically; no more than N changes a day per site; no change within 28 days of a previous change on the same URL.

## 6. Automation policy (deliverable 13)
| Level | Actions | Conditions |
|---|---|---|
| **L1 — automatic** | Crawling, monitoring, reports, issue detection, alerts, sitemap regeneration within the current policy, IndexNow pings for new or changed canonical URLs, JSON-LD built from DB facts on *new* pages once the template is approved, log aggregation | No content or URL policy change |
| **L2 — controlled** | Meta description / title rewrites for pages with CTR gaps (not frozen pages), FAQ fixes that remove disallowed claims, alt text for decorative images, internal "related course" links from the candidate list | Validator passes; daily cap; versioned; auto-rollback if CTR or clicks fall beyond a threshold over 28 days |
| **L3 — approval** | **Canonical policy, hreflang policy, URL changes, redirects, course deletion or unpublishing, page consolidation, edits to high-performing pages, bulk changes (> N pages), robots.txt, noindex policy, www/host rules, sitemap policy (what is included)** | A named administrator approves each request (or a batch with a preview); everything versioned |

## 7. Performance and infrastructure (brief §12)
- **Server today:**
  - 154 GB disk, 28% used;
  - MySQL buffer pool 6 GB;
  - PHP-FPM 24 children per site;
  - TTFB 0.06–0.17 s;
  - DB sizes: SFA 4.4 GB, DA 2.3 GB.
- **Crawling:**
  - at most 1 request per second per site, off-peak (00:30–05:30 EAT);
  - about 5k pages a night → a full DA rotation in about 11 nights;
  - change-only snapshots;
  - never crawl the 194 prefixes (they are known duplicates).
- **GSC:** one daily delta pull per site (about 2–3 API calls × pages); URL Inspection ≤ 200 a day (budget 2,000).
- **Worker:** the same single worker per site. SEO jobs are low priority, with a cap of 10 minutes of runtime per hour so course jobs are never starved.
- **Caching:**
  - parsed sitemaps cached 24 h;
  - AI intent cached per query hash forever;
  - embeddings reused from Phase One.
- **Retention:** daily page metrics 16 months; weekly query metrics 12 months; snapshots on change; logs aggregated daily (the system keeps raw access logs for about a week).
- **The real load risk is not SEO but the scraper on DA** (OPS-1: 728k requests a day). Cloudflare rules for the apply pages should come first.
