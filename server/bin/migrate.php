<?php

// Creates or upgrades the database schema. Idempotent (CREATE TABLE IF NOT EXISTS plus guarded
// ALTERs), so it is safe to run on every deploy and from several replicas at once.
//
//   php bin/migrate.php           apply the schema
//   php bin/migrate.php --check   read-only: exit 1 if the database is unreachable or tables are missing
//
// Exit codes: 0 success, 1 failure (message on stderr), 2 usage.

use Zieren\WYT\Infrastructure\Http\App;
use Zieren\WYT\Infrastructure\Persistence\DatabaseInitializer;

require_once __DIR__ . '/../bootstrap/composer.php';

$arguments = array_slice($argv, 1);
$check = in_array('--check', $arguments, true);
if (array_diff($arguments, ['--check'])) {
    fwrite(STDERR, "Usage: php bin/migrate.php [--check]\n");
    exit(2);
}

try {
    $app = App::create(__DIR__ . '/../bootstrap');
    $initializer = $app->getContainer()->get(DatabaseInitializer::class);

    if ($check) {
        $missing = $initializer->missingTables();
        if ($missing) {
            fwrite(STDERR, 'Schema is not up to date; missing tables: ' . implode(', ', $missing) . "\n");
            exit(1);
        }
        echo "Database reachable, schema complete.\n";
        exit(0);
    }

    $initializer->initialize();
    echo "Database initialized.\n";
} catch (Throwable $error) {
    // App::create reports unmet requirements as HTML for the browser; make it readable here.
    $message = trim(html_entity_decode(strip_tags(str_replace(['</p>', '</li>'], "\n", $error->getMessage()))));
    fwrite(STDERR, 'Migration failed: ' . $message . "\n");
    exit(1);
}
