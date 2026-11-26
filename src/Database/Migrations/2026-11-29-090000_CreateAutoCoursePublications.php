<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * Milestone 4: one row per course sent to the website — the Drive upload, what the import sheet says about it,
 * and the publication/schedule checks. New table only; nothing in the sites' own tables changes.
 */
class CreateAutoCoursePublications extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;
        $this->db->query("CREATE TABLE IF NOT EXISTS course_publications (
            id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            generation_id      BIGINT UNSIGNED NOT NULL,
            brand_code         VARCHAR(16)   NOT NULL,
            attempt_no         SMALLINT      NOT NULL DEFAULT 1,
            state              VARCHAR(24)   NOT NULL DEFAULT 'uploading',
            upload_mode        VARCHAR(24)   NOT NULL,
            folder_id          VARCHAR(128)  NOT NULL,
            version_no         INT UNSIGNED  NOT NULL,
            content_hash       CHAR(40)      NOT NULL,
            file_id            VARCHAR(128)  NULL,
            file_name          VARCHAR(255)  NULL,
            file_md5           CHAR(32)      NULL,
            file_bytes         INT UNSIGNED  NULL,
            uploaded_at        DATETIME      NULL,
            sent_by            INT UNSIGNED  NULL,
            sheet_status       VARCHAR(64)   NULL,
            sheet_notes        TEXT          NULL,
            sheet_seen_at      DATETIME      NULL,
            last_checked_at    DATETIME      NULL,
            stall_notified_at  DATETIME      NULL,
            problem_notified   VARCHAR(64)   NULL,
            course_id          INT UNSIGNED  NULL,
            course_slug        VARCHAR(255)  NULL,
            published_url      VARCHAR(255)  NULL,
            checks             JSON          NULL,
            checks_ok          TINYINT(1)    NULL,
            schedule_dates     INT           NULL,
            verified_at        DATETIME      NULL,
            published_at       DATETIME      NULL,
            withdrawn_at       DATETIME      NULL,
            withdrawn_by       INT UNSIGNED  NULL,
            last_error         TEXT          NULL,
            created_at         DATETIME      NOT NULL,
            updated_at         DATETIME      NOT NULL,
            UNIQUE KEY uq_gen_attempt (generation_id, attempt_no),
            UNIQUE KEY uq_file (file_id),
            KEY ix_state (brand_code, state, updated_at),
            KEY ix_course (brand_code, course_id),
            CONSTRAINT fk_pub_gen FOREIGN KEY (generation_id) REFERENCES course_generations (id) ON DELETE CASCADE
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_COURSE_M4_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
