<?php

namespace Datacrest\Automation\Foundation\Google;

/** Read-only access to the import sheet. AUTO_COURSE never writes to the sheet. */
interface SheetGateway
{
    /** @return list<list<string>> */
    public function values(string $spreadsheetId, string $range): array;
}
