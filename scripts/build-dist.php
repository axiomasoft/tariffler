<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dist = getenv('TARIFFLER_DIST') ?: $root.'/build/dist';
$release = json_decode(file_get_contents("$root/resources/distribution/packages.json"), true, flags: JSON_THROW_ON_ERROR)['packages'];

exec('git -C '.escapeshellarg($root).' rev-parse --verify HEAD', $revision, $exit);
if ($exit !== 0 || count($revision) !== 1) {
    throw new RuntimeException('Cannot identify the source commit.');
}

// ZIP DOS timestamps use the process time zone and cannot represent dates before 1980.
putenv('TZ=UTC');
date_default_timezone_set('UTC');
$sourceEpoch = getenv('SOURCE_DATE_EPOCH');
if ($sourceEpoch !== false && ! ctype_digit($sourceEpoch)) {
    throw new RuntimeException('SOURCE_DATE_EPOCH must be a Unix timestamp.');
}
$epoch = max(315532800, (int) $sourceEpoch);
if ($epoch > 4354819198) {
    throw new RuntimeException('SOURCE_DATE_EPOCH exceeds the ZIP timestamp range.');
}
if (! is_dir($dist) && ! mkdir($dist, 0777, true)) {
    throw new RuntimeException("Cannot create dist directory: $dist");
}

$versions = array_keys($release['axiomasoft/tariffler']['versions']);
[$coreVersion] = $versions;
$feed = ['candidate' => ['commit' => $revision[0], 'source_date_epoch' => $epoch], 'packages' => []];
foreach ($release as $name => $package) {
    foreach ($package['versions'] as $version => $source) {
        $base = "$root/$source";
        $manifest = json_decode(file_get_contents("$base/composer.json"), true, flags: JSON_THROW_ON_ERROR);
        if ($manifest['name'] !== $name) {
            throw new RuntimeException("Unexpected package name in $source/composer.json");
        }
        $manifest['version'] = $version;
        if (isset($manifest['require']['axiomasoft/tariffler'])) {
            $manifest['require']['axiomasoft/tariffler'] = $coreVersion;
        }

        $archivePath = $dist.'/'.basename($name)."-$version.zip";
        $archive = new ZipArchive;
        if ($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Cannot open archive: $archivePath");
        }
        $entries = ['composer.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n"];
        foreach (['config', 'database/migrations', 'src'] as $path) {
            if (! is_dir("$base/$path")) {
                continue;
            }
            $directory = new RecursiveDirectoryIterator("$base/$path", FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($directory) as $file) {
                if ($file->isLink() || ! $file->isFile()) {
                    throw new RuntimeException('Unexpected distribution entry: '.$file->getPathname());
                }
                $entries[substr($file->getPathname(), strlen($base) + 1)] = file_get_contents($file->getPathname());
            }
        }
        foreach ($package['migrations'] as $migration) {
            if (! isset($entries["database/migrations/$migration"])) {
                throw new RuntimeException("Missing required migration in $name: $migration");
            }
        }
        ksort($entries, SORT_STRING);
        foreach ($entries as $file => $bytes) {
            $entry = "tariffler/$file";
            if ($bytes === false || ! $archive->addFromString($entry, $bytes)
                || ! $archive->setCompressionName($entry, ZipArchive::CM_STORE)
                || ! $archive->setMtimeName($entry, $epoch)
                || ! $archive->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100644 << 16)
            ) {
                throw new RuntimeException("Cannot archive $source/$file");
            }
        }
        if (! $archive->close() || ($contents = file_get_contents($archivePath)) === false) {
            throw new RuntimeException("Cannot write archive: $archivePath");
        }
        $manifest['dist'] = [
            'type' => 'zip',
            // The URL retains its meaning after moving the feed to another directory.
            'url' => 'data:application/zip;base64,'.base64_encode($contents),
            'shasum' => hash('sha256', $contents),
        ];
        $feed['packages'][$name][$version] = $manifest;
    }
}
if (file_put_contents("$dist/packages.json", json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false) {
    throw new RuntimeException("Cannot write Composer index: $dist/packages.json");
}
