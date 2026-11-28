# Phase One integration assessment (deliverable 9, brief §1 and §8) — 28 Nov 2026

## 1. What exists and can be reused as is (V)
| Component (repo `/var/www/datacrest-automation`, live release `releases/2026-11-28`) | Reuse in AUTO_SEO_GEO |
|---|---|
| **Brand config + Container** (`Config/Automation`, `Foundation/Container`): per-site `.env`, brand code, timezone, DB | The same; Phase Two runs per brand |
| **Module registry + entitlements** (`Foundation/Modules`, `automation_modules`): today only `AUTO_COURSE` can register | Add `AUTO_SEO_GEO` to `ModuleRegistry::KNOWN` (one line, authorised); per-brand enable/pause works unchanged |
| **Permissions** (`automation_user_permissions`, filter `automation:<perm>`) | New permissions `auto_seo.view`, `.audit`, `.approve`, `.settings` |
| **Settings** (`automation_settings`, `SettingsSchema`, Settings page) | New fields in their own group |
| **Job queue + worker** (`automation_jobs`, `automation:work` every minute, leases, retries, dead jobs, concurrency-tested) | Crawl batches, GSC pulls and analysis run as jobs; no new cron daemon |
| **AI client** (`AiClient`: data policy, budget reservation, usage log, JSON-schema validation) + **embeddings** (`TitleEmbeddings`, live since 28 Nov) | Query-intent classification, clustering, proposals; one shared budget per brand |
| **Duplicate detector** (5 layers incl. meaning) + `course_catalogue_index` + `course_title_embeddings` | Cannibalisation, consolidation candidates, "query has no page" matching |
| **Event outbox** (`automation_event_outbox`: CourseRecommendationCreated/Approved, CourseGenerated, CourseValidated, CourseApproved, CourseUploaded, CoursePublished …) | `CoursePublished` → schedule an SEO check of the new page plus an IndexNow ping |
| **Google auth** (`ServiceAccountAuth`, `OAuthOwnerAuth`, `GoogleHttp`) | Search Console API with the same robot (new scope `webmasters.readonly`) |
| **Audit log, notifier, digest e-mail, health, uninstaller** | The same, with new sections |
| **Admin UI pattern** (Overview / pipeline / settings / audit; "AI Courses" menu item, permission-aware) | An "SEO" menu item, same layout |
| Site side: `CourseMetaWriter`, breadcrumb helpers, FAQ queue, `Sitemap.php`, `LlmsTxt.php`, `ValidCountryPrefix` | Read and validated by Phase Two; changes only via L2/L3 change requests |

Cron today (www-data):
- worker every minute;
- publish monitor at :05/:20/:35/:50;
- index at 00:15 / 00:20;
- digest at 04:00;
- the site's own import every 15 minutes, FAQ jobs, schedule maintenance and brochures;
- root: backup at 02:00.

Phase Two needs **no new cron line**: its jobs are queued by `automation:seo --schedule` from the existing nightly index run, or by one new daily line if preferred.

## 2. How the Recommended Courses engine works today (V)
`RecommendationService` asks the AI for ideas for an area, using only **catalogue evidence**:
- the area profile;
- the gaps;
- the brand priorities.

The `OpportunityScorer` then weighs relevance, novelty (duplicate check), feasibility and priority. `evidence_type` is currently `catalogue` only. The architecture already reserved `market` for a future `ScoringSignalProvider` interface (ARCHITECTURE §9).

## 3. The search intelligence provider (design, not built)
```
interface ScoringSignalProvider {        // Phase One reserved; first implementation = SearchSignalProvider
  public function key(): string;          // 'search'
  public function forArea(int $areaId): array;          // area demand signals (below)
  public function forTitle(string $title, int $areaId): array; // title-level signals
}
```
**SearchSignalProvider** reads only Phase Two tables filled from GSC (no AI, no estimates):

| Signal | Use in recommendations |
|---|---|
| Impressions and clicks per area (28/90 days) and trend | Area demand weight; a "priority area" suggestion for staff |
| **Queries with impressions but no matching course** (embedding match < 0.80 to every course title) | Seeds for new course ideas: the prompt gets real query text as quoted data |
| Country distribution of impressions | Shown as context; it does not change fees or venues |
| Cannibalisation flag for a title | Penalty in novelty; warning "competes with course X for query Y" |
| Existing course ranking 8–20 for the target query | **Suggest improving course X instead of a new course**, a new recommendation type `improve_existing` |
| Declining course pages in the area | "Refresh X" suggestions |

**Rules:**
- No search volumes are invented. If GSC has no data for an area, the signal is `null` and the score falls back to catalogue evidence exactly as today.
- Every recommendation shows its evidence: "234 impressions / 28 days for 'x', no matching course".
- `evidence_type` becomes `catalogue+search`.
- The provider is optional and pluggable, so AUTO_COURSE keeps working with it off.

## 4. Gaps found in Phase One relevant to SEO
1. The **Word-file import** (the site's existing pipeline) posts thousands of courses without the Phase One duplicate gate (DA +32k in 12 days). An SEO quality gate should apply to *all* new courses, not only AI ones. This is an **owner decision**.
2. AUTO_COURSE's publish checks verify the title, area, dates and that the page loads. They do not check the canonical, the indexability, or whether the page links to `/default/` 404s. Phase Two should add an SEO post-publish check on `CoursePublished`.
