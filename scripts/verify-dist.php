<?php

declare(strict_types=1);

set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});

$dist = $argv[1] ?? '';
$directory = $dist === '' ? false : realpath($dist);
if ($directory === false || ! is_file("$directory/packages.json")) {
    throw new RuntimeException("Missing Composer index in candidate: $dist");
}

$index = "$directory/packages.json";
$feed = json_decode(file_get_contents($index), true, flags: JSON_THROW_ON_ERROR);
$release = json_decode(file_get_contents(dirname(__DIR__).'/resources/distribution/packages.json'), true, flags: JSON_THROW_ON_ERROR)['packages'];
$packages = $feed['packages'] ?? [];
if (! is_array($packages) || array_diff_key($release, $packages) !== [] || array_diff_key($packages, $release) !== []) {
    throw new RuntimeException('The Composer index must contain all candidate packages.');
}
if (preg_match('/\A[0-9a-f]{40,64}\z/', $feed['candidate']['commit'] ?? '') !== 1) {
    throw new RuntimeException('Invalid candidate source commit.');
}
[$coreVersion] = array_keys($release['axiomasoft/tariffler']['versions']);
$archives = [];
foreach ($packages as $package => $versions) {
    if (! is_array($versions) || array_diff_key($release[$package]['versions'], $versions) !== []
        || array_diff_key($versions, $release[$package]['versions']) !== []) {
        throw new RuntimeException("Unexpected candidate version set for $package");
    }
    foreach ($versions as $version => $manifest) {
        $archivePath = "$directory/".basename($package)."-$version.zip";
        $archives[] = basename($archivePath);
        if (! is_file($archivePath) || ($contents = file_get_contents($archivePath)) === false) {
            throw new RuntimeException("Missing or unreadable candidate archive: $archivePath");
        }
        $distribution = $manifest['dist'] ?? [];
        if (($distribution['shasum'] ?? null) !== hash('sha256', $contents)) {
            throw new RuntimeException("Candidate archive checksum mismatch: $archivePath");
        }
        if (($distribution['type'] ?? null) !== 'zip'
            || ($distribution['url'] ?? null) !== 'data:application/zip;base64,'.base64_encode($contents)) {
            throw new RuntimeException("Composer index does not embed the candidate archive: $archivePath");
        }

        $archive = new ZipArchive;
        if ($archive->open($archivePath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException("Invalid candidate archive: $archivePath");
        }
        foreach ($release[$package]['migrations'] as $migration) {
            if ($archive->locateName("tariffler/database/migrations/$migration") === false) {
                throw new RuntimeException("Missing required migration in $archivePath: $migration");
            }
        }
        $bytes = $archive->getFromName('tariffler/composer.json');
        $archive->close();
        $metadata = $manifest;
        unset($metadata['dist']);
        if ($bytes === false || json_decode($bytes, true, flags: JSON_THROW_ON_ERROR) !== $metadata
            || ($metadata['name'] ?? null) !== $package || ($metadata['version'] ?? null) !== $version
            || ($package !== 'axiomasoft/tariffler' && ($metadata['require']['axiomasoft/tariffler'] ?? null) !== $coreVersion)) {
            throw new RuntimeException("Invalid archive manifest in $archivePath");
        }

        // Composer's ZIP downloader expects SHA-1 in this field. Adapt only the verified index.
        $feed['packages'][$package][$version]['dist']['shasum'] = sha1($contents);
    }
}
if (array_diff(array_map('basename', glob("$directory/*.zip")), $archives) !== []) {
    throw new RuntimeException("Unexpected ZIP in candidate: $directory");
}

if (isset($argv[2])) {
    if (file_exists($argv[2])) {
        throw new RuntimeException("Composer index output already exists: $argv[2]");
    }
    $projection = json_encode($feed, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    if (file_put_contents($argv[2], $projection) === false) {
        throw new RuntimeException("Cannot write Composer-compatible index: $argv[2]");
    }
}
echo $index.PHP_EOL;
