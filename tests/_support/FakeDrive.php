<?php

namespace Datacrest\Automation\Tests\Support;

use Datacrest\Automation\Foundation\Google\DriveGateway;
use Datacrest\Automation\Foundation\Google\GoogleException;

/** In-memory Drive (no network). Also feeds FakeGoogleApi, so the real importer reads what we upload. */
final class FakeDrive implements DriveGateway
{
    /** @var array<string, array{name: string, canAddChildren: bool, driveId: ?string}> */
    public array $folders = [];

    /** @var array<string, array{id: string, name: string, folder: string, mimeType: string, bytes: string, appProperties: array, trashed: bool, modifiedTime: string}> */
    public array $files = [];

    /** @var list<\Throwable> thrown by the next upload() calls, in order */
    public array $uploadFailures = [];

    /** Throw AFTER storing the file (a lost response). */
    public bool $loseNextUploadResponse = false;

    public int $uploads = 0;

    private int $n = 0;

    public function __construct(private readonly string $mode = 'service_account')
    {
    }

    public function addFolder(string $id, string $name, bool $canAdd = true): self
    {
        $this->folders[$id] = ['name' => $name, 'canAddChildren' => $canAdd, 'driveId' => 'shared1'];

        return $this;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function folder(string $folderId): ?array
    {
        $f = $this->folders[$folderId] ?? null;

        return $f ? ['id' => $folderId, 'trashed' => false] + $f : null;
    }

    public function findTagged(string $folderId, string $key, string $value): ?array
    {
        foreach ($this->files as $f) {
            if ($f['folder'] === $folderId && ! $f['trashed'] && ($f['appProperties'][$key] ?? null) === $value) {
                return $this->out($f);
            }
        }

        return null;
    }

    public function upload(string $folderId, string $name, string $mimeType, string $bytes, array $appProperties): array
    {
        if ($e = array_shift($this->uploadFailures)) {
            throw $e;
        }
        if (! ($this->folders[$folderId]['canAddChildren'] ?? false)) {
            throw new GoogleException('Google 403: Insufficient permissions for the specified parent.', 403, false);
        }
        $this->uploads++;
        $id               = 'file' . (++$this->n) . 'X' . bin2hex(random_bytes(4));
        $this->files[$id] = ['id' => $id, 'name' => $name, 'folder' => $folderId, 'mimeType' => $mimeType, 'bytes' => $bytes,
            'appProperties' => $appProperties, 'trashed' => false, 'modifiedTime' => '2026-11-26T09:00:0' . $this->n . 'Z'];
        if ($this->loseNextUploadResponse) {
            $this->loseNextUploadResponse = false;

            throw new GoogleException('Google could not be reached (timeout).', 0, true);
        }

        return $this->out($this->files[$id]);
    }

    public function file(string $fileId): ?array
    {
        $f = $this->files[$fileId] ?? null;

        return $f ? $this->out($f) + ['trashed' => $f['trashed'], 'parents' => [$f['folder']], 'appProperties' => $f['appProperties']] : null;
    }

    public function trash(string $fileId): void
    {
        $this->files[$fileId]['trashed'] = true;
    }

    public function createFolder(string $name, ?string $parentId = null): array
    {
        $id = 'folder' . (++$this->n);
        $this->addFolder($id, $name);

        return ['id' => $id, 'name' => $name];
    }

    public function share(string $fileId, string $email, string $role): void
    {
    }

    /** What GoogleApi::listFolder() returns for the importer. */
    public function listFolder(string $folderId): array
    {
        if (! isset($this->folders[$folderId])) {
            throw new \RuntimeException('Google API 404: File not found: ' . $folderId);
        }
        $out = [];
        foreach ($this->files as $f) {
            if ($f['folder'] === $folderId && ! $f['trashed']) {
                $out[] = ['id' => $f['id'], 'name' => $f['name'], 'mimeType' => $f['mimeType'], 'modifiedTime' => $f['modifiedTime']];
            }
        }

        return $out;
    }

    /** Adds a staff Word file directly (not one of ours). */
    public function put(string $folderId, string $name, string $bytes): string
    {
        $id               = 'staff' . (++$this->n);
        $this->files[$id] = ['id' => $id, 'name' => $name, 'folder' => $folderId, 'mimeType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'bytes' => $bytes, 'appProperties' => [], 'trashed' => false, 'modifiedTime' => '2026-11-26T08:00:0' . $this->n . 'Z'];

        return $id;
    }

    private function out(array $f): array
    {
        return ['id' => $f['id'], 'name' => $f['name'], 'md5Checksum' => md5($f['bytes']), 'size' => strlen($f['bytes'])];
    }
}
