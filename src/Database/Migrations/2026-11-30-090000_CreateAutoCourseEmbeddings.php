<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * "Same meaning" duplicate checks: one embedding vector per course title (and per recommendation title).
 * New table only; nothing in the sites' own tables changes. Vectors are float32, unit length, packed little-endian.
 */
class CreateAutoCourseEmbeddings extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;
        $this->db->query("CREATE TABLE IF NOT EXISTS course_title_embeddings (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code  VARCHAR(16)  NOT NULL,
            source      VARCHAR(16)  NOT NULL,          -- course | recommendation
            ref_id      BIGINT UNSIGNED NOT NULL,        -- courses.courseID or course_recommendations.id
            area_id     INT          NOT NULL,
            model       VARCHAR(64)  NOT NULL,
            dims        SMALLINT     NOT NULL,
            text_hash   CHAR(40)     NOT NULL,           -- sha1 of the exact text embedded
            vec         BLOB         NOT NULL,
            created_at  DATETIME     NOT NULL,
            updated_at  DATETIME     NOT NULL,
            UNIQUE KEY ux_ref (brand_code, source, ref_id, model),
            KEY ix_area (brand_code, source, model, area_id)
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_COURSE_M7_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
