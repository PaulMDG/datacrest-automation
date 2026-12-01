<?php
// The 3 AUTO_COURSE wiring edits from the runbook, for ONE site copy:
//   php apply_wiring.php <site-root> <engine-src-path>
// Each anchor must match exactly once, or nothing is written. Backups: *.pre-automation.
[$_, $root, $src] = $argv + [null, null, null];
$root = rtrim((string) $root, '/');
if (! is_file("$root/app/Config/Autoload.php") || ! is_dir((string) $src)) { fwrite(STDERR, "usage: php apply_wiring.php <site-root> <engine-src>\n"); exit(1); }

$edits = [
    'app/Config/Autoload.php' => [[
        "        APP_NAMESPACE => APPPATH,\n",
        "        APP_NAMESPACE => APPPATH,\n        'Datacrest\\Automation' => " . var_export(rtrim($src, '/'), true) . ", // AUTO_COURSE module (outside the web root)\n",
    ]],
    'app/Config/Filters.php' => [[
        "        'adminauth'     => \\App\\Filters\\AdminAuth::class,\n",
        "        'adminauth'     => \\App\\Filters\\AdminAuth::class,\n        'automation'    => \\Datacrest\\Automation\\Filters\\AutomationFilter::class, // AUTO_COURSE\n",
    ]],
    'app/Config/Routes.php' => [[
        "if (file_exists(APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php'))",
        "// AUTO_COURSE (Datacrest): /admin/automation/... pages. Without automation.brandCode in .env they return 404.\n"
        . "\\Datacrest\\Automation\\Config\\AutomationRoutes::register(\$routes);\n\n"
        . "if (file_exists(APPPATH . 'Config/' . ENVIRONMENT . '/Routes.php'))",
    ]],
];

$new = [];
foreach ($edits as $rel => $pairs) {
    $s = file_get_contents("$root/$rel");
    if (str_contains($s, 'Datacrest\\Automation')) { fwrite(STDERR, "$rel already wired: nothing changed\n"); exit(2); }
    foreach ($pairs as [$old, $rep]) {
        $n = substr_count($s, $old);
        if ($n !== 1) { fwrite(STDERR, "$rel: anchor found $n times, expected 1. Nothing was written.\n"); exit(3); }
        $s = str_replace($old, $rep, $s);
    }
    $new[$rel] = $s;
}
foreach ($new as $rel => $s) {
    copy("$root/$rel", "$root/$rel.pre-automation");
    file_put_contents("$root/$rel", $s);
    echo "patched $rel\n";
}
