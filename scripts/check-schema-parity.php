<?php

declare(strict_types=1);

set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});

$root = dirname(__DIR__);
$manifestPath = "$root/migrations/manifest.json";
$sqlDir = "$root/migrations/pg19";
$distManifestPath = "$root/resources/distribution/packages.json";
$archiveAppPath = "$root/tests/Consumer/ArchiveApplication.php";

$manifestRaw = file_get_contents($manifestPath);
if ($manifestRaw === false) {
    throw new RuntimeException("Cannot read $manifestPath");
}
$manifest = json_decode($manifestRaw, true, flags: JSON_THROW_ON_ERROR);
if (! is_array($manifest)
    || count($manifest) !== 9
    || ($manifest['format'] ?? null) !== 'paritone-migrations.v1'
    || ($manifest['dialect'] ?? null) !== 'pg19'
    || ($manifest['owned_prefixes'] ?? null) !== ['trf_']
    || ! is_array($manifest['migrations'] ?? null)
    || ! array_is_list($manifest['migrations'])
    || $manifest['migrations'] === []) {
    throw new RuntimeException('Invalid migrations/manifest.json header.');
}

$sqlFiles = [];
$lastVersion = 0;
foreach ($manifest['migrations'] as $entry) {
    if (! is_array($entry)
        || ! is_int($entry['version'] ?? null)
        || $entry['version'] <= $lastVersion
        || ! is_string($entry['file'] ?? null)
        || ! is_string($entry['sha256'] ?? null)) {
        throw new RuntimeException('Invalid migration entry in migrations/manifest.json.');
    }
    $lastVersion = $entry['version'];
    $file = $entry['file'];
    $contents = file_get_contents("$sqlDir/$file");
    if ($contents === false || trim($contents) === '') {
        throw new RuntimeException("Missing or empty Paritone SQL migration: $file");
    }
    if (hash('sha256', $contents) !== $entry['sha256']) {
        throw new RuntimeException("SHA-256 mismatch for migrations/pg19/$file");
    }
    $sqlFiles[$file] = $contents;
}

$onDiskSql = array_map('basename', glob("$sqlDir/*.sql") ?: []);
sort($onDiskSql);
$listedSql = array_keys($sqlFiles);
sort($listedSql);
if ($onDiskSql !== $listedSql) {
    throw new RuntimeException('migrations/pg19/*.sql does not match migrations/manifest.json: '
        .json_encode(['on_disk' => $onDiskSql, 'listed' => $listedSql], JSON_THROW_ON_ERROR));
}

$paritoneTables = [];
foreach ($sqlFiles as $contents) {
    if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(trf_[a-z0-9_]+)/i', $contents, $matches) > 0) {
        foreach ($matches[1] as $table) {
            $paritoneTables[] = strtolower($table);
        }
    }
}
$paritoneTables = array_values(array_unique($paritoneTables));
sort($paritoneTables);

$laravelTables = [];
$distRaw = file_get_contents($distManifestPath);
if ($distRaw === false) {
    throw new RuntimeException("Cannot read $distManifestPath");
}
$distManifest = json_decode($distRaw, true, flags: JSON_THROW_ON_ERROR);
$packages = is_array($distManifest) && is_array($distManifest['packages'] ?? null) ? $distManifest['packages'] : [];

foreach (['core', 'quotas', 'sponsorship'] as $pkg) {
    $dir = "$root/packages/$pkg/database/migrations";
    $files = array_map('basename', glob("$dir/*.php") ?: []);
    sort($files);
    $distKey = $pkg === 'core' ? 'axiomasoft/tariffler' : "axiomasoft/tariffler-$pkg";
    $declared = $packages[$distKey]['migrations'] ?? null;
    if (! is_array($declared)) {
        throw new RuntimeException("Missing migrations list for $distKey in resources/distribution/packages.json.");
    }
    $missingInDist = array_values(array_diff($files, $declared));
    if ($missingInDist !== []) {
        throw new RuntimeException("Migrations missing from resources/distribution/packages.json ($distKey): ".implode(', ', $missingInDist));
    }
    foreach ($files as $file) {
        $php = file_get_contents("$dir/$file");
        if ($php === false) {
            throw new RuntimeException("Cannot read $dir/$file");
        }
        if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:\{|"|\'|\$)?(trf_[a-z0-9_]+)/i', $php, $matches) > 0) {
            foreach ($matches[1] as $table) {
                $laravelTables[] = strtolower($table);
            }
        }
        if (preg_match_all('/->create\(\s*[\'"](trf_[a-z0-9_]+)[\'"]/i', $php, $matches) > 0) {
            foreach ($matches[1] as $table) {
                $laravelTables[] = strtolower($table);
            }
        }
        if (preg_match_all('/\$([a-z_][a-z0-9_]*)\s*=\s*.*?wrapTable\(\s*[\'"](trf_[a-z0-9_]+)[\'"]\s*\)/i', $php, $varMatches, PREG_SET_ORDER) > 0) {
            foreach ($varMatches as $match) {
                if (preg_match('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?\$'.preg_quote($match[1], '/').'\b/i', $php) === 1) {
                    $laravelTables[] = strtolower($match[2]);
                }
            }
        }
    }
}
$laravelTables = array_values(array_unique($laravelTables));
sort($laravelTables);

if ($paritoneTables !== $laravelTables) {
    throw new RuntimeException('Schema parity mismatch between Laravel migrations and Paritone SQL: '
        .json_encode([
            'only_in_laravel' => array_values(array_diff($laravelTables, $paritoneTables)),
            'only_in_paritone' => array_values(array_diff($paritoneTables, $laravelTables)),
        ], JSON_THROW_ON_ERROR));
}

$archiveApp = file_get_contents($archiveAppPath);
if ($archiveApp === false) {
    throw new RuntimeException("Cannot read $archiveAppPath");
}
if (preg_match('/public function tables\(.*?\n    \}/s', $archiveApp, $methodMatch) !== 1) {
    throw new RuntimeException('Could not locate ArchiveApplication::tables().');
}
preg_match_all("/'(trf_[a-z0-9_]+)'/", $methodMatch[0], $consumerMatches);
$consumerTables = array_values(array_unique($consumerMatches[1]));
sort($consumerTables);

if ($consumerTables !== $laravelTables) {
    throw new RuntimeException('ArchiveApplication::tables() mismatch with migrations: '
        .json_encode([
            'missing_in_consumer' => array_values(array_diff($laravelTables, $consumerTables)),
            'extra_in_consumer' => array_values(array_diff($consumerTables, $laravelTables)),
        ], JSON_THROW_ON_ERROR));
}

echo sprintf("Schema parity OK: %d tables across %d Paritone SQL migrations, Laravel migrations, distribution manifest, and consumer suite.\n",
    count($laravelTables), count($sqlFiles));
