<?php

namespace Datacrest\Automation\Modules\AutoSeo\Changes;

use Throwable;

/**
 * Read by the site's course page (Home::viewCourse) when an address has no published course: the S4 rule for that
 * address, if any — ['code' => 301, 'to' => 'kept-course-slug'] or ['code' => 410, 'to' => null].
 *
 * The site calls it only after its own lookup failed, so a rule can never hide a published course. The rule map of
 * the brand is cached for an hour and cleared on every apply or undo. Any failure (module removed, table missing,
 * cache down) returns null and the site behaves as before.
 */
final class SiteRules
{
    public static function cacheKey(string $brand): string
    {
        return 'dc_seo_rules_' . preg_replace('/[^A-Za-z0-9]/', '', $brand);
    }

    /** @return array{code: int, to: ?string}|null */
    public static function forSlug(string $slug): ?array
    {
        try {
            $brand = (string) config(\Datacrest\Automation\Config\Automation::class)->brandCode;
            if ($brand === '' || $slug === '') {
                return null;
            }
            $cache = cache();
            $map   = $cache->get(self::cacheKey($brand));
            if (! is_array($map)) {
                $map = [];
                foreach (db_connect()->query('SELECT from_slug, code, to_slug FROM seo_redirects WHERE brand_code = ? AND active = 1', [$brand])->getResultArray() as $r) {
                    $map[$r['from_slug']] = [(int) $r['code'], $r['to_slug']];
                }
                $cache->save(self::cacheKey($brand), $map, 3600);
            }
            if (! isset($map[$slug])) {
                return null;
            }

            return ['code' => $map[$slug][0], 'to' => $map[$slug][1]];
        } catch (Throwable) {
            return null;
        }
    }
}
