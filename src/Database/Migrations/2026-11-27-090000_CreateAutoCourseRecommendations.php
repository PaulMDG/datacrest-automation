<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * Milestone 2: catalogue index + recommendations. New tables only; no foreign key to legacy tables
 * (course_id / area_id are plain copies of the site's courseID / facultyID).
 */
class CreateAutoCourseRecommendations extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;

        // Read-only copy of course titles (own brand + optional other brand) used for analysis and duplicate checks.
        $this->db->query("CREATE TABLE IF NOT EXISTS course_catalogue_index (
            brand_code     VARCHAR(16)  NOT NULL,
            course_id      INT UNSIGNED NOT NULL,
            area_id        INT          NOT NULL,
            area_name      VARCHAR(255) NOT NULL DEFAULT '',
            title          VARCHAR(255) NOT NULL,
            slug           VARCHAR(250) NOT NULL DEFAULT '',
            norm_title     VARCHAR(255) NOT NULL,
            fingerprint    CHAR(40)     NOT NULL,
            tokens         VARCHAR(1000) NOT NULL,
            ft_tokens      VARCHAR(1200) NOT NULL,
            duration       SMALLINT     NOT NULL DEFAULT 0,
            level          VARCHAR(16)  NOT NULL DEFAULT 'unspecified',
            course_status  INT          NOT NULL DEFAULT 1,
            source_modified DATETIME    NULL,
            indexed_at     DATETIME     NOT NULL,
            PRIMARY KEY (brand_code, course_id),
            KEY ix_area (brand_code, area_id),
            KEY ix_norm (brand_code, norm_title(191)),
            KEY ix_slug (brand_code, slug(191)),
            KEY ix_fp (brand_code, fingerprint),
            FULLTEXT KEY ft_tokens (ft_tokens)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS course_recommendations (
            id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            rec_uid               CHAR(36)      NOT NULL,
            brand_code            VARCHAR(16)   NOT NULL,
            source                VARCHAR(16)   NOT NULL,
            status                VARCHAR(24)   NOT NULL DEFAULT 'pending_review',
            title                 VARCHAR(255)  NOT NULL,
            norm_title            VARCHAR(255)  NOT NULL,
            fingerprint           CHAR(40)      NOT NULL,
            fp_lock               TINYINT       GENERATED ALWAYS AS (IF(status = 'duplicate', NULL, 1)) STORED,
            tokens                VARCHAR(1000) NOT NULL,
            area_id               INT           NOT NULL,
            duration              SMALLINT      NOT NULL,
            level                 VARCHAR(16)   NOT NULL DEFAULT 'unspecified',
            target_audience       TEXT          NOT NULL,
            industry              VARCHAR(190)  NOT NULL DEFAULT '',
            concept               TEXT          NOT NULL,
            outcomes              JSON          NOT NULL,
            reason                TEXT          NOT NULL,
            gap                   TEXT          NOT NULL,
            similar               JSON          NOT NULL,
            similarity_max        DECIMAL(5,2)  NOT NULL DEFAULT 0,
            similarity_verdict    VARCHAR(24)   NOT NULL DEFAULT 'none',
            score_total           DECIMAL(5,2)  NULL,
            confidence            DECIMAL(5,2)  NULL,
            score_breakdown       JSON          NULL,
            evidence_type         VARCHAR(64)   NOT NULL DEFAULT 'catalogue+business priorities',
            evidence_refs         JSON          NULL,
            est_generation_usd    DECIMAL(10,4) NULL,
            generation_instructions TEXT        NULL,
            admin_notes           TEXT          NULL,
            decision              VARCHAR(24)   NULL,
            decided_by            INT UNSIGNED  NULL,
            decided_at            DATETIME      NULL,
            edited_by             INT UNSIGNED  NULL,
            edited_at             DATETIME      NULL,
            validated_at          DATETIME      NULL,
            job_id                BIGINT UNSIGNED NULL,
            batch_id              CHAR(36)      NULL,
            ai_usage_id           BIGINT UNSIGNED NULL,
            prompt_version        VARCHAR(32)   NULL,
            replaces_id           BIGINT UNSIGNED NULL,
            created_by            INT UNSIGNED  NULL,
            version               INT UNSIGNED  NOT NULL DEFAULT 1,
            created_at            DATETIME      NOT NULL,
            updated_at            DATETIME      NOT NULL,
            UNIQUE KEY uq_uid (rec_uid),
            UNIQUE KEY uq_active_fp (brand_code, fingerprint, fp_lock),
            KEY ix_status (brand_code, status, score_total),
            KEY ix_area (brand_code, area_id, status),
            KEY ix_job (job_id),
            KEY ix_created (brand_code, created_at)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS course_recommendation_history (
            id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            recommendation_id  BIGINT UNSIGNED NOT NULL,
            from_status        VARCHAR(24)  NULL,
            to_status          VARCHAR(24)  NOT NULL,
            action             VARCHAR(32)  NOT NULL,
            actor_type         VARCHAR(16)  NOT NULL,
            user_id            INT UNSIGNED NULL,
            note               TEXT         NULL,
            changes            JSON         NULL,
            created_at         DATETIME     NOT NULL,
            KEY ix_rec (recommendation_id),
            CONSTRAINT fk_hist_rec FOREIGN KEY (recommendation_id) REFERENCES course_recommendations (id) ON DELETE CASCADE
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_COURSE_M2_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
