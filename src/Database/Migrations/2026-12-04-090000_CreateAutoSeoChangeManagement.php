<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * AUTO_SEO_GEO milestone S4: versioned change management. New tables only.
 *  seo_change_requests  one row per applied change set (for example one approved duplicate group), with who and when
 *  seo_change_versions  one row per atomic change with the before and after values, so it can be undone
 *  seo_redirects        URL rules the site honours for course addresses that no longer have a published course (301 or 410)
 *
 * The only change to the sites' own tables is courses.status (1 → 0 on apply, 0 → 1 on undo), always through a version row.
 */
class CreateAutoSeoChangeManagement extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_change_requests (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code    VARCHAR(16)  NOT NULL,
            source        VARCHAR(20)  NOT NULL,            -- dup_group
            source_id     BIGINT UNSIGNED NULL,
            level         VARCHAR(4)   NOT NULL DEFAULT 'L3',
            summary       VARCHAR(500) NOT NULL,
            status        VARCHAR(12)  NOT NULL,            -- applied | reverted
            approved_by   INT          NULL,
            approved_at   DATETIME     NULL,
            applied_by    INT          NOT NULL,
            applied_at    DATETIME     NOT NULL,
            reverted_by   INT          NULL,
            reverted_at   DATETIME     NULL,
            revert_note   VARCHAR(500) NULL,
            checks        JSON         NULL,                -- last address check (path => expected, got)
            checked_at    DATETIME     NULL,
            KEY ix_status (brand_code, status, applied_at),
            KEY ix_source (brand_code, source, source_id)
        ) {$o}");
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_change_versions (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            request_id  BIGINT UNSIGNED NOT NULL,
            brand_code  VARCHAR(16)  NOT NULL,
            seq         SMALLINT     NOT NULL,
            target      VARCHAR(12)  NOT NULL,              -- course | redirect
            target_id   BIGINT UNSIGNED NOT NULL,           -- courseID or seo_redirects.id
            path        VARCHAR(300) NOT NULL,              -- the address concerned, e.g. /course/x
            action      VARCHAR(12)  NOT NULL,              -- unpublish | redirect | gone
            before_json JSON         NULL,
            after_json  JSON         NOT NULL,
            status      VARCHAR(12)  NOT NULL,              -- applied | reverted
            created_at  DATETIME     NOT NULL,
            reverted_at DATETIME     NULL,
            KEY ix_request (request_id, seq),
            KEY ix_target (brand_code, target, target_id)
        ) {$o}");
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_redirects (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code  VARCHAR(16)  NOT NULL,
            from_slug   VARCHAR(250) NOT NULL,
            code        SMALLINT     NOT NULL,              -- 301 | 410
            to_slug     VARCHAR(250) NULL,
            request_id  BIGINT UNSIGNED NOT NULL,
            active      TINYINT      NULL DEFAULT 1,        -- 1 = active, NULL = removed (so only one active rule per address)
            created_at  DATETIME     NOT NULL,
            removed_at  DATETIME     NULL,
            UNIQUE KEY ux_active (brand_code, from_slug, active),
            KEY ix_to (brand_code, to_slug, active)
        ) {$o}");
    }

    public function down(): void
    {
        // Dropping these tables while changes are applied would leave courses unpublished with no redirect and no way back.
        if ($this->db->tableExists('seo_change_requests', false)
            && (int) $this->db->query("SELECT COUNT(*) n FROM seo_change_requests WHERE status = 'applied'")->getRow('n') > 0) {
            throw new \RuntimeException('Applied SEO changes exist: undo them first (Admin → Automation → SEO → Changes, or automation:seo changes undo ID).');
        }
        foreach (Schema::AUTO_SEO_S4_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
