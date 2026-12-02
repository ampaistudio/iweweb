<?php
declare(strict_types=1);

final class LocalMaintenance {
    public const CRON_HEARTBEAT_TTL = 660;

    public static function productionEnabled(array $config): bool {
        return ($config['maintenance']['production'] ?? false) === true;
    }

    public static function activeRelease(array $config): ?string {
        $localPreview = PHP_SAPI === 'cli-server' && getenv('IWE_LOCAL_RELEASES') === '1'
            && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        if (!$localPreview && !self::productionEnabled($config)) return null;

        try {
            $directory = self::directory();
        } catch (RuntimeException $error) {
            error_log($error->getMessage());
            return null;
        }
        // Cron replaces this symlink in another process. PHP-FPM caches realpath across requests.
        $link = $directory . '/active';
        clearstatcache(true, $link);
        $release = realpath($link);
        if ($release === false || dirname($release) !== $directory
            || !str_starts_with(basename($release), 'release-')
            || !is_readable($release . '/dist/index.html')
            || !is_readable($release . '/admin-panel/dist/index.html')
            || (self::productionEnabled($config) && !is_readable($release . '/release.json'))) {
            return null;
        }
        return $release;
    }

    public static function directory(): string {
        $root = dirname(__DIR__, 3);
        $config = require $root . '/api/config/config.php';
        $configured = (string)($config['storage']['backups_dir'] ?? '');
        $private = str_starts_with($configured, '/') ? realpath($configured) : false;
        if (!$private || $private === $root || str_starts_with($private, $root . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Se requiere un directorio privado de respaldos fuera del sitio.');
        }
        $path = $private . '/maintenance-' . substr(hash('sha256', $root), 0, 20);
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException('No se pudo crear el directorio de mantenimiento.');
        }
        if (is_link($path) || (fileperms($path) & 0077) !== 0 ||
            (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())) {
            throw new RuntimeException('Directorio de mantenimiento inseguro.');
        }
        return realpath($path) ?: $path;
    }

    public static function handle(string $method, array $config): void {
        $production = self::productionEnabled($config);
        if (!$production && (PHP_SAPI !== 'cli-server'
            || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true))) {
            jsonError('El ejecutor no está habilitado en este entorno.', 503);
        }
        header('Cache-Control: no-store');
        $file = self::directory() . '/state.sqlite';
        if (!is_file($file)) jsonError('El ejecutor está desconectado.', 503);
        $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=5000');
        $onlineSince = time() - ($production ? self::CRON_HEARTBEAT_TTL : 90);
        if ($method === 'POST') {
            if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
                jsonError('Se requiere una solicitud JSON.', 415);
            }
            $payload = json_decode(file_get_contents('php://input'), true);
            if (!is_array($payload) || count($payload) !== 1) jsonError('Acción inválida.', 400);
            if (($payload['start'] ?? null) === true) {
                $query = $db->prepare('UPDATE control SET requested=1 WHERE heartbeat>=? AND running=0 AND requested=0');
            } elseif (is_bool($payload['automatic'] ?? null)) {
                $query = $db->prepare('UPDATE control SET automatic=' . (int)$payload['automatic'] . ' WHERE heartbeat>=?');
            } else {
                jsonError('Acción inválida.', 400);
            }
            $query->execute([$onlineSince]);
            if (!$query->rowCount()) jsonError('Ejecutor ocupado o desconectado.', 409);
        }
        $row = $db->query('SELECT * FROM control WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!$row) jsonError('El ejecutor se está inicializando.', 503);
        $queued = (bool)$row['requested'];
        $running = (bool)$row['running'];
        $online = (int)$row['heartbeat'] >= $onlineSince;
        $progress = json_decode($row['progress'] ?? '', true) ?: [];
        $phase = $queued ? 'queued' : ($progress['phase'] ?? ($running ? 'checking' : 'idle'));
        $started = (int)$row['last_run'];
        $end = $running ? ($online ? time() : (int)$row['heartbeat']) : ($progress['finishedAt'] ?? null);
        $elapsed = !$queued && $started > 0 && $end !== null ? max(0, $end - $started) : null;

        jsonSuccess([
            'release' => basename(self::activeRelease($config) ?? 'baseline'),
            'automatic' => (bool)$row['automatic'],
            'busy' => $running || $queued,
            'online' => $online,
            'message' => $queued ? 'Actualización en cola. Esperando al ejecutor…' : $row['message'],
            'phase' => $phase,
            'elapsedSeconds' => $elapsed,
            'applied' => $queued ? null : ($progress['applied'] ?? null),
            'batches' => $queued ? null : ($progress['batches'] ?? null),
            'deferred' => $queued ? null : ($progress['deferred'] ?? null),
        ]);
    }
}
