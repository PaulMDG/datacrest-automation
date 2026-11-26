<?php

/**
 * Test bootstrap: loads the local, uncommitted .env.testing (test database credentials) into the environment,
 * then boots CodeIgniter's own test bootstrap using the framework's starter app (no live site code is loaded).
 */
$envFile = __DIR__ . '/../.env.testing';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || ! str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        $v = trim($v, "'\"");
        putenv("{$k}={$v}");
        $_ENV[$k] = $_SERVER[$k] = $v;
    }
}

chdir(__DIR__ . '/..');
require __DIR__ . '/../vendor/codeigniter4/framework/system/Test/bootstrap.php';
