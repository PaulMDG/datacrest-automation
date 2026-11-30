<?php

namespace Datacrest\Automation\Database\Migrations;

use CodeIgniter\Database\Migration;
use Datacrest\Automation\Foundation\Support\Schema;

/**
 * AUTO_SEO_GEO milestone S1: URL inventory, crawl runs, page snapshots, issues and daily crawler counts.
 * New tables only; nothing in the sites' own tables changes. Times are UTC. Uninstall with automation:uninstall.
 *
 * seo_page_snapshots, seo_issues and seo_crawler_daily are created now so S2 (technical monitor) needs no new
 * migration; S1 itself only writes seo_urls and seo_crawl_runs.
 */
class CreateAutoSeoFoundation extends Migration
{
    private const OPTS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function up(): void
    {
        $o = self::OPTS;

        // Every public URL the site has or should have: from the database (what should exist) and the sitemap (what is listed).
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_urls (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code      VARCHAR(16)  NOT NULL,
            path_hash       CHAR(40)     NOT NULL,           -- sha1 of path
            path            VARCHAR(1024) NOT NULL,          -- path only, e.g. /course/some-slug (host is the brand's)
            url_type        VARCHAR(16)  NOT NULL,           -- home | page | area | course | news
            ref_id          BIGINT UNSIGNED NULL,            -- courses.courseID (first of the slug) / faculties.facultyID / news id
            in_sitemap      TINYINT(1)   NOT NULL DEFAULT 0,
            in_db           TINYINT(1)   NOT NULL DEFAULT 0, -- a published row in the site's own tables backs this URL
            sitemap_lastmod DATE         NULL,
            status          VARCHAR(8)   NOT NULL DEFAULT 'active', -- active | gone (no longer in DB or sitemap)
            last_run_id     BIGINT UNSIGNED NOT NULL,
            first_seen_at   DATETIME     NOT NULL,
            last_seen_at    DATETIME     NOT NULL,
            gone_at         DATETIME     NULL,
            UNIQUE KEY ux_path (brand_code, path_hash),
            KEY ix_type (brand_code, status, url_type),
            KEY ix_ref (brand_code, url_type, ref_id)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS seo_crawl_runs (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code  VARCHAR(16)  NOT NULL,
            kind        VARCHAR(16)  NOT NULL,           -- inventory (S1) | crawl | sitemap | logs (S2)
            status      VARCHAR(12)  NOT NULL,           -- running | ok | failed
            trigger_by  VARCHAR(32)  NOT NULL,           -- cli | job | user:<id>
            stats       JSON         NULL,
            error       VARCHAR(1000) NULL,
            started_at  DATETIME     NOT NULL,
            finished_at DATETIME     NULL,
            KEY ix_kind (brand_code, kind, id)
        ) {$o}");

        // Filled by S2: one row per URL when something on the page changed (store on change only).
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_page_snapshots (
            id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code     VARCHAR(16)  NOT NULL,
            url_id         BIGINT UNSIGNED NOT NULL,
            run_id         BIGINT UNSIGNED NOT NULL,
            fetched_at     DATETIME     NOT NULL,
            http_status    SMALLINT     NOT NULL,
            final_path     VARCHAR(1024) NULL,           -- after redirects, when different
            redirects      TINYINT      NOT NULL DEFAULT 0,
            canonical      VARCHAR(1024) NULL,
            robots         VARCHAR(255) NULL,
            title          VARCHAR(512) NULL,
            description_hash CHAR(40)   NULL,
            description_len SMALLINT    NULL,
            h1             VARCHAR(512) NULL,
            h1_count       TINYINT      NULL,
            jsonld_types   JSON         NULL,
            hreflang_count SMALLINT     NULL,
            links_internal SMALLINT     NULL,
            links_external SMALLINT     NULL,
            bytes          INT          NULL,
            ttfb_ms        INT          NULL,
            content_hash   CHAR(40)     NULL,
            KEY ix_url (brand_code, url_id, fetched_at)
        ) {$o}");

        $this->db->query("CREATE TABLE IF NOT EXISTS seo_issues (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            brand_code    VARCHAR(16)  NOT NULL,
            rule          VARCHAR(64)  NOT NULL,
            severity      VARCHAR(8)   NOT NULL,         -- P0 | P1 | P2 | P3
            url_id        BIGINT UNSIGNED NULL,          -- null = site-wide
            fingerprint   CHAR(40)     NOT NULL,         -- sha1(rule + url or scope): one open issue per fingerprint
            evidence      JSON         NULL,
            status        VARCHAR(8)   NOT NULL DEFAULT 'open', -- open | closed | ignored
            occurrences   INT UNSIGNED NOT NULL DEFAULT 1,
            first_seen_at DATETIME     NOT NULL,
            last_seen_at  DATETIME     NOT NULL,
            closed_at     DATETIME     NULL,
            UNIQUE KEY ux_fp (brand_code, fingerprint),
            KEY ix_status (brand_code, status, severity)
        ) {$o}");

        // Aggregates only (no IP addresses): hits per day, bot, status class and URL type.
        $this->db->query("CREATE TABLE IF NOT EXISTS seo_crawler_daily (
            brand_code   VARCHAR(16) NOT NULL,
            day          DATE        NOT NULL,
            bot          VARCHAR(32) NOT NULL,
            status_class CHAR(3)     NOT NULL,           -- 2xx | 3xx | 4xx | 5xx
            url_type     VARCHAR(16) NOT NULL,
            hits         INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (brand_code, day, bot, status_class, url_type)
        ) {$o}");
    }

    public function down(): void
    {
        foreach (Schema::AUTO_SEO_S1_TABLES as $t) {
            $this->db->query("DROP TABLE IF EXISTS {$t}");
        }
    }
}
