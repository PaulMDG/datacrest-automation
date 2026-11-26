<?php

/**
 * Read-only Google Drive check for both sites' course import folders (creates, changes and deletes nothing).
 * Run after moving the folders to a Shared Drive:   php8.5 bin/drive-check.php
 *
 * For each site it reports: can the robot see the folder and sheet, is it in a Shared Drive, can it add files,
 * and how many files the importer's CURRENT folder query returns compared with a Shared-Drive-aware query.
 */

const SITES = [
    'SFA' => '/var/www/skillsforafrica.org/core',
    'DA'  => '/var/www/data-afriqueconsultancy.org/core',
];
const KEY = '/var/www/skillsforafrica.org/core/google-service-account.json'; // shared robot key (path from CourseImport)

defined('ROOTPATH') || define('ROOTPATH', '/var/www/skillsforafrica.org/core/');
require '/var/www/skillsforafrica.org/core/app/Libraries/GoogleApi.php';

/** Reads a public string property from a site's Config/CourseImport.php without loading CodeIgniter. */
function cfg(string $core, string $name): string
{
    $src = (string) file_get_contents("{$core}/app/Config/CourseImport.php");

    return preg_match('/\$' . $name . '\s*=\s*\'([^\']*)\'/', $src, $m) ? $m[1] : '';
}

$g   = new App\Libraries\GoogleApi(KEY);
$get = new ReflectionMethod($g, 'get');
$call = static fn (string $url, array $q = []) => $get->invoke($g, $url, $q);

$about = $call('https://www.googleapis.com/drive/v3/about', ['fields' => 'storageQuota(limit)']);
echo 'Robot: ' . $g->robotEmail() . ' (own storage limit: ' . ($about['storageQuota']['limit'] ?? '?') . " bytes)\n";

$problems = 0;
foreach (SITES as $site => $core) {
    $folder = cfg($core, 'docsFolderId');
    $sheet  = cfg($core, 'spreadsheetId');
    echo "\n== {$site}\n";
    try {
        $f = $call("https://www.googleapis.com/drive/v3/files/{$folder}", [
            'fields' => 'name,driveId,capabilities(canAddChildren,canListChildren)', 'supportsAllDrives' => 'true']);
        $shared = isset($f['driveId']);
        echo "  folder \"{$f['name']}\": " . ($shared ? 'in a Shared Drive' : 'in My Drive (robot cannot upload here)')
            . ', robot can add files: ' . (($f['capabilities']['canAddChildren'] ?? false) ? 'yes' : 'NO') . "\n";

        $q = ['q' => "'{$folder}' in parents and trashed = false", 'fields' => 'files(id)', 'pageSize' => 1000,
              'supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true'];
        $now = count($call('https://www.googleapis.com/drive/v3/files', $q)['files'] ?? []);
        $all = count($call('https://www.googleapis.com/drive/v3/files', $q + ['corpora' => 'allDrives'])['files'] ?? []);
        echo "  files the importer sees now: {$now}; with Shared Drive search: {$all}\n";
        if ($now < $all) {
            $problems++;
            echo "  !! The importer would miss " . ($all - $now) . " file(s): GoogleApi::listFolder() needs corpora=allDrives.\n";
        }
        if ($shared && ! ($f['capabilities']['canAddChildren'] ?? false)) {
            $problems++;
            echo "  !! Add the robot to the Shared Drive as Content manager.\n";
        }

        $s = $call("https://sheets.googleapis.com/v4/spreadsheets/{$sheet}", ['fields' => 'properties.title']);
        echo '  sheet "' . ($s['properties']['title'] ?? '?') . "\": readable\n";
    } catch (Throwable $e) {
        $problems++;
        echo '  !! ' . $e->getMessage() . "\n";
    }
}

echo $problems ? "\n{$problems} problem(s) found.\n" : "\nAll good.\n";
exit($problems ? 1 : 0);
