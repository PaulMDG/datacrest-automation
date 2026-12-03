<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * AI edits of courses already on the website: the staff instruction, the version the AI wrote, and the course text before
 * and after, so every change to a live course can be seen and undone. New table only; the sites' tables are untouched.
 */
class CreateAutoCourseLiveEdits extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;
        $this->db->query("CREATE TABLE IF NOT EXISTS course_live_edits (
            id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code     VARCHAR(16)   NOT NULL,
            generation_id  BIGINT UNSIGNED NOT NULL,
            course_id      INT UNSIGNED  NOT NULL,
            instruction    VARCHAR(1500) NOT NULL,
            status         VARCHAR(16)   NOT NULL,       -- queued | editing | ready | held | applied | undone | discarded | failed
            base_version   INT UNSIGNED  NOT NULL,       -- the version on the website when asked
            new_version    INT UNSIGNED  NULL,
            reason         TEXT          NULL,
            old_html       MEDIUMTEXT    NULL,           -- courses.introText before the change (for undo)
            new_html       MEDIUMTEXT    NULL,
            job_id         BIGINT UNSIGNED NULL,
            batch_uid      CHAR(36)      NULL,
            requested_by   INT UNSIGNED  NULL,
            applied_by     INT UNSIGNED  NULL,
            applied_at     DATETIME      NULL,
            created_at     DATETIME      NOT NULL,
            updated_at     DATETIME      NOT NULL,
            KEY ix_gen (generation_id, id),
            KEY ix_status (brand_code, status, id)
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_COURSE_M9_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
