<?php

namespace Datacrest\Automation\Foundation\Google;

/** Drive v3 over HTTP. Every call passes supportsAllDrives so Shared Drives and My Drive both work. */
final class GoogleDrive implements DriveGateway
{
    private const API    = 'https://www.googleapis.com/drive/v3/files';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
    private const FILE_FIELDS = 'id,name,md5Checksum,size,trashed,parents,appProperties';

    public function __construct(private readonly GoogleHttp $http)
    {
    }

    public function mode(): string
    {
        return $this->http->auth()->mode();
    }

    public function folder(string $folderId): ?array
    {
        $f = $this->http->call('GET', self::API . '/' . rawurlencode($folderId) . '?' . http_build_query([
            'fields' => 'id,name,mimeType,driveId,trashed,capabilities(canAddChildren)', 'supportsAllDrives' => 'true']), null, 'application/json', true);
        if ($f === null || ($f['mimeType'] ?? '') !== 'application/vnd.google-apps.folder') {
            return null;
        }

        return ['id' => (string) $f['id'], 'name' => (string) $f['name'], 'canAddChildren' => (bool) ($f['capabilities']['canAddChildren'] ?? false),
            'driveId' => isset($f['driveId']) ? (string) $f['driveId'] : null, 'trashed' => (bool) ($f['trashed'] ?? false)];
    }

    public function findTagged(string $folderId, string $key, string $value): ?array
    {
        $r = $this->http->call('GET', self::API . '?' . http_build_query([
            'q' => sprintf("'%s' in parents and trashed = false and appProperties has { key='%s' and value='%s' }", GoogleHttp::q($folderId), GoogleHttp::q($key), GoogleHttp::q($value)),
            'fields' => 'files(' . self::FILE_FIELDS . ')', 'pageSize' => 10, 'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true']));
        $f = $r['files'][0] ?? null;

        return $f ? self::norm($f) : null;
    }

    public function upload(string $folderId, string $name, string $mimeType, string $bytes, array $appProperties): array
    {
        $boundary = 'dc' . bin2hex(random_bytes(12));
        $meta     = json_encode(['name' => $name, 'parents' => [$folderId], 'mimeType' => $mimeType, 'appProperties' => (object) $appProperties], JSON_UNESCAPED_UNICODE);
        $body     = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n{$meta}\r\n"
            . "--{$boundary}\r\nContent-Type: {$mimeType}\r\n\r\n{$bytes}\r\n--{$boundary}--";

        return self::norm($this->http->call('POST', self::UPLOAD . '?' . http_build_query(['uploadType' => 'multipart', 'supportsAllDrives' => 'true',
            'fields' => self::FILE_FIELDS]), $body, 'multipart/related; boundary=' . $boundary));
    }

    public function file(string $fileId): ?array
    {
        $f = $this->http->call('GET', self::API . '/' . rawurlencode($fileId) . '?' . http_build_query(['fields' => self::FILE_FIELDS, 'supportsAllDrives' => 'true']),
            null, 'application/json', true);

        return $f === null ? null : self::norm($f);
    }

    public function trash(string $fileId): void
    {
        $this->http->call('PATCH', self::API . '/' . rawurlencode($fileId) . '?supportsAllDrives=true&fields=id,trashed', json_encode(['trashed' => true]));
    }

    public function createFolder(string $name, ?string $parentId = null): array
    {
        $f = $this->http->call('POST', self::API . '?supportsAllDrives=true&fields=id,name', json_encode(array_filter([
            'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => $parentId ? [$parentId] : null])));

        return ['id' => (string) $f['id'], 'name' => (string) $f['name']];
    }

    public function share(string $fileId, string $email, string $role): void
    {
        $this->http->call('POST', self::API . '/' . rawurlencode($fileId) . '/permissions?' . http_build_query(['supportsAllDrives' => 'true', 'sendNotificationEmail' => 'false']),
            json_encode(['type' => 'user', 'role' => $role, 'emailAddress' => $email]));
    }

    private static function norm(array $f): array
    {
        return ['id' => (string) ($f['id'] ?? ''), 'name' => (string) ($f['name'] ?? ''), 'md5Checksum' => isset($f['md5Checksum']) ? (string) $f['md5Checksum'] : null,
            'size' => isset($f['size']) ? (int) $f['size'] : null, 'trashed' => (bool) ($f['trashed'] ?? false),
            'parents' => array_values(array_map('strval', $f['parents'] ?? [])), 'appProperties' => array_map('strval', (array) ($f['appProperties'] ?? []))];
    }
}
