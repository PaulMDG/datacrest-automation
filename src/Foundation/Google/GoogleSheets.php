<?php

namespace Datacrest\Automation\Foundation\Google;

/** Sheets v4, read-only (the robot signs in with the spreadsheets.readonly scope for this). */
final class GoogleSheets implements SheetGateway
{
    public function __construct(private readonly GoogleHttp $http)
    {
    }

    public function values(string $spreadsheetId, string $range): array
    {
        $r = $this->http->call('GET', 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($spreadsheetId) . '/values/' . rawurlencode($range)
            . '?valueRenderOption=FORMATTED_VALUE');

        return array_map(static fn ($row): array => array_map('strval', (array) $row), $r['values'] ?? []);
    }
}
