<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * AUTO_SEO_GEO milestone S7: duplicate-course workbench. New tables only; the sites' own tables are only read.
 *  seo_dup_groups  one row per duplicate group (same slug, or same meaning within an area) with the staff decision
 *  seo_dup_pairs   similar-title pairs found by the current search run (working table, replaced every run)
 */
class CreateAutoSeoCatalogueTools extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_dup_groups (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code      VARCHAR(16)  NOT NULL,
            kind            VARCHAR(8)   NOT NULL,          -- slug | meaning
            group_key       VARCHAR(300) NOT NULL,          -- slug, or m:<lowest courseID> for meaning groups
            area_id         INT          NULL,
            size            SMALLINT     NOT NULL,
            max_similarity  DECIMAL(5,4) NULL,
            members_hash    CHAR(40)     NOT NULL,          -- sha1 of the sorted course IDs (to notice membership changes)
            facts           JSON         NOT NULL,          -- per course: id, title, slug, created, modified, dates, applications, reachable
            suggested_keep  BIGINT UNSIGNED NULL,
            suggestion      VARCHAR(500) NULL,
            status          VARCHAR(12)  NOT NULL DEFAULT 'open', -- open | decided | approved | changed | gone
            decision        VARCHAR(20)  NULL,              -- keep_all | merge | unpublish_others | retitle | not_duplicate
            decision_keep   BIGINT UNSIGNED NULL,
            decision_note   VARCHAR(1000) NULL,
            decision_hash   CHAR(40)     NULL,              -- members_hash when decided
            decided_by      INT          NULL,
            decided_at      DATETIME     NULL,
            approved_by     INT          NULL,
            approved_at     DATETIME     NULL,
            first_seen_at   DATETIME     NOT NULL,
            last_seen_at    DATETIME     NOT NULL,
            last_run_id     BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY ux_key (brand_code, kind, group_key(250)),
            KEY ix_status (brand_code, kind, status),
            KEY ix_area (brand_code, area_id)
        ) {$o}");
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_dup_pairs (
            brand_code VARCHAR(16) NOT NULL,
            run_id     BIGINT UNSIGNED NOT NULL,
            a          BIGINT UNSIGNED NOT NULL,
            b          BIGINT UNSIGNED NOT NULL,
            area_id    INT NOT NULL,
            similarity DECIMAL(5,4) NOT NULL,
            PRIMARY KEY (brand_code, run_id, a, b)
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_SEO_S7_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
