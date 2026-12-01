<?php

namespace Datacrest\Automation\Foundation\Brand;

use CodeIgniter\Database\BaseConnection;
use Datacrest\Automation\Config\Automation;
use Datacrest\Automation\Foundation\Support\Clock;
use RuntimeException;

/** Loads/synchronises the single brand row for this install from the site's configuration. */
class BrandRepository
{
    /** SFA: schedulekeeper; DA: coursescheduler; Macskills .com: comcentres; Macskills .org: nairobiweekly. */
    public const SCHEDULERS = ['schedulekeeper', 'coursescheduler', 'comcentres', 'nairobiweekly'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Automation $config,
        private readonly Clock $clock,
    ) {
    }

    public function current(): Brand
    {
        $code = $this->config->brandCode;
        if ($code === '') {
            throw new RuntimeException('automation.brandCode is not set in this site\'s .env.');
        }
        $row = $this->db->table('automation_brands')->where('code', $code)->get()->getRowArray();
        if (! $row) {
            throw new RuntimeException("Brand {$code} is not installed yet. Run: php spark automation:install");
        }

        return Brand::fromRow($row);
    }

    /**
     * Creates or updates the brand row from .env + the importer's sheet id. Returns [before, after] for audit.
     *
     * @return array{0: array|null, 1: array}
     */
    public function syncFromConfig(?string $sheetId): array
    {
        $c = $this->config;
        foreach (['brandCode' => '/^[A-Z]{2,16}$/', 'brandName' => '/\S/', 'domain' => '/^[a-z0-9.-]+$/', 'baseURL' => '#^https?://#'] as $k => $re) {
            if (! preg_match($re, (string) $c->{$k})) {
                throw new RuntimeException("automation.{$k} is missing or invalid in this site's .env.");
            }
        }
        if (! in_array($c->scheduler, self::SCHEDULERS, true)) {
            throw new RuntimeException('automation.scheduler must be one of: ' . implode(', ', self::SCHEDULERS));
        }
        new \DateTimeZone($c->timezone); // throws on an invalid zone

        $before = $this->db->table('automation_brands')->where('code', $c->brandCode)->get()->getRowArray() ?: null;
        $row    = [
            'name'      => $c->brandName,
            'domain'    => $c->domain,
            'base_url'  => rtrim($c->baseURL, '/') . '/',
            'timezone'  => $c->timezone,
            'scheduler' => $c->scheduler,
            'sheet_id'  => $sheetId ?: null,
        ];
        $now = $this->clock->sql();
        if ($before === null) {
            $this->db->table('automation_brands')->insert($row + ['code' => $c->brandCode, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            $this->db->table('automation_brands')->where('code', $c->brandCode)->update($row + ['updated_at' => $now]);
        }

        return [$before, $this->db->table('automation_brands')->where('code', $c->brandCode)->get()->getRowArray()];
    }
}
