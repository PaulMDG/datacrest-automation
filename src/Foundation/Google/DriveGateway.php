<?php

namespace Datacrest\Automation\Foundation\Google;

/** The Drive operations AUTO_COURSE needs. Real: GoogleDrive. Tests/staging: an in-memory or folder-backed fake. */
interface DriveGateway
{
    /** 'service_account' or 'oauth_owner'. */
    public function mode(): string;

    /** @return array{id: string, name: string, canAddChildren: bool, driveId: ?string, trashed: bool}|null null = not found / no access */
    public function folder(string $folderId): ?array;

    /**
     * The non-trashed file in $folderId tagged with appProperties[$key] = $value (our own uploads only).
     *
     * @return array{id: string, name: string, md5Checksum: ?string, size: ?int}|null
     */
    public function findTagged(string $folderId, string $key, string $value): ?array;

    /**
     * @param array<string, string> $appProperties
     *
     * @return array{id: string, name: string, md5Checksum: ?string, size: ?int}
     */
    public function upload(string $folderId, string $name, string $mimeType, string $bytes, array $appProperties): array;

    /** @return array{id: string, name: string, trashed: bool, parents: list<string>, appProperties: array<string,string>}|null */
    public function file(string $fileId): ?array;

    public function trash(string $fileId): void;

    /** @return array{id: string, name: string} */
    public function createFolder(string $name, ?string $parentId = null): array;

    public function share(string $fileId, string $email, string $role): void;
}
