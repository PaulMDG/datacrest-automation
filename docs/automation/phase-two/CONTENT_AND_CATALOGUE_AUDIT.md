# Course catalogue and content assessment (deliverable 5) — 28 Nov 2026

All figures come from read-only SQL on `skills_connect` and `dataafrique_db`, the 28 Nov crawl, and the title-embedding scan (`evidence/sim-*.json`).

## Confirmed (V)
| Topic | SFA | DA |
|---|---|---|
| Published courses | 29,812 | 55,508 |
| Created in the last 12 months | about 22,000 (peak 5,065 in Jul 2026) | 55,508 (**50,463 in Nov 2026**, up to 5,783 a day) |
| Published courses sharing a slug (only one reachable) | 1,127 in 525 groups | 618 in 303 groups |
| Exact duplicate titles | 1,125 in 524 groups | 620 in 304 groups |
| Near-duplicate titles, same area (embedding similarity ≥ 0.95 / ≥ 0.92) | 954 / 1,734 courses | 1,911 / **8,412** courses |
| Typical similarity to the nearest other course in the area (median) | 0.77 | 0.88 |
| Same title on both brands | 580 titles (2 with identical text) | — |
| Meta description missing / over 160 characters / duplicated | 0 / 9 / 130 courses in 62 groups | 0 / 0 / 46 in 23 groups |
| Introduction under 400 characters | 1 | 1 |
| Average course text (introText) | 9,348 characters | 8,478 characters |
| `courseObjectives` / `targetAudience` columns | empty for every course (the content sits inside `introText`) | same |
| FAQ rows (AI generated) | 208,684 | 388,536 |
| Courses without any future date | 3 | 2 |
| Category pages with a generic title | 16 of 64 ("Kenya - Skills for Africa") | 0 |
| News articles | 2 | 0 |

**Examples of near-duplicates (V):**
- DA: "Digital Marketing" / "Digital Marketing Masterclass"; "Advanced Structural Health Monitoring" / "… Masterclass"; "Advanced AML/CFT Compliance" / "Advanced AML/CFT/CPF Compliance".
- SFA: "Operational Risk Monitoring Dashboards" / "Operational Risk Dashboards"; "Energy Transition Strategies for Oil & Gas Companies" / "… for Oil Companies".

**Data-quality slips (V):** "Em Emerging Banking Business Models Supervision Training Course" (DA). The duplicate slugs above are also an importer issue: a second course with the same title gets the same slug.

## Suspected — needs more evidence
| Suspicion | Why we think so | What would confirm it |
|---|---|---|
| **Keyword cannibalisation** across near-duplicates | 10k+ pages with near-identical titles in the same area | GSC queries where 2+ of our URLs get impressions (needs GSC) |
| **Generic, templated AI text** | Very high creation rate; identical page structure; FAQs generated in bulk | A sampled human review of about 50 pages per site; GSC impressions per page (pages with zero impressions after 90 days) |
| **Weak category pages** | Category pages are mostly long course lists (SFA median 8,340, DA 12,966 visible characters, largely titles) with little original guidance | GSC category-page performance; a content review |
| **Outdated topics** | Titles may name old software versions or years; not yet counted | A year/version regex pass + staff review |
| **Missing topical relationships** | Course pages link to the menu and similar lists, not to "next level" or "related skill" courses deliberately | An internal-link graph from a fuller crawl |
| **Inconsistent course facts** | Fees are standard per duration and venue; the mistyped-fee CSV from 21 Nov exists; certificates are mentioned in FAQs | Rule-based checks across fee, duration, FAQ and intro (Phase Two L1 job) |
| **Structured data inaccuracy** | Not present yet (no Course schema), so nothing wrong today | — |

## Consolidation and differentiation opportunities
1. **Duplicate slugs (about 1,700 courses):** decide per group — keep one and 301 the others, or rename. The decision list can be produced automatically. The change is **L3** (staff approve).
2. **Near-duplicates, similarity ≥ 0.95 (about 2,900 courses):** prime merge candidates. Prefer merging into the page with more impressions and links (needs GSC). Keep "Advanced" versions only where the content really differs.
3. **Similarity 0.92–0.95:** differentiate (audience, level, sector, outcomes) rather than merge.
4. **New courses from the import or AUTO_COURSE:** Phase One already blocks exact and close duplicates, and since 28 Nov flags meaning duplicates too. The Word-file import (thousands a day on DA) has **no such gate**. This is the single biggest content-quality lever.

## Content strengths (V)
- Every course has a long, structured introduction, modules, dates, fees, a brochure and FAQs, all server-rendered.
- Meta descriptions are now unique for more than 99.5% of courses and end cleanly (since 17–18 Nov).
- BreadcrumbList on every course and category page.
