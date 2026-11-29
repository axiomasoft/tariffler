<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$dist = getenv('TARIFFLER_DIST') ?: $root.'/build/dist';
$version = '0.1.0';

if (! is_dir($dist) && ! mkdir($dist, 0777, true)) {
    throw new RuntimeException("Cannot create dist directory: $dist");
}

$feed = ['packages' => []];
foreach ([
    'core' => 'tariffler',
    'quotas' => 'tariffler-quotas',
    'sponsorship' => 'tariffler-sponsorship',
] as $package => $archiveName) {
    $base = "packages/$package";
    $manifest = json_decode(file_get_contents("$root/$base/composer.json"), true, flags: JSON_THROW_ON_ERROR);
    $files = ["$base/composer.json"];
    foreach (['config', 'database/migrations', 'src'] as $path) {
        if (! is_dir("$root/$base/$path")) {
            continue;
        }
        $directory = new RecursiveDirectoryIterator("$root/$base/$path", FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($directory) as $file) {
            if ($file->isFile() && ! $file->isLink()) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }
    sort($files);

    $archive = new ZipArchive;
    $archivePath = "$dist/$archiveName-$version.zip";
    if ($archive->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Cannot open archive: $archivePath");
    }
    foreach ($files as $file) {
        $entry = "tariffler/$file";
        if (! $archive->addFile("$root/$file", $entry) || ! $archive->setMtimeName($entry, 315532800)) {
            throw new RuntimeException("Cannot archive $file");
        }
    }
    if (! $archive->close()) {
        throw new RuntimeException("Cannot write archive: $archivePath");
    }

    $archiveContents = file_get_contents($archivePath);
    if ($archiveContents === false) {
        throw new RuntimeException("Cannot read archive: $archivePath");
    }

    $manifest['version'] = $version;
    foreach ($manifest['autoload']['psr-4'] as &$namespacePath) {
        $namespacePath = "$base/$namespacePath";
    }
    unset($namespacePath);
    if ($package === 'sponsorship' && isset($manifest['require']['axiomasoft/tariffler'])) {
        $manifest['require']['axiomasoft/tariffler'] = $version;
    }
    $manifest['dist'] = [
        'type' => 'zip',
        // An embedded URL keeps the Composer feed usable from any working directory after relocation.
        'url' => 'data:application/zip;base64,'.base64_encode($archiveContents),
        'shasum' => sha1($archiveContents),
    ];
    $feed['packages'][$manifest['name']][$version] = $manifest;
}
if (file_put_contents("$dist/packages.json", json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false) {
    throw new RuntimeException("Cannot write Composer index: $dist/packages.json");
}
