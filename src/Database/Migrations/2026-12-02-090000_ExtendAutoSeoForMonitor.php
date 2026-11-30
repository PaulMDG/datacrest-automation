<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * AUTO_SEO_GEO milestone S2 (technical monitor): crawl bookkeeping on the module's own S1 tables.
 * Adds columns only to seo_urls and seo_crawl_runs (module tables); nothing in the sites' tables changes.
 */
class ExtendAutoSeoForMonitor extends Migration
{
    public function up(): void
    {
        if (! $this->has('seo_urls', 'last_crawled_at')) {
            $this->db->query('ALTER TABLE seo_urls
                ADD COLUMN last_crawled_at DATETIME NULL AFTER last_seen_at,
                ADD COLUMN last_status SMALLINT NULL AFTER last_crawled_at,
                ADD COLUMN last_snapshot_id BIGINT UNSIGNED NULL AFTER last_status,
                ADD KEY ix_crawl (brand_code, status, url_type, last_crawled_at)');
        }
        if (! $this->has('seo_crawl_runs', 'state')) {
            // Work list and progress of a crawl that runs in short steps (one worker job per step).
            $this->db->query('ALTER TABLE seo_crawl_runs ADD COLUMN state JSON NULL AFTER stats');
        }
    }

    /** Asks the database itself: CodeIgniter caches column lists per connection, which is stale after a rollback in the same process. */
    private function has(string $table, string $column): bool
    {
        return (int) $this->db->query('SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column])->getRow('n') > 0;
    }

    public function down(): void
    {
        if ($this->has('seo_urls', 'last_crawled_at')) {
            $this->db->query('ALTER TABLE seo_urls DROP KEY ix_crawl, DROP COLUMN last_crawled_at, DROP COLUMN last_status, DROP COLUMN last_snapshot_id');
        }
        if ($this->has('seo_crawl_runs', 'state')) {
            $this->db->query('ALTER TABLE seo_crawl_runs DROP COLUMN state');
        }
    }
}
