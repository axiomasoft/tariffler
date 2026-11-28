<?php

declare(strict_types=1);

[$script, $dist, $output] = $argv;
$directory = $dist === '' ? false : realpath($dist);
if ($directory === false || ! is_file("$directory/packages.json")) {
    fwrite(STDERR, "Missing Composer index in candidate: $dist\n");
    exit(1);
}

$feed = json_decode(file_get_contents("$directory/packages.json"), true, flags: JSON_THROW_ON_ERROR);
if (empty($feed['packages']['axiomasoft/tariffler'])) {
    throw new RuntimeException('The candidate Composer index must contain the core profile.');
}

foreach ($feed['packages'] as &$versions) {
    foreach ($versions as &$manifest) {
        $name = $manifest['dist']['url'] ?? '';
        if ($name === '' || basename($name) !== $name || ! is_file("$directory/$name")) {
            throw new RuntimeException("Missing candidate archive: $name");
        }
        $manifest['dist']['url'] = "file://$directory/$name";
    }
    unset($manifest);
}
unset($versions);

if (file_put_contents($output, json_encode($feed, JSON_THROW_ON_ERROR)) === false) {
    throw new RuntimeException("Cannot write local Composer index: $output");
}
