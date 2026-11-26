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

    /** 'schedulekeeper' (SFA) or 'coursescheduler' (DA). */
    public string $scheduler = '';

    public string $openaiApiKey = '';

    public string $openaiBaseUrl = 'https://api.openai.com/v1';

    /** Seconds per OpenAI request before giving up (each retry gets the same). */
    public int $openaiTimeout = 90;

    /** Transport retries for 429/5xx/timeouts. */
    public int $openaiMaxRetries = 3;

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

        // AI: model per task ("default" used when a task has no entry). Prices/budgets must be set by an admin.
        'ai.models'             => ['default' => 'gpt-4o-mini'],
        'ai.prices'             => [], // {"model": {"input_per_1m": 0.15, "output_per_1m": 0.60}}
        'ai.budget.daily_usd'   => null,
        'ai.budget.monthly_usd' => null,
        'ai.budget.alert_pcts'  => [50, 80, 95, 100],

        // Notifications.
        'notify.recipients' => [],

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
        'automation.ping' => \Datacrest\Automation\Foundation\Jobs\Handlers\PingHandler::class,
    ];

    public function __construct()
    {
        parent::__construct();

        if ($this->openaiApiKey === '') {
            $this->openaiApiKey = (string) (getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? ''));
        }
    }
}
