<?php

namespace Datacrest\Automation\Foundation\Brand;

/**
 * The brand this site belongs to. It comes from trusted configuration only (site .env → automation_brands row);
 * nothing an AI returns or a request contains can change it, including the publishing destinations.
 */
final class Brand
{
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly string $domain,
        public readonly string $baseUrl,
        public readonly string $timezone,
        public readonly string $scheduler,
        public readonly ?string $sheetId,
        public readonly ?string $docsFolderId,
        public readonly array $config = [],
    ) {
    }

    public static function fromRow(array $r): self
    {
        return new self(
            $r['code'], $r['name'], $r['domain'], $r['base_url'], $r['timezone'], $r['scheduler'],
            $r['sheet_id'] ?: null, $r['docs_folder_id'] ?: null,
            $r['config'] ? (json_decode($r['config'], true) ?: []) : [],
        );
    }
}
