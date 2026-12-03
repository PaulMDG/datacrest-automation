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

    /** Milestone 3 (generation), drop order. */
    public const AUTO_COURSE_M3_TABLES = [
        'course_generation_history',
        'course_validation_results',
        'course_generation_versions',
        'course_generations',
    ];

    /** Milestone 4 (publishing), drop order. */
    public const AUTO_COURSE_M4_TABLES = [
        'course_publications',
    ];

    /** Embeddings for "same meaning" duplicate checks (added 2026-11-28), drop order. */
    public const AUTO_COURSE_M7_TABLES = [
        'course_title_embeddings',
    ];

    /** List of course titles staff want written (added 2026-12-01), drop order. */
    public const AUTO_COURSE_M8_TABLES = [
        'course_title_requests',
    ];

    /** AI edits of courses already on the website (added 2026-12-03), drop order. */
    public const AUTO_COURSE_M9_TABLES = [
        'course_live_edits',
    ];

    /** AUTO_SEO_GEO milestone S1 (Phase Two), drop order. */
    public const AUTO_SEO_S1_TABLES = [
        'seo_issues',
        'seo_page_snapshots',
        'seo_crawler_daily',
        'seo_crawl_runs',
        'seo_urls',
    ];

    /** AUTO_SEO_GEO milestone S7 (duplicate-course workbench), drop order. */
    public const AUTO_SEO_S7_TABLES = [
        'seo_dup_pairs',
        'seo_dup_groups',
    ];

    public const AUTO_SEO_S4_TABLES = [
        'seo_redirects',
        'seo_change_versions',
        'seo_change_requests',
    ];

    /** @return list<string> every automation table */
    public static function all(): array
    {
        return [...self::FOUNDATION_TABLES, ...self::AUTO_COURSE_M2_TABLES, ...self::AUTO_COURSE_M3_TABLES, ...self::AUTO_COURSE_M4_TABLES,
            ...self::AUTO_COURSE_M7_TABLES, ...self::AUTO_COURSE_M8_TABLES, ...self::AUTO_COURSE_M9_TABLES, ...self::AUTO_SEO_S1_TABLES, ...self::AUTO_SEO_S7_TABLES, ...self::AUTO_SEO_S4_TABLES];
    }
}
