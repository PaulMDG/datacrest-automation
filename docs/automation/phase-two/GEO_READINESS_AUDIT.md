# GEO (AI-search) readiness assessment (deliverable 8) — 28 Nov 2026

## 1. What the official guidance says (reviewed 28 Nov 2026)
| Provider | Guidance | Source |
|---|---|---|
| Google | AI Overviews and AI Mode need **no special optimisation, files or markup**. A page must be indexed and eligible for a snippet. "SEO is still SEO". Original, non-commodity content. Mass variations of pages to target AI answers can count as **scaled content abuse**. `Google-Extended` controls training and grounding for other Google AI products and **does not affect Search inclusion**. AI-feature traffic is reported in GSC Performance → Web. | [AI features and your website](https://developers.google.com/search/docs/appearance/ai-features), [Optimizing for generative AI features](https://developers.google.com/search/docs/fundamentals/ai-optimization-guide.md.txt), [Generative AI controls](https://developers.google.com/search/docs/fundamentals/gen-ai-controls) |
| OpenAI | **OAI-SearchBot** = ChatGPT search (block it and you leave ChatGPT search answers). **GPTBot** = training. **ChatGPT-User** = fetches on a user's request (robots rules may not apply). Each is controlled separately. | [Overview of OpenAI crawlers](https://developers.openai.com/api/docs/bots), [Publishers FAQ](https://help.openai.com/en/articles/12627856) |
| Anthropic | **ClaudeBot** = training. **Claude-SearchBot** = search quality. **Claude-User** = user-requested fetches. Crawl-delay is honoured. | [Anthropic crawler help page](https://support.claude.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler) |
| Bing / Copilot | robots.txt controls crawling, not indexing; NOINDEX / NOARCHIVE / NOCACHE control Copilot use. Bing recommends **IndexNow**, sitemaps and crawlable links. Crawl-delay is honoured, but **Crawl Control in Bing Webmaster Tools is preferred**. | [Bing Webmaster Guidelines](http://www.bing.com/webmasters/help/webmaster-guidelines-30fba23a), [Crawl Control](http://www.bing.com/webmasters/help/crawl-control-55a30303), [Bing blog, June 2025](https://blogs.bing.com/webmaster/2025/6/Start-Using-Bing-Webmaster-Tools-to-Improve-Your-Site-Visibility/) |

**Therefore:**
- **Established practice:** crawlability, indexing, unique useful content, correct structured data and clear entity facts.
- **Experimental** (no promised effect): llms.txt, "AI-friendly" rewrites, answer-engine prompt testing. It is reported here as experimental and never sold as a ranking lever.

## 2. Readiness scorecard
| Area | SFA | DA | Class |
|---|---|---|---|
| Crawl access for search and answer bots | **Good**: Googlebot, Bingbot, OAI-SearchBot, Claude-SearchBot and Applebot allowed; training bots blocked by Cloudflare's managed list (`ai-train=no`) — a legitimate business choice that does not remove the sites from AI search. **But** `Crawl-delay: 10` slows Bing, Claude and Applebot, and redirects waste most of the crawl (BOTH-P1-1/2) | Same, plus the `/default/` 404 navigation (DA-P0-1) | V |
| Actual answer-engine crawling (27 Nov) | OAI-SearchBot 15,283, Claude-SearchBot 13,786, ChatGPT-User 126 (real user fetches) | OAI-SearchBot **13**, Claude-SearchBot 12,203, ChatGPT-User 1 | V (UA claimed) |
| Institutional identity | Name, Nairobi HQ, contact details; **no** founding year, registration or named leadership. EducationalOrganization schema on one page only | "Since 2011"; Organization schema on every page, but no address, foundingDate or contactPoint; an invalid twitter handle | V |
| Trainer expertise | "Qualified trainers and subject experts" — no named trainers or biographies | No named trainers | V |
| Verified accreditation | None stated. Pages mention ISO standards as **course topics**, not as accreditation (correct) | Same | V |
| Course facts completeness | Strong: duration, dates per city, fees, modules, FAQs, brochure | Strong, the same | V |
| Factual consistency | FAQs say a certificate is given (consistent with the owner's statement); no automated consistency check across about 600k FAQ answers | Same | V / I |
| Answer-oriented content | FAQ blocks on every course ("Questions people ask") | Same, but no FAQPage markup | V |
| Structured data | FAQPage, BreadcrumbList; **no Course** | Organization, BreadcrumbList; no FAQPage, no Course | V |
| Topical authority / original resources | 2 news posts; no guides, research or case studies | 0 articles | V |
| External references and mentions | Not measured (no backlink or brand-mention tool) | Not measured; in Nov a web search for the brand returned no DA results | A |
| llms.txt | Present; links point to `/ke/` (non-canonical) | Same | V |

## 3. Recommendations
**Established (do these):**
1. Fix P0 crawl and canonical issues first; nothing else matters if pages are not indexed.
2. Course structured data from the database (no AI-invented facts). FAQPage on DA.
3. A verified "About / Accreditation / Our trainers" fact set from the owner: registration, years, real trainer profiles, real client sectors. Put it in visible text and in Organization schema (address, foundingDate, contactPoint, sameAs).
4. Reduce near-duplicate pages (CONTENT §4). Duplicated, mass-produced pages are exactly what Google warns about for AI features.
5. Internal links to canonical URLs; remove `Crawl-delay` for search bots; IndexNow for new courses.

**Experimental (measure, do not promise):**
6. Keep llms.txt but fix its links. A monthly, documented test panel of about 20 real buyer questions per site in ChatGPT search, Copilot, Perplexity and Google AI Mode, recording whether and how each brand is cited (a manual log, not an API scrape).
7. Citation-worthy resources: a few deep, original guides per priority area (e.g. "How M&E frameworks differ for donor-funded projects in East Africa"), written or approved by real experts. AUTO_CONTENT territory — out of scope for Phase Two apart from the gap list.
