<?php

namespace Datacrest\Automation\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Per-site settings for the automation module.
 *
 * Brand values come from the site's .env (`automation.brandCode = SFA` etc.); nothing here is a secret.
 * The OpenAI key is read from the environment only (automation.openaiApiKey, falling back to the site's
 * existing OPENAI_API_KEY) and is never stored in the database, shown in full, or logged.
 */
class Automation extends BaseConfig
{
    /** Brand this install belongs to ('' = not configured → the module stays off). */
    public string $brandCode = '';

    public string $brandName = '';

    public string $domain = '';

    public string $baseURL = '';

    public string $timezone = 'Africa/Nairobi';

    /** 'schedulekeeper' (SFA), 'coursescheduler' (DA), 'comcentres' (Macskills .com) or 'nairobiweekly' (Macskills .org). */
    public string $scheduler = '';

    /** Optional read-only view of the OTHER brand's titles for cross-brand similarity (its DB name; needs a SELECT grant). */
    public string $crossBrandCode = '';

    public string $crossBrandDatabase = '';

    /**
     * Milestone 4 publishing destination — trusted configuration only (never from AI output or the settings page).
     *   googleUploadMode  'service_account' (robot uploads into a Shared Drive folder) or 'oauth_owner' (owner sign-in, drive.file)
     *   generatedFolderId the "AI generated courses" Drive folder; the importer must scan it (Config\CourseImport::$extraFolderIds)
     *   googleKeyFile     robot key path; '' = the path the site's course import already uses (Config\CourseImport::$keyFile)
     *   googleSecretsDir  where bin/google-oauth-setup.php keeps the owner sign-in (outside web roots and Git)
     */
    public string $googleUploadMode = '';

    public string $generatedFolderId = '';

    public string $googleKeyFile = '';

    public string $googleSecretsDir = '/etc/datacrest-automation';

    public string $openaiApiKey = '';

    public string $openaiBaseUrl = 'https://api.openai.com/v1';

    /** Seconds per OpenAI request before giving up (each retry gets the same). */
    public int $openaiTimeout = 90;

    /** Transport retries for 429/5xx/timeouts. */
    public int $openaiMaxRetries = 3;

    /**
     * AUTO_SEO_GEO crawler statistics: this site's Apache access log ("combined" format). automation:seo logs reads the
     * rotated file of yesterday ("<file>.1", or ".1.gz"). Empty = crawler statistics off. Trusted configuration (.env only).
     */
    public string $seoAccessLog = '';

