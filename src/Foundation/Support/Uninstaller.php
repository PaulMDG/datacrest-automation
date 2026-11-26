<?php

namespace Datacrest\Automation\Foundation\Support;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/**
 * Removes the automation module's own migrations, newest first, and nothing else.
 *
 * Do NOT use `spark migrate:rollback -n 'Datacrest\Automation'` for this: CodeIgniter rolls back by BATCH and
 * ignores the namespace, so it can undo the site's own migrations (seen on staging, 2026-11-27).
 * Here each step runs only a migration recorded under the Datacrest\Automation namespace and deletes only its row.
 */
final class Uninstaller
{
    public const NS = 'Datacrest\Automation';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** @return list<array{version: string, class: string}> installed module migrations, newest first */
    public function installed(): array
    {
        if (! $this->db->tableExists('migrations', false)) {
            return [];
        }

        return $this->db->table('migrations')->select('id, version, class')->where('namespace', self::NS)
            ->orderBy('version', 'DESC')->get()->getResultArray();
    }

    /**
     * @param int|null $steps null = all module migrations
     *
     * @return list<string> classes rolled back
     */
    public function rollback(?int $steps = null): array
    {
        $done = [];
        foreach (array_slice($this->installed(), 0, $steps ?? PHP_INT_MAX) as $row) {
            $class = (string) $row['class'];
            if (! str_starts_with($class, self::NS . '\\Database\\Migrations\\') || ! class_exists($class)) {
                throw new RuntimeException("Refusing to run {$class}: not one of this module's migrations.");
            }
            (new $class())->down();
            $this->db->table('migrations')->where(['id' => $row['id'], 'namespace' => self::NS])->delete();
            $done[] = $class;
        }

        return $done;
    }
}
