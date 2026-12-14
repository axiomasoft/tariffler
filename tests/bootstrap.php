<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
if (getenv('DB_CONNECTION') !== false || getenv('PG_IMAGE') === false) {
    return;
}
[$host, $db, $user, $pass] = ['127.0.0.1', 'tariffler_test', 'tariffler', 'tariffler_ci'];
$container = trim((string) shell_exec(sprintf('docker run --detach --rm --publish %s::5432 --env POSTGRES_DB=%s --env POSTGRES_USER=%s --env POSTGRES_PASSWORD=%s %s -c max_connections=300', escapeshellarg($host), escapeshellarg($db), escapeshellarg($user), escapeshellarg($pass), escapeshellarg((string) getenv('PG_IMAGE')))));
if ($container === '') {
    throw new RuntimeException('Failed to start shared PG19 container for PHPUnit.');
}
register_shutdown_function(static fn () => shell_exec('docker stop '.escapeshellarg($container).' >/dev/null 2>&1'));
$binding = trim((string) shell_exec('docker port '.escapeshellarg($container).' 5432/tcp'));
$port = substr($binding, (int) strrpos($binding, ':') + 1);
$pdo = null;
for ($i = 0; $i < 60 && ! $pdo instanceof PDO; $i++) {
    try {
        $pdo = new PDO("pgsql:host=$host;port=$port;dbname=$db", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException) {
        usleep(500_000);
    }
}
if (! $pdo instanceof PDO || (int) $pdo->query("SELECT current_setting('server_version_num')::int")->fetchColumn() < 190000) {
    throw new RuntimeException('Shared PG19 container unavailable or below PostgreSQL 19.');
}
$pdo->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ax_migrator') THEN CREATE ROLE ax_migrator LOGIN SUPERUSER PASSWORD 'tariffler_ci'; END IF; END \$\$");
foreach (['DB_CONNECTION' => 'pgsql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $db, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $pass, 'PARITONE_MIGRATOR_USER' => 'ax_migrator', 'PARITONE_MIGRATOR_PASSWORD' => $pass, 'TARIFFLER_PG_CONTAINER' => $container] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}
