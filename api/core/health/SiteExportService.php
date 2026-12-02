<?php
declare(strict_types=1);

require_once __DIR__ . '/LocalMaintenance.php';

final class SiteExportService {
    private const EXPORT_NAME = 'iwe-sitio-\d{8}-\d{6}-[a-f0-9]{16}\.zip';
    private const TTL = 86400;

    public function __construct(
        private PDO $pdo,
        private array $config,
        private string $root,
        private string $directory,
        private HealthBackupService $backups,
    ) {}

    public function create(): string {
        $lock = fopen($this->directory . '/site-export.lock', 'c');
        if (!$lock) throw new RuntimeException('No se pudo preparar la exportación.');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new LogicException('Ya se está preparando una exportación.');
        }

        $name = 'iwe-sitio-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.zip';
        $temporary = $this->directory . '/' . $name . '.part';
        $sql = $this->directory . '/' . $name . '.sql';
        $zip = new ZipArchive();
        $zipOpen = false;
        $mask = umask(0077);
        try {
            foreach (glob($this->directory . '/iwe-sitio-*') ?: [] as $old) {
                if (preg_match('/\A' . self::EXPORT_NAME . '(?:\.(?:part|sql))?\z/', basename($old))
                    && is_file($old) && filemtime($old) < time() - self::TTL) @unlink($old);
            }
            $dump = fopen($sql, 'x');
            if (!$dump) throw new RuntimeException('No se pudo preparar el volcado.');
            chmod($sql, 0600);
            fclose($dump);
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $this->pdo->beginTransaction();
            try {
                $this->backups->generatePdoDump($sql, '', true);
                $this->pdo->commit();
            } catch (Throwable $error) {
                $this->pdo->rollBack();
                throw $error;
            }

            if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('No se pudo preparar el ZIP.');
            }
            $zipOpen = true;
            $files = $this->files();
            $files['privado/database.sql'] = $sql;
            ksort($files);
            $manifest = '';
            foreach ($files as $target => $source) {
                $sha = hash_file('sha256', $source);
                if ($sha === false || !$zip->addFile($source, $target)) {
                    throw new RuntimeException('No se pudo agregar un archivo al ZIP.');
                }
                $manifest .= "$sha  $target\n";
            }
            if (!$zip->addFromString('privado/MANIFIESTO.sha256', $manifest)) {
                throw new RuntimeException('No se pudo guardar el manifiesto.');
            }
            $zipOpen = false;
            if (!$zip->close() || !chmod($temporary, 0600) ||
                !rename($temporary, $this->directory . '/' . $name)) {
                throw new RuntimeException('No se pudo finalizar el ZIP.');
            }
            return $name;
        } finally {
            if ($zipOpen) $zip->close();
            if (is_file($temporary)) unlink($temporary);
            if (is_file($sql)) unlink($sql);
            umask($mask);
            fclose($lock);
        }
    }

    public function path(string $name): ?string {
        if (!preg_match('/\A' . self::EXPORT_NAME . '\z/', $name)) return null;
        $path = $this->directory . '/' . $name;
        return is_file($path) && !is_link($path) && filemtime($path) >= time() - self::TTL ? $path : null;
    }

    private function files(): array {
        $active = LocalMaintenance::activeRelease($this->config);
        $web = $active ? $active . '/dist' : $this->root;
        if ($active === null && PHP_SAPI === 'cli-server' && is_file($web . '/dist/index.html')) {
            $web .= '/dist';
        }
        $panel = ($active ?? $this->root) . '/' . $this->config['app']['panel_dir'] . '/dist';
        $files = [];
        foreach (['.htaccess', 'index.php', 'router.php', 'api/index.php', 'api/.htaccess',
                  'api/config/config.php', 'api/config/database.php', 'api/config/config.example.php',
                  'api/storage/.htaccess'] as $path) {
            $files['public_html/' . $path] = $this->root . '/' . $path;
        }
        $files['public_html/index.html'] = $web . '/index.html';
        $panelPath = 'public_html/' . $this->config['app']['panel_dir'] . '/dist';
        $files[$panelPath . '/index.html'] = $panel . '/index.html';
        $files['privado/config.example.php'] = $this->root . '/api/config/config.example.php';
        $files['privado/INSTALACION.md'] = __DIR__ . '/export/INSTALACION.md';
        $files['public_html/api/core/health/export/INSTALACION.md'] = __DIR__ . '/export/INSTALACION.md';
        $files['privado/crear-admin.php'] = __DIR__ . '/export/crear-admin.php';
        $releaseManifest = $active ? $active . '/release.json' : $this->root . '/api/storage/release.json';
        if (is_file($releaseManifest) && !is_link($releaseManifest)) {
            $files['public_html/api/storage/release.json'] = $releaseManifest;
        }
        foreach ($files as $file) {
            if (!is_file($file) || !is_readable($file) || is_link($file)) {
                throw new RuntimeException('Faltan archivos de la instalación o de los builds compilados.');
            }
        }

        foreach (['robots.txt', 'favicon.ico'] as $file) {
            $source = is_file($web . '/' . $file) ? $web . '/' . $file : $this->root . '/' . $file;
            if (is_file($source) && !is_link($source)) $files['public_html/' . $file] = $source;
        }
        foreach ([$web . '/assets' => 'public_html/assets', $panel . '/assets' => $panelPath . '/assets'] as $source => $target) {
            $files += $this->tree($source, $target, '/\.(?:css|m?js|svg|jpe?g|png|webp|gif|avif|ico|woff2?|ttf|mp4|webm)$/i');
        }
        $files += $this->tree($this->root . '/api/core', 'public_html/api/core', '/\.php$/i');
        $files += $this->tree($this->root . '/api/activities', 'public_html/api/activities', '/\.php$/i');
        $files += $this->tree($this->root . '/api/uploads', 'public_html/api/uploads', '/\.(?:jpe?g|png|webp|gif|avif|mp4|webm)$/i');
        $rules = '/\A\d+_.*\.sql\z/D';
        $files += $this->tree($this->root . '/api/migrations', 'privado/migrations', $rules);
        $files += $this->tree(dirname($this->root) . '/privado/migrations', 'privado/migrations', $rules);
        $files += $this->updaterFiles($active);
        return $files;
    }

    private function updaterFiles(?string $active): array {
        $parent = dirname($this->root);
        foreach ([$parent . '/iwe-maintenance/source', $parent . '/privado/fuentes', $this->root] as $source) {
            if (!is_file($source . '/scripts/local-maintenance.py') ||
                !is_file($source . '/admin-panel/package-lock.json')) continue;

            $files = [];
            foreach (['index.html', 'tsconfig.json', 'vite.config.ts', 'admin-panel/index.html',
                      'admin-panel/tsconfig.json', 'admin-panel/vite.config.ts', 'scripts/local-maintenance.py',
                      'scripts/check-hardcoding.mjs', 'tests/test_site_recovery_browser.mjs',
                      'tests/test_editorial_browser.mjs', 'tests/serve_test_builds.mjs'] as $file) {
                $path = $source . '/' . $file;
                if (is_file($path) && !is_link($path)) $files['privado/fuentes/' . $file] = $path;
            }
            foreach (['package.json', 'package-lock.json', 'admin-panel/package.json', 'admin-panel/package-lock.json'] as $file) {
                $path = ($active ?? $source) . '/' . $file;
                if (is_file($path) && !is_link($path)) $files['privado/fuentes/' . $file] = $path;
            }
            $pattern = '/\.(?:css|tsx?|jsx?|json|txt|svg|jpe?g|png|webp|gif|avif|ico|woff2?|ttf|mp4|webm)$/i';
            foreach (['src', 'public', 'admin-panel/src', 'admin-panel/public'] as $folder) {
                $files += $this->tree($source . '/' . $folder, 'privado/fuentes/' . $folder, $pattern);
            }
            return $files;
        }
        return [];
    }

    private function tree(string $source, string $target, string $pattern): array {
        if (!is_dir($source) || is_link($source)) return [];
        $files = [];
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            if ($entry->isLink() || !$entry->isFile() || !preg_match($pattern, $entry->getFilename())) continue;
            $path = $entry->getPathname();
            $relative = substr($path, strlen($source) + 1);
            if (preg_match('#(?:^|/)\.#', $relative)) continue;
            $files[$target . '/' . $relative] = $path;
        }
        return $files;
    }
}
