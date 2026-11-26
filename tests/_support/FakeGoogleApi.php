<?php

namespace Datacrest\Automation\Tests\Support;

/**
 * The site's own App\Libraries\GoogleApi with the network replaced by FakeDrive + FakeSheet, so the REAL
 * CourseImporter::scan() can run in tests. Loaded only when the staging GoogleApi class is available.
 */
final class FakeGoogleApi extends \App\Libraries\GoogleApi
{
    /** @var array<string, true> folders whose listing fails */
    public array $brokenFolders = [];

    public function __construct(private readonly FakeDrive $drive, private readonly FakeSheet $sheet)
    {
        // no key file: nothing here signs in
    }

    public function robotEmail(): string
    {
        return 'robot@example.iam.gserviceaccount.com';
    }

    public function listFolder(string $folderId): array
    {
        if (isset($this->brokenFolders[$folderId])) {
            throw new \RuntimeException('Google API 403: The caller does not have permission');
        }

        return $this->drive->listFolder($folderId);
    }

    public function fileInfo(string $fileId): array
    {
        return ['id' => $fileId, 'name' => $this->drive->files[$fileId]['name'] ?? $fileId];
    }

    public function download(string $fileId): string
    {
        return $this->drive->files[$fileId]['bytes'] ?? throw new \RuntimeException('Google download failed (HTTP 404)');
    }

    public function getSheetValues(string $spreadsheetId, string $range): array
    {
        return $this->sheet->values($spreadsheetId, $range);
    }

    public function getSpreadsheet(string $spreadsheetId): array
    {
        return ['properties' => ['title' => 'Import'], 'sheets' => [['properties' => ['title' => 'Courses', 'sheetId' => 0, 'gridProperties' => ['rowCount' => 5000]]]]];
    }

    public function getSpreadsheetFull(string $spreadsheetId, string $fields): array
    {
        return ['sheets' => []];
    }

    public function updateSheetValues(string $spreadsheetId, string $range, array $rows): array
    {
        $this->sheet->write($range, $rows);

        return [];
    }

    public function clearSheetValues(string $spreadsheetId, string $range): array
    {
        $this->sheet->clear($range);

        return [];
    }

    public function batchUpdateSpreadsheet(string $spreadsheetId, array $requests): array
    {
        return [];
    }
}
