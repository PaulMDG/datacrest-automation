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
}
