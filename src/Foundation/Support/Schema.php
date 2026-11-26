<?php

namespace Datacrest\Automation\Foundation\Support;

/** The automation tables (drop order: children first). Shared by the migration, health check and tests. */
final class Schema
{
    public const FOUNDATION_TABLES = [
        'automation_job_attempts',
        'automation_jobs',
        'automation_module_entitlements',
        'automation_modules',
        'automation_brands',
        'automation_settings',
        'automation_user_permissions',
        'automation_audit_logs',
        'automation_event_outbox',
        'ai_usage_logs',
    ];

    /** Milestone 2 (AUTO_COURSE recommendations), drop order. */
    public const AUTO_COURSE_M2_TABLES = [
        'course_recommendation_history',
        'course_recommendations',
        'course_catalogue_index',
    ];

    /** @return list<string> every automation table */
    public static function all(): array
    {
        return [...self::FOUNDATION_TABLES, ...self::AUTO_COURSE_M2_TABLES];
    }
}
