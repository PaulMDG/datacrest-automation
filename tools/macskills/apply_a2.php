<?php
// A2 (Macskills importer change for AUTO_COURSE), applied to ONE site copy: php apply_a2.php <site-root>
// Each replacement must match exactly once, or nothing is written. Backups: *.pre-automation next to each file.
// Every file and its folder must be writable, and every backup is made before any file is changed. If a write still
// fails, the files already changed are put back from their backups and the tool exits non-zero (exit 4 or 5).
$root = rtrim($argv[1] ?? '', '/');
if ($root === '' || ! is_file("$root/app/Libraries/CourseImporter.php")) { fwrite(STDERR, "usage: php apply_a2.php <site-root>\n"); exit(1); }

$edits = [
    'app/Libraries/CourseImporter.php' => [
        // 1. optional 5th constructor argument
        ["        private bool \$autoPost = false,\n    ) {",
         "        private bool \$autoPost = false,\n        private array \$extraFolderIds = [], // AUTO_COURSE: e.g. the \"AI generated courses\" folder\n    ) {"],
        // 2. scan() reads the main folder plus the extra folders
        ["        foreach (\$this->g->listFolder(\$this->docsFolderId) as \$f) {",
         "        \$complete = true;\n        foreach (\$this->listAllFiles(\$complete, \$summary['fileErrors']) as \$f) {"],
        // 3. an unreadable extra folder never marks rows \"No longer in Word file\"
        ["            if (\$r['key'] !== '' && ! isset(",
         "            if (\$complete && \$r['key'] !== '' && ! isset("],
        // 4. helpers, added before the sheet-layout section
        ["    // ------------------------------------------------------------------ sheet layout",
         <<<'PHP'
    /**
     * Word files from the main folder and from $extraFolderIds, each file once (AUTO_COURSE, Macskills adapter A2).
     * The main folder behaves exactly as before (an error there still stops the scan). If an EXTRA folder cannot be
     * listed, $complete becomes false so this run does not mark any row "No longer in Word file".
     *
     * @param list<string> $fileErrors
     * @return list<array<string, mixed>>
     */
    private function listAllFiles(bool &$complete, array &$fileErrors): array
    {
        $files = [];
        foreach ($this->g->listFolder($this->docsFolderId) as $f) {
            $files[$f['id']] = $f;
        }
        foreach (array_unique(array_filter(array_map('strval', $this->extraFolderIds))) as $folderId) {
            if ($folderId === $this->docsFolderId) {
                continue;
            }
            try {
                foreach ($this->g->listFolder($folderId) as $f) {
                    $files[$f['id']] ??= $f;
                }
            } catch (\Throwable $e) {
                $complete     = false;
                $fileErrors[] = "Extra folder {$folderId} could not be listed (" . $e->getMessage() . '); no rows were marked as gone this run';
            }
        }

        return array_values($files);
    }

    /**
     * Problems that stop a course from being posted, given the Word parser's notes for that course ($issues) and its
     * title. Used by AUTO_COURSE before it uploads a file, so it applies the same rules as scan().
     *
     * @param list<string> $issues
     * @return list<string>
     */
    public static function blockingIssues(array $issues, string $title): array
    {
        $out = array_values(array_filter(array_map('strval', $issues), static fn (string $s): bool => trim($s) !== ''));
        if (self::normalise($title) === '') {
            $out[] = 'course title is missing';
        }

        return $out;
    }

    // ------------------------------------------------------------------ sheet layout
PHP],
    ],
    'app/Commands/CourseImportRun.php' => [
        ["\$cfg->docsFolderId, \$cfg->autoPost);", "\$cfg->docsFolderId, \$cfg->autoPost, (array) (\$cfg->extraFolderIds ?? []));"],
    ],
    'app/Commands/CourseImportScan.php' => [
        ["\$cfg->docsFolderId, \$cfg->autoPost);", "\$cfg->docsFolderId, \$cfg->autoPost, (array) (\$cfg->extraFolderIds ?? []));"],
    ],
    'app/Config/CourseImport.php' => [
        ["    public bool \$autoPost",
         "    /** AUTO_COURSE: extra Drive folders the importer also reads (the brand's \"AI generated courses\" folder). */\n    public array \$extraFolderIds = [];\n\n    public bool \$autoPost"],
    ],
];

$new = [];
foreach ($edits as $rel => $pairs) {
    $src = @file_get_contents("$root/$rel");
    if ($src === false) { fwrite(STDERR, "$rel: cannot be read\nNothing was written.\n"); exit(4); }
    if (str_contains($src, 'extraFolderIds')) { fwrite(STDERR, "$rel already has extraFolderIds: nothing changed\n"); exit(2); }
    foreach ($pairs as [$old, $rep]) {
        $n = substr_count($src, $old);
        if ($n !== 1) { fwrite(STDERR, "$rel: anchor found $n times, expected 1: " . substr($old, 0, 70) . "\nNothing was written.\n"); exit(3); }
        $src = str_replace($old, $rep, $src);
    }
    $new[$rel] = $src;
}
// 1. Pre-flight: every file and every backup location must be writable, before anything is touched.
$problems = [];
foreach (array_keys($new) as $rel) {
    if (! is_writable("$root/$rel")) { $problems[] = "$rel is not writable by " . (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'this user') : 'this user'); }
    if (! is_writable(dirname("$root/$rel"))) { $problems[] = dirname($rel) . '/ is not writable (needed for the .pre-automation backup)'; }
}
if ($problems !== []) { fwrite(STDERR, implode("\n", $problems) . "\nNothing was written.\n"); exit(4); }

// 2. Back up every file before changing any.
foreach (array_keys($new) as $rel) {
    if (! @copy("$root/$rel", "$root/$rel.pre-automation")) { fwrite(STDERR, "$rel: backup to $rel.pre-automation failed\nNothing was patched.\n"); exit(4); }
}

// 3. Write; on any failure put back what was already changed.
$done = [];
foreach ($new as $rel => $src) {
    if (@file_put_contents("$root/$rel", $src) !== strlen($src)) {
        $done[] = $rel; // it may be half-written: restore it too
        foreach ($done as $r) {
            $ok = @copy("$root/$r.pre-automation", "$root/$r");
            fwrite(STDERR, ($ok ? "restored " : "COULD NOT RESTORE ") . "$r from $r.pre-automation\n");
        }
        fwrite(STDERR, "$rel: write FAILED; A2 is NOT applied.\n");
        exit(5);
    }
    $done[] = $rel;
}
foreach ($done as $rel) { echo "patched $rel\n"; }
