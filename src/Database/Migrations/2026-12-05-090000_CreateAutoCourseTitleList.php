<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * Title list: course titles staff want written (client requests, experience in the industry). Each title waits here until
 * the daily generation limit has room, then becomes an ordinary generated course. New table only; the sites' tables are untouched.
 */
class CreateAutoCourseTitleList extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;
        $this->db->query("CREATE TABLE IF NOT EXISTS course_title_requests (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code    VARCHAR(16)  NOT NULL,
            title         VARCHAR(255) NOT NULL,
            norm_title    VARCHAR(255) NOT NULL,
            area_id       INT          NOT NULL,
            duration      SMALLINT     NOT NULL,
            source        VARCHAR(24)  NOT NULL,           -- client_request | industry | other
            note          VARCHAR(1000) NULL,              -- staff note, passed to the writer as instructions
            status        VARCHAR(16)  NOT NULL,           -- waiting | queued | skipped | removed
            reason        VARCHAR(500) NULL,               -- why it was skipped
            generation_id BIGINT UNSIGNED NULL,
            batch_uid     CHAR(36)     NOT NULL,
            created_by    INT          NULL,
            created_at    DATETIME     NOT NULL,
            updated_at    DATETIME     NOT NULL,
            KEY ix_status (brand_code, status, id),
            KEY ix_norm (brand_code, norm_title)
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_COURSE_M8_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
