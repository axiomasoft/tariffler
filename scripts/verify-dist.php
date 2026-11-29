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
$packages = $feed['packages'] ?? [];
$profile = ['axiomasoft/tariffler' => 'tariffler', 'axiomasoft/tariffler-quotas' => 'tariffler-quotas'];
if (! is_array($packages) || array_diff_key($profile, $packages) !== [] || array_diff_key($packages, $profile) !== []) {
    throw new RuntimeException('The candidate Composer index must contain the core and quotas packages.');
}

foreach ($profile as $package => $name) {
    $versions = $packages[$package];
    if (! is_array($versions) || $versions === []) {
        throw new RuntimeException("Missing versions for candidate package: $package");
    }
    foreach ($versions as $version => $manifest) {
        if (preg_match('/\A[0-9][0-9A-Za-z.+-]*\z/', (string) $version) !== 1) {
            throw new RuntimeException("Invalid candidate version: $version");
        }

        $archive = "$directory/$name-$version.zip";
        if (! is_file($archive) || ($contents = file_get_contents($archive)) === false) {
            throw new RuntimeException("Missing or unreadable candidate archive: $archive");
        }

        $distribution = $manifest['dist'] ?? [];
        if (($distribution['shasum'] ?? null) !== sha1($contents)) {
            throw new RuntimeException("Candidate archive checksum mismatch: $archive");
        }

        if (($distribution['type'] ?? null) !== 'zip'
            || ($distribution['url'] ?? null) !== 'data:application/zip;base64,'.base64_encode($contents)
        ) {
            throw new RuntimeException("Composer index does not embed the candidate archive: $archive");
        }
    }
}

echo $index.PHP_EOL;
