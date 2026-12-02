<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3 || !filter_var($argv[2], FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Uso: php crear-admin.php /ruta/al/document-root correo-del-administrador\n");
    exit(2);
}
if (function_exists('stream_isatty') && stream_isatty(STDIN)) {
    fwrite(STDERR, "Ingresá la contraseña nueva y pulsá Enter.\n");
}
$password = rtrim((string)fgets(STDIN), "\r\n");
if (strlen($password) < 16 || strlen($password) > 72) {
    fwrite(STDERR, "La contraseña debe tener entre 16 y 72 bytes.\n");
    exit(2);
}
$root = realpath($argv[1]);
if ($root === false || !is_file($root . '/api/config/config.php')) {
    fwrite(STDERR, "No se encontró la instalación.\n");
    exit(2);
}
$config = require $root . '/api/config/config.php';
require $root . '/api/config/database.php';
$pdo = Database::getConnection($config['db']);
$query = $pdo->prepare(
    "INSERT INTO users (email, password_hash, display_name, role, must_change_password)
     VALUES (?, ?, 'Administración IWE', 'admin', 0)"
);
$query->execute([$argv[2], password_hash($password, PASSWORD_DEFAULT)]);
fwrite(STDOUT, "Administrador creado.\n");
