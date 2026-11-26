<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/** Milestone 3: generated courses, their versions, validation results and history. New tables only. */
class CreateAutoCourseGenerations extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;

        $this->db->query("CREATE TABLE IF NOT EXISTS course_generations (
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            gen_uid             CHAR(36)      NOT NULL,
            brand_code          VARCHAR(16)   NOT NULL,
            recommendation_id   BIGINT UNSIGNED NULL,
            source              VARCHAR(16)   NOT NULL,
            status              VARCHAR(24)   NOT NULL DEFAULT 'queued',
            title               VARCHAR(255)  NOT NULL,
            norm_title          VARCHAR(255)  NOT NULL,
            fingerprint         CHAR(40)      NOT NULL,
            fp_lock             TINYINT       GENERATED ALWAYS AS (IF(status IN ('rejected', 'failed', 'cancelled'), NULL, 1)) STORED,
            area_id             INT           NOT NULL,
            duration            SMALLINT      NOT NULL,
            audience_hint       TEXT          NULL,
            instructions        TEXT          NULL,
            current_version     INT UNSIGNED  NOT NULL DEFAULT 0,
            quality_score       DECIMAL(5,2)  NULL,
            mandatory_ok        TINYINT(1)    NULL,
            ai_revisions        SMALLINT      NOT NULL DEFAULT 0,
            manual_revisions    SMALLINT      NOT NULL DEFAULT 0,
            specialist_flag     TINYINT(1)    NOT NULL DEFAULT 0,
            specialist_reasons  JSON          NULL,
            expert_reviewed_by  VARCHAR(190)  NULL,
            review_reason       TEXT          NULL,
            publishing_mode     VARCHAR(24)   NOT NULL DEFAULT 'review',
            content_approved_by INT UNSIGNED  NULL,
            content_approved_at DATETIME      NULL,
            admin_notes         TEXT          NULL,
            cost_usd            DECIMAL(12,6) NOT NULL DEFAULT 0,
            est_cost_usd        DECIMAL(10,4) NULL,
            job_id              BIGINT UNSIGNED NULL,
            idempotency_key     VARCHAR(191)  NOT NULL,
            drive_file_id       VARCHAR(128)  NULL,
            course_id           INT UNSIGNED  NULL,
            published_url       VARCHAR(255)  NULL,
            last_error          TEXT          NULL,
            created_by          INT UNSIGNED  NULL,
            version             INT UNSIGNED  NOT NULL DEFAULT 1,
            created_at          DATETIME      NOT NULL,
            updated_at          DATETIME      NOT NULL,
            UNIQUE KEY uq_uid (gen_uid),
            UNIQUE KEY uq_idem (brand_code, idempotency_key),
            UNIQUE KEY uq_active_fp (brand_code, fingerprint, fp_lock),
            UNIQUE KEY uq_drive (drive_file_id),
            UNIQUE KEY uq_course (brand_code, course_id),
            KEY ix_status (brand_code, status, created_at),
            KEY ix_rec (recommendation_id)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS course_generation_versions (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            generation_id   BIGINT UNSIGNED NOT NULL,
            version_no      INT UNSIGNED  NOT NULL,
            origin          VARCHAR(16)   NOT NULL,
            content         JSON          NOT NULL,
            content_hash    CHAR(40)      NOT NULL,
            ai_usage_id     BIGINT UNSIGNED NULL,
            prompt_version  VARCHAR(32)   NULL,
            model           VARCHAR(64)   NULL,
            edited_by       INT UNSIGNED  NULL,
            note            TEXT          NULL,
            created_at      DATETIME      NOT NULL,
            UNIQUE KEY uq_ver (generation_id, version_no),
            CONSTRAINT fk_ver_gen FOREIGN KEY (generation_id) REFERENCES course_generations (id) ON DELETE CASCADE
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS course_validation_results (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            generation_id   BIGINT UNSIGNED NOT NULL,
            version_no      INT UNSIGNED  NOT NULL,
            mandatory       JSON          NOT NULL,
            mandatory_ok    TINYINT(1)    NOT NULL,
            quality         JSON          NOT NULL,
            quality_score   DECIMAL(5,2)  NOT NULL,
            threshold       DECIMAL(5,2)  NOT NULL,
            ai_review       JSON          NULL,
            similar         JSON          NULL,
            specialist      JSON          NULL,
            created_at      DATETIME      NOT NULL,
            KEY ix_gen (generation_id, version_no),
            CONSTRAINT fk_val_gen FOREIGN KEY (generation_id) REFERENCES course_generations (id) ON DELETE CASCADE
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS course_generation_history (
            id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            generation_id  BIGINT UNSIGNED NOT NULL,
            from_status    VARCHAR(24)  NULL,
            to_status      VARCHAR(24)  NOT NULL,
            action         VARCHAR(32)  NOT NULL,
            actor_type     VARCHAR(16)  NOT NULL,
            user_id        INT UNSIGNED NULL,
            note           TEXT         NULL,
            created_at     DATETIME     NOT NULL,
            KEY ix_gen (generation_id),
            CONSTRAINT fk_ghist_gen FOREIGN KEY (generation_id) REFERENCES course_generations (id) ON DELETE CASCADE
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_COURSE_M3_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
