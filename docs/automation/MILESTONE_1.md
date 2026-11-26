# Milestone 1 — Foundation (built on staging, awaiting review)

Branch `milestone-1-foundation`. Installed on the two isolated staging sites only (127.0.0.1:8096 SFA, :8097 DA).
Nothing on the live sites, live databases or the live crontab was changed. No AI call was made, and nothing was sent to Google.

## What exists now
| Part | Where | Notes |
|---|---|---|
| 10 new tables | `src/Database/Migrations/2026-11-26-120000_CreateAutomationFoundation.php` | Creates new tables only; `down()` drops only these (list in `Foundation/Support/Schema.php`). utf8mb4, InnoDB, UTC times, FKs only between the new tables. |
| Brand | `Foundation/Brand` | One row per site, written from the site's `.env` (`automation.*`) by `automation:install`. The publishing destination is never taken from AI output. |
| Module registry + entitlement | `Foundation/Modules` | Only `AUTO_COURSE` can be registered (future modules are refused). Local only: no licence server, no remote switch. |
| On/off rules | `ModuleGate` | *available* = installed + enabled for the brand + flag `auto_course.enabled`. *operational* = available and not paused (`automation.paused` emergency stop, `auto_course.paused`, or entitlement paused). Viewing needs available; AI, jobs and changes need operational. |
| Permissions | `Foundation/Auth/PermissionService` | 7 permissions (`auto_course.view` … `.settings`, plus `auto_course.*`). Nobody has any until granted. Only staff accounts (userType 1/4) can be granted one. |
| Settings | `Foundation/Settings` | Defaults in `Config/Automation.php`; saved values override per brand. All features start OFF, publishing mode `review`. No prices or budgets are assumed. `system.*` keys are internal (heartbeat, alert markers). |
| AI client | `Foundation/Ai` | `AiClient` → `OpenAiProvider` (Chat Completions, `json_schema` strict). Per call: personal-data/credential check → model from `ai.models` → budget reservation → call (retries 429/5xx/timeouts with backoff, honours Retry-After, never retries `insufficient_quota`) → JSON decoded and re-validated against the schema → usage row with tokens and cost. Prompts and answers are not stored in the usage log. |
| Budget | `BudgetGuard` | Daily and monthly caps (`ai.budget.daily_usd`, `.monthly_usd`) are checked BEFORE each call. Each call reserves its worst-case cost under a MySQL lock, so parallel workers cannot overspend together. Days and months follow Africa/Nairobi. Alerts are sent once each at 50/80/95/100 %. With no budget or no price set, AI calls are refused. |
| Job queue + worker | `Foundation/Jobs` | `FOR UPDATE SKIP LOCKED` claim, lease + stale-lease recovery, idempotency key per brand, retries with exponential backoff, dead-letter, cancel/retry. A paused module, a reached budget or an emergency stop puts jobs back without using up an attempt. The worker uses a lock file, so overlapping cron runs do not collide. |
| Audit log | `Foundation/Audit` | Every setting, permission, module and brand change is logged. Secret-looking values are masked. |
| Outbox | `Foundation/Events/Outbox` | Written in the caller's transaction; event ids are UUIDs; 90-day purge. No consumers (Phase One). |
| Notifications | `Foundation/Notify/Notifier` | Uses the site's own `EmailService`. Recipients come from `notify.recipients`. At most one e-mail per notice type per hour; held-back notices are counted. |
| Health | `Foundation/Health`, `automation:health [--live]` | Read-only. Checks tables, brand, module state, AI configuration, budget, worker heartbeat, queue and emergency stop. The Google checks arrive in M4; until then use `bin/drive-check.php`. |
| Admin status page | `/admin/automation` | Read-only. Filters run in order: site `adminauth` → `csrf` → `automation:auto_course.view`. Responses: not logged in → login page; module off → 404; no permission → 403. |

## Commands (run in the site's `core/` as www-data with php8.5)
```
php8.5 spark automation:install                                  # tables + brand + AUTO_COURSE (stays OFF); safe to repeat
php8.5 spark automation:health [--live]
php8.5 spark automation:permission known|list|grant <userID> <perm>|revoke <userID> <perm>
php8.5 spark automation:setting list|get <key>|set <key> '<json>'|reset <key>
php8.5 spark automation:module status|enable|disable|pause|resume AUTO_COURSE|stop|start
php8.5 spark automation:work [--max-seconds 55] [--max-jobs 50] [--quiet]
```
Cron line for when the module goes live (the owner installs it; not installed anywhere yet):
`* * * * * cd /var/www/<site>/core && /usr/bin/php8.5 spark automation:work --max-seconds 55 --quiet >> writable/logs/automation-worker.log 2>&1`

## Site changes (staging copies only; each has a `.pre-automation` backup next to it)
| File | Change |
|---|---|
| `app/Config/Autoload.php` | `'Datacrest\Automation' => '/var/www/datacrest-automation/src'` |
| `app/Config/Filters.php` | alias `'automation' => \Datacrest\Automation\Filters\AutomationFilter::class` |
| `app/Config/Routes.php` | `\Datacrest\Automation\Config\AutomationRoutes::register($routes);` after the admin group. The module deliberately has no auto-discovered `Config/Routes.php`. |
| `.env` | `automation.brandCode / brandName / domain / baseURL / scheduler / timezone` (no secrets) |

## Verified
- 61 PHPUnit tests (227 assertions) against `auto_test`, all with mocked OpenAI and mail. They cover:
  - migrations and their rollback (a non-automation table survives the rollback);
  - settings, audit and redaction; brand isolation;
  - permissions, including the staff-only and wildcard rules;
  - every gate layer and the emergency stop;
  - the queue: priority, delay, SKIP LOCKED with a second DB connection, backoff, dead, retry, release, stale lease, cancel;
  - worker outcomes;
  - the AI client: cost, schema rejection, invalid JSON, personal data blocked, missing price or budget, daily cap, Nairobi day boundary, in-flight reservations, per-brand budgets, network-error cost, alerts once per threshold, emergency stop;
  - the OpenAI provider: strict schema request, 429 with Retry-After, retries giving up, quota not retried, key never in errors, refusal and truncation, real network refused in tests;
  - outbox, notifier throttling and health.
- Staging SFA + DA: install, health, permission grant (a non-staff user was refused), bad JSON refused, a ping job processed by the worker, heartbeat shown by health.
- HTTP on staging SFA:
  - not logged in → 302 to the login page;
  - module off → 404;
  - enabled, with permission → 200;
  - staff without permission → 403;
  - trainer account → 302;
  - disabled again → 404;
  - the public homepage is unaffected.
- The live DBs `skills_connect` and `dataafrique_db` have 0 automation tables.

## Rollback (staging now, live later)
`php8.5 spark automation:module disable AUTO_COURSE`: the page returns 404 and jobs wait.
`php8.5 spark automation:uninstall --all --yes` drops only the automation tables (corrected in M6). Never use `spark migrate:rollback` for the module: it rolls back by batch, ignores `-n`, and can undo the site's own migrations (see MILESTONE_6.md).
To finish, restore the four `.pre-automation` files.

## Decisions taken (change if you disagree)
- No price list or budget is built in. AI stays refused until an admin sets `ai.prices` from OpenAI's price page and sets daily and monthly budgets.
- Default model map is `{"default": "gpt-4o-mini"}` (the model the sites already use). Per-task models are set in M2/M3.
- A reached budget puts jobs back in the queue for up to 1 h at a time; it does not fail them.
- Network errors with an unknown outcome are charged at the reserved worst-case cost. This is conservative.