    /**
     * Default setting values. Anything saved in automation_settings overrides these per brand.
     * Every feature starts OFF; publishing defaults to review mode. No prices or budgets are assumed:
     * until an administrator sets them, AI calls are refused.
     *
     * @var array<string, mixed>
     */
    public array $defaults = [
        // Global emergency stop: workers claim nothing, AI calls are refused.
        'automation.paused' => false,

        // AUTO_COURSE feature flags.
        'auto_course.enabled'                   => false,
        'auto_course.paused'                    => false,
        'auto_course.scheduled_recommendations' => false,
        'auto_course.auto_queue_on_approval'    => false,
        'auto_course.publishing_mode'           => 'review', // review | controlled_auto | manual
        'auto_course.embeddings'                => false,

        // AUTO_SEO_GEO (Phase Two). Off until enabled; S1 only reads the site's sitemap and its own tables.
        'auto_seo_geo.enabled'            => false,
        'auto_seo_geo.paused'             => false,
        'auto_seo_geo.inventory.schedule' => false, // automation:seo inventory --scheduled runs only when this is on
        'auto_seo_geo.crawl.schedule'     => false, // automation:seo crawl --scheduled (nightly check) runs only when this is on
        'auto_seo_geo.crawl.courses_per_run' => 200, // courses checked per night, least recently checked first (all main pages + areas always)
        'auto_seo_geo.crawl.delay_ms'     => 1000,  // pause between requests
        'auto_seo_geo.crawl.link_checks'  => 300,   // unknown internal link targets checked per run
        'auto_seo_geo.duplicates.schedule'       => false, // automation:seo duplicates --scheduled (weekly) runs only when this is on
        'auto_seo_geo.duplicates.min_similarity' => 0.95,  // title meaning similarity for "same meaning" groups (same area)
        'auto_seo_geo.changes.enabled'      => false, // S4: approvers may apply approved duplicate decisions to the website (undo always works)
        'auto_seo_geo.changes.daily_cap'    => 100,   // courses unpublished per day at most (all change sets together)
        'auto_seo_geo.changes.cooldown_days' => 28,   // a course changed by S4 is not changed again within this many days

        // AI: model per task ("default" used when a task has no entry). Prices/budgets must be set by an admin.
        'ai.models'             => ['default' => 'gpt-4o-mini'],
        'ai.prices'             => [], // {"model": {"input_per_1m": 0.15, "output_per_1m": 0.60}}
        'ai.budget.daily_usd'   => null,
        'ai.budget.monthly_usd' => null,
        'ai.budget.alert_pcts'  => [50, 80, 95, 100],

        // AUTO_COURSE recommendations (Milestone 2). Brand texts/lists are set by an admin; empty = not used.
        'auto_course.brand.writing_guidelines'      => '',
        'auto_course.brand.audiences'               => [],
        'auto_course.brand.priority_industries'     => [],
        'auto_course.priority_areas'                => [],   // facultyIDs looked at first in gap discovery
        'auto_course.avoid_areas'                   => [],   // facultyIDs never recommended for
        'auto_course.durations'                     => [5, 10],
        'auto_course.limits.recommendations_per_day' => 50,
        'auto_course.limits.max_per_request'        => 10,
        'auto_course.scoring.weights'               => ['catalogue_gap' => 30, 'industry_relevance' => 25, 'professional_relevance' => 20, 'originality' => 15, 'feasibility' => 10],
        'auto_course.duplicates.thresholds'         => ['duplicate' => 0.85, 'possible' => 0.65, 'related' => 0.45, 'other_area_extra' => 0.07],
        'auto_course.require_reject_reason'         => false,
        'auto_course.schedule.every_days'           => 7,
        'auto_course.schedule.per_run'              => 5,
        'auto_course.generation.est_tokens'         => ['in' => 4000, 'out' => 6000],

        // AUTO_COURSE generation (Milestone 3).
        'auto_course.limits.generations_per_day'    => 10,
        'auto_course.publishing.as_is'              => false, // publish as generated: no AI revisions, no review (safety checks still hold a course)
        'auto_course.content.avoid_words'           => [],  // words never allowed in course content (checked, e.g. ["Kenya"])
        'auto_course.title_list.enabled'            => true, // titles added by staff are queued automatically, within the daily limit
        'auto_course.generation.max_revisions'      => 2,   // automatic AI revisions per course
        'auto_course.generation.max_manual_revisions' => 3, // staff-requested AI revisions per course
        'auto_course.quality.threshold'             => 85,
        'auto_course.quality.weights'               => ['relevance' => 25, 'structure' => 20, 'practical' => 20, 'originality' => 15, 'writing' => 10, 'seo' => 10],
        'auto_course.specialist_topics'             => \Datacrest\Automation\Modules\AutoCourse\Generate\ContentValidator::DEFAULT_SPECIALIST,
        'auto_course.content.style'                 => [],  // overrides of ContentStyle::DEFAULT (e.g. DA: objectives_label "Course Objectives")

        // AUTO_COURSE publishing (Milestone 4). Off until an administrator turns it on.
        'auto_course.publishing.enabled'       => false,
        'auto_course.publishing.auto_send'     => false, // review mode: send as soon as content is approved
        'auto_course.publishing.stall_minutes' => 90,    // alert when the importer has not listed an upload by then
        'auto_course.publishing.min_dates'     => 1,     // upcoming dates required for "Published"
        'auto_course.publishing.verify_page'   => true,  // load the public course page as part of the checks

        // Notifications.
        'notify.recipients' => [],
        'notify.digest'     => 'off', // off | daily | weekly (Mondays); sent by automation:digest

        // Jobs.
        'jobs.lease_seconds'        => 300,
        'jobs.default_max_attempts' => 3,
    ];

    /**
     * Job type → handler class. Modules add their own types in later milestones.
     *
     * @var array<string, class-string>
     */
    public array $jobHandlers = [
        'automation.ping'       => \Datacrest\Automation\Foundation\Jobs\Handlers\PingHandler::class,
        'auto_course.recommend' => \Datacrest\Automation\Modules\AutoCourse\Jobs\RecommendHandler::class,
        'auto_course.generate'  => \Datacrest\Automation\Modules\AutoCourse\Jobs\GenerateHandler::class,
        'auto_course.upload'    => \Datacrest\Automation\Modules\AutoCourse\Jobs\UploadHandler::class,
        'auto_course.live_edit' => \Datacrest\Automation\Modules\AutoCourse\Jobs\LiveEditHandler::class,
        'auto_seo_geo.inventory' => \Datacrest\Automation\Modules\AutoSeo\Jobs\InventoryHandler::class,
        'auto_seo_geo.crawl'     => \Datacrest\Automation\Modules\AutoSeo\Jobs\CrawlHandler::class,
        'auto_seo_geo.duplicates' => \Datacrest\Automation\Modules\AutoSeo\Jobs\DuplicatesHandler::class,
    ];

    public function __construct()
    {
        parent::__construct();

        if ($this->openaiApiKey === '') {
            $this->openaiApiKey = (string) (getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? ''));
        }
    }
}
