<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * Milestone 1 foundation tables. Creates NEW tables only; no existing site table is touched.
 * Foreign keys link these tables to each other only (never to legacy tables such as courses or users).
 * All DATETIME columns hold UTC.
 */
class CreateAutomationFoundation extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public const TABLES = Schema::FOUNDATION_TABLES;

    public function up(): void
    {
        $o = self::OPTS;

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_brands (
            code            VARCHAR(16)  NOT NULL PRIMARY KEY,
            name            VARCHAR(120) NOT NULL,
            domain          VARCHAR(190) NOT NULL,
            base_url        VARCHAR(255) NOT NULL,
            timezone        VARCHAR(64)  NOT NULL DEFAULT 'Africa/Nairobi',
            scheduler       VARCHAR(32)  NOT NULL,
            sheet_id        VARCHAR(128) NULL,
            docs_folder_id  VARCHAR(128) NULL,
            config          JSON         NULL,
            created_at      DATETIME     NOT NULL,
            updated_at      DATETIME     NOT NULL
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_modules (
            code          VARCHAR(32)  NOT NULL PRIMARY KEY,
            name          VARCHAR(120) NOT NULL,
            version       VARCHAR(20)  NOT NULL,
            enabled       TINYINT(1)   NOT NULL DEFAULT 0,
            depends_on    JSON         NULL,
            installed_at  DATETIME     NOT NULL,
            updated_at    DATETIME     NOT NULL
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_module_entitlements (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code   VARCHAR(16)  NOT NULL,
            module_code  VARCHAR(32)  NOT NULL,
            enabled      TINYINT(1)   NOT NULL DEFAULT 0,
            paused       TINYINT(1)   NOT NULL DEFAULT 0,
            config       JSON         NULL,
            updated_by   INT UNSIGNED NULL,
            created_at   DATETIME     NOT NULL,
            updated_at   DATETIME     NOT NULL,
            UNIQUE KEY uq_brand_module (brand_code, module_code),
            CONSTRAINT fk_ent_module FOREIGN KEY (module_code) REFERENCES automation_modules (code)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_settings (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code   VARCHAR(16)  NOT NULL,
            setting_key  VARCHAR(120) NOT NULL,
            value        JSON         NOT NULL,
            updated_by   INT UNSIGNED NULL,
            created_at   DATETIME     NOT NULL,
            updated_at   DATETIME     NOT NULL,
            UNIQUE KEY uq_brand_key (brand_code, setting_key)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_user_permissions (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code  VARCHAR(16)  NOT NULL,
            user_id     INT UNSIGNED NOT NULL,
            permission  VARCHAR(64)  NOT NULL,
            granted_by  INT UNSIGNED NULL,
            created_at  DATETIME     NOT NULL,
            UNIQUE KEY uq_user_perm (brand_code, user_id, permission)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_jobs (
            id               BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code       VARCHAR(16)       NOT NULL,
            module_code      VARCHAR(32)       NOT NULL,
            type             VARCHAR(64)       NOT NULL,
            payload          JSON              NOT NULL,
            priority         SMALLINT          NOT NULL DEFAULT 0,
            status           VARCHAR(16)       NOT NULL DEFAULT 'queued',
            available_at     DATETIME          NOT NULL,
            reserved_by      VARCHAR(64)       NULL,
            reserved_until   DATETIME          NULL,
            attempts         SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts     SMALLINT UNSIGNED NOT NULL DEFAULT 3,
            idempotency_key  VARCHAR(191)      NULL,
            correlation_id   CHAR(36)          NULL,
            result           JSON              NULL,
            last_error       TEXT              NULL,
            created_by       INT UNSIGNED      NULL,
            created_at       DATETIME          NOT NULL,
            updated_at       DATETIME          NOT NULL,
            finished_at      DATETIME          NULL,
            UNIQUE KEY uq_idem (brand_code, idempotency_key),
            KEY ix_claim (brand_code, status, available_at, priority),
            KEY ix_lease (status, reserved_until),
            KEY ix_type (type, status)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_job_attempts (
            id           BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT PRIMARY KEY,
            job_id       BIGINT UNSIGNED   NOT NULL,
            attempt_no   SMALLINT UNSIGNED NOT NULL,
            worker       VARCHAR(64)       NOT NULL,
            status       VARCHAR(16)       NOT NULL DEFAULT 'running',
            error        TEXT              NULL,
            started_at   DATETIME          NOT NULL,
            finished_at  DATETIME          NULL,
            duration_ms  INT UNSIGNED      NULL,
            KEY ix_job (job_id),
            CONSTRAINT fk_attempt_job FOREIGN KEY (job_id) REFERENCES automation_jobs (id) ON DELETE CASCADE
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_audit_logs (
            id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code   VARCHAR(16)  NOT NULL,
            actor_type   VARCHAR(16)  NOT NULL,
            user_id      INT UNSIGNED NULL,
            action       VARCHAR(64)  NOT NULL,
            entity_type  VARCHAR(64)  NULL,
            entity_id    VARCHAR(64)  NULL,
            before_json  JSON         NULL,
            after_json   JSON         NULL,
            ip           VARCHAR(45)  NULL,
            created_at   DATETIME     NOT NULL,
            KEY ix_entity (entity_type, entity_id),
            KEY ix_created (brand_code, created_at),
            KEY ix_action (action)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS automation_event_outbox (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            event_id        CHAR(36)     NOT NULL,
            event_type      VARCHAR(64)  NOT NULL,
            brand_code      VARCHAR(16)  NOT NULL,
            correlation_id  CHAR(36)     NULL,
            payload         JSON         NOT NULL,
            occurred_at     DATETIME     NOT NULL,
            published_at    DATETIME     NULL,
            UNIQUE KEY uq_event (event_id),
            KEY ix_type (event_type, occurred_at),
            KEY ix_occurred (occurred_at)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS ai_usage_logs (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code      VARCHAR(16)   NOT NULL,
            module_code     VARCHAR(32)   NOT NULL,
            task            VARCHAR(64)   NOT NULL,
            model           VARCHAR(64)   NOT NULL,
            prompt_version  VARCHAR(32)   NOT NULL,
            job_id          BIGINT UNSIGNED NULL,
            correlation_id  CHAR(36)      NULL,
            status          VARCHAR(16)   NOT NULL,
            tokens_in       INT UNSIGNED  NOT NULL DEFAULT 0,
            tokens_out      INT UNSIGNED  NOT NULL DEFAULT 0,
            reserved_usd    DECIMAL(12,6) NOT NULL DEFAULT 0,
            cost_usd        DECIMAL(12,6) NOT NULL DEFAULT 0,
            duration_ms     INT UNSIGNED  NULL,
            error_code      VARCHAR(64)   NULL,
            created_at      DATETIME      NOT NULL,
            updated_at      DATETIME      NOT NULL,
            KEY ix_brand_time (brand_code, created_at),
            KEY ix_job (job_id),
            KEY ix_task (module_code, task, created_at)
        ) {$o}");
    }

    public function down(): void
    {
        foreach (self::TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
