# Implementation roadmap, costs and risk register (deliverables 14, 15, 16) — proposal, awaiting authorisation

## 0. Before any Phase Two code: fixes to existing sites (separately authorised, staging first)
These are fixes to the current websites, not Phase Two modules. They are listed first because Phase Two would only measure them.

| # | Fix | Register ID | Effort |
|---|---|---|---|
| 0.1 | DA: `default` country produces 404 navigation, invalid `lang`/`og:locale` and missing FAQPage | DA-P0-1, DA-P1-2 | S |
| 0.2 | www → apex 301 (Cloudflare redirect rule or Apache) on both sites; DA home cache key includes the host | BOTH-P0-1, DA-P0-2 | S (owner: Cloudflare) |
| 0.3 | Sitemap index (no 45k cut-off; no duplicate entries) | DA-P0-3, BOTH-P1-3 | S |
| 0.4 | robots.txt: `Disallow: /analytics/`; drop `Crawl-delay` for search bots | SFA-P1-1, BOTH-P1-2 | S |
| 0.5 | Owner access: enable the Search Console API + add the robot as Restricted on 4 properties; Bing API key; separate DA GA4 property; Cloudflare challenge on the apply pages | BOTH-P1-6/7, OPS-1 | owner, about 30 min |

## 1. Phase Two milestones (AUTO_SEO_GEO), each with staging, tests and owner approval as in Phase One
| Milestone | Delivers | Depends on | Est. |
|---|---|---|---|
| **S0** Spec sign-off | This audit approved; scope and automation policy confirmed | — | — |
| **S1** Foundation | Module registration, permissions, settings, tables (seo_urls, snapshots, issues, crawler_daily), URL inventory from sitemap + DB, admin "SEO" overview | Phase One foundation | 3–4 days |
| **S2** Technical monitor (L1) | Nightly sampled crawl + rules (§2 of the architecture), sitemap monitor, internal-link checker (would have caught DA-P0-1 on 16 Nov), log analytics, alerts and digest | S1 | 4–5 days |
| **S3** Search data | GSC + BWT connectors, daily delta store, URL inspection sampler, calculations (CTR gap, near page one, decay, cannibalisation, country) | S1 + owner access | 4–5 days |
| **S4** Opportunity register + change management | Ranked opportunities with evidence; change requests, versions, approval, rollback, 28/56-day measurement | S2, S3 | 4–5 days |
| **S5** AI layer | Intent classification, clustering, metadata/title proposals (L2/L3), internal-link proposals from candidate lists | S3, S4 | 3–4 days |
| **S6** Phase One integration | `SearchSignalProvider` for recommendations, `improve_existing` recommendations, CoursePublished → SEO post-publish check + IndexNow | S3, S5 | 3 days |
| **S7** Structured data + catalogue tools | Course/CourseInstance JSON-LD from DB (template change = L3 approval once), duplicate-slug and near-duplicate consolidation workbench (decisions L3) | S2 | 3–4 days |
| **S8** Hardening + go-live | Load caps, security pass, runbook, admin guide, pilot on one site, then the second | all | 3 days |

**Total about 6–7 weeks of development**, in the same milestone-by-milestone approval rhythm as Phase One.

## 2. Infrastructure and API costs (deliverable 15)
| Item | Cost | Note |
|---|---|---|
| Server | **$0 extra** | Uses the existing server and worker; low priority; at most 1 request per second crawl |
| Disk | about 0.5–1 GB a year per site | Estimate; depends on GSC row counts |
| Google Search Console API, URL Inspection, Bing Webmaster API, IndexNow | **free** (quotas apply) | — |
| PageSpeed Insights API | free with a key (25k requests a day) | optional |
| OpenAI | **under $5 a month per site** (estimate) | Inside the existing $2/day, $20/month budget per site |
| Third-party SEO tools (Ahrefs/Semrush) | not required | Optional, for backlinks only; none is assumed |

## 3. Security and operational risk register (deliverable 16)
| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| Automated SEO change harms rankings | Medium | High | L1/L2/L3 policy, freeze top pages, daily caps, versioned rollback, 28-day measurement |
| Crawler overloads production | Low | Medium | 1 request per second, off-peak, change-only snapshots, never crawl the prefixes, kill switch (pause) |
| GSC credentials or quota misuse | Low | Medium | Read-only scope, robot as Restricted user, keys in `.env`, quota-aware pulls |
| AI invents numbers or claims | Medium | High | Numbers injected, never generated; Phase One validators (no fees, dates, certificates, accreditation); human review L3 |
| Personal data leaks to AI | Low | High | Data policy guard (Phase One); lead data aggregated only |
| Scaled-content risk from bulk imports (DA +32k in 12 days) | **High (now)** | High | Owner decision on the import rate; Phase Two quality gate and indexing policy (L3) |
| Distributed scraper on DA apply pages | **High (now)** | Medium (load, data scraping) | Cloudflare challenge or rate rule (owner), already recommended on 17 Nov |
| Sister-module scope creep (social, content, market, lead) | Medium | Medium | Hard module boundaries; only gap lists handed over |
| Regression from site fixes (as DA-P0-1 after 16 Nov) | Medium | High | S2 internal-link monitor + staging crawl before every go-live |
