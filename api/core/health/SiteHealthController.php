<?php
/**
 * iWE Dashboard API - Site Health, Diagnostics & Backup Controller
 * 
 * Provides:
 * 1. Comprehensive runtime & dependency version diagnostics with npm registry & PHP checks.
 * 2. 1-Click Database + Config + Media Uploads ZIP backup generator.
 * 3. Secure backup download with strict path traversal sanitization.
 * 4. Telegram Bot health alert notifications (lazy auto-throttled + manual).
 * 
 * Protected by requireAdmin() across all endpoints.
 */

declare(strict_types=1);

require_once __DIR__ . '/HealthRuntimeChecker.php';
require_once __DIR__ . '/HealthDependencyChecker.php';
require_once __DIR__ . '/HealthBackupService.php';
require_once __DIR__ . '/LocalMaintenance.php';
require_once __DIR__ . '/SiteExportService.php';
require_once __DIR__ . '/HealthTelegramNotifier.php';

class SiteHealthController {
    private PDO $pdo;
    private array $config;
    private string $backupsDir;
    private string $cacheDir;
    private string $rootDir;
    private ?string $activeRelease;

    private HealthRuntimeChecker $runtimeChecker;
    private HealthDependencyChecker $dependencyChecker;
    private HealthBackupService $backupService;
    private HealthTelegramNotifier $telegramNotifier;

    public function __construct(PDO $pdo, array $config) {
        $this->pdo = $pdo;
        $this->config = $config;
        $this->rootDir = realpath(__DIR__ . '/../../../') ?: dirname(__DIR__, 3);
        $this->backupsDir = trim((string)($config['storage']['backups_dir'] ?? ''));
        $this->cacheDir = __DIR__ . '/../../storage/cache';

        $this->ensureDirectories();

        $panelDir = $this->config['app']['panel_dir'] ?? 'admin-panel';
        $this->activeRelease = LocalMaintenance::activeRelease($this->config);
        $this->runtimeChecker = new HealthRuntimeChecker($this->pdo, $this->config, $this->cacheDir);
        $nodeMajor = null;
        if ($this->activeRelease !== null) {
            $manifestPath = $this->activeRelease . '/release.json';
            $rawManifest = is_readable($manifestPath) ? file_get_contents($manifestPath) : false;
            $manifest = $rawManifest !== false ? json_decode($rawManifest, true) : null;
            $nodeVersion = $manifest['node_version'] ?? null;
            if (is_string($nodeVersion) && preg_match('/^([1-9][0-9]*)\.[0-9]+\.[0-9]+$/D', $nodeVersion, $parts)) {
                $nodeMajor = (int)$parts[1];
            }
        }
        $this->dependencyChecker = new HealthDependencyChecker(
            $this->activeRelease ?? $this->rootDir, $this->cacheDir, $panelDir, $nodeMajor
        );
        $this->backupService = new HealthBackupService($this->pdo, $this->config, $this->backupsDir);
        $this->telegramNotifier = new HealthTelegramNotifier($this->config, $this->cacheDir);
    }

    private function ensureDirectories(): void {
        if ($this->backupsDir === '' || $this->backupsDir[0] !== '/') {
            throw new RuntimeException('Configurá un directorio absoluto y privado para respaldos.');
        }
        if (!is_dir($this->backupsDir) && !@mkdir($this->backupsDir, 0700, true)) {
            throw new RuntimeException('No se pudo crear el directorio privado de respaldos.');
        }
        $backupPath = realpath($this->backupsDir);
        if ($backupPath === false || !is_writable($backupPath)) {
            throw new RuntimeException('El directorio privado de respaldos no está disponible.');
        }
        $publicRoots = array_filter([realpath($this->rootDir), realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''))]);
        foreach ($publicRoots as $publicRoot) {
            if ($backupPath === $publicRoot || str_starts_with($backupPath, $publicRoot . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException('El directorio de respaldos debe estar fuera del sitio público.');
            }
        }
        $this->backupsDir = $backupPath;
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0755, true);
        }
    }

    /**
     * GET /api/health/status
     * Returns full diagnostic report of runtime, database, packages, and overall health score.
     */
    public function getStatus(): void {
        requireAdmin($this->pdo);
        header('Cache-Control: no-store');

        $refresh = isset($_GET['refresh']) && $_GET['refresh'] === 'true';

        // 1. Runtime inspection
        $runtime = $this->runtimeChecker->inspectRuntime();

        // 2. Dependencies inspection (Web public & Dashboard)
        $dependencies = $this->dependencyChecker->inspectDependencies($refresh);

        // 3. Overall severity calculation
        $severities = [];
        if (isset($runtime['php']['severity'])) $severities[] = $runtime['php']['severity'];
        if (isset($runtime['mysql']['severity'])) $severities[] = $runtime['mysql']['severity'];
        foreach ($dependencies['web'] as $dep) {
            $severities[] = $dep['severity'];
        }
        foreach ($dependencies['dashboard'] as $dep) {
            $severities[] = $dep['severity'];
        }

        $overallSeverity = 'green';
        if (in_array('red', $severities, true)) {
            $overallSeverity = 'red';
        } elseif (in_array('yellow', $severities, true)) {
            $overallSeverity = 'yellow';
        }

        // 4. Telegram Bot configuration status
        $telegramConfig = $this->telegramNotifier->getTelegramConfig();

        // 5. Check and trigger lazy alert if red components detected and not recently notified
        $alertTriggered = false;
        if ($overallSeverity === 'red' && !empty($telegramConfig['bot_token']) && !empty($telegramConfig['chat_id'])) {
            $alertTriggered = $this->telegramNotifier->lazyNotifyIfEligible($runtime, $dependencies);
        }

        jsonSuccess([
            'release'          => $this->activeRelease === null ? 'baseline' : basename($this->activeRelease),
            'status'           => $overallSeverity,
            'summary'          => [
                'total_components'   => count($severities),
                'up_to_date_count'   => count(array_filter($severities, fn($s) => $s === 'green')),
                'minor_update_count' => count(array_filter($severities, fn($s) => $s === 'yellow')),
                'major_update_count' => count(array_filter($severities, fn($s) => $s === 'red')),
            ],
            'runtime'          => $runtime,
            'dependencies'     => $dependencies,
            'telegram'         => [
                'is_configured'   => !empty($telegramConfig['bot_token']) && !empty($telegramConfig['chat_id']),
                'has_bot_token'   => !empty($telegramConfig['bot_token']),
                'has_chat_id'     => !empty($telegramConfig['chat_id']),
                'masked_token'    => !empty($telegramConfig['bot_token']) ? ('••••' . substr($telegramConfig['bot_token'], -4)) : '',
                'chat_id'         => $telegramConfig['chat_id'] ?: '',
                'alert_triggered' => $alertTriggered,
            ],
            'checked_at'       => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * POST /api/health/backup
     * Creates a full database SQL dump + config.local.php + uploads in a single ZIP file.
     */
    public function createBackup(): void {
        requireAdmin($this->pdo);

        try {
            $result = $this->backupService->createBackupArchive();
            jsonSuccess($result, 'Respaldo generado exitosamente.');
        } catch (Throwable $e) {
            error_log('Error al generar backup: ' . $e->getMessage());
            jsonError('Error al generar el respaldo: ' . $e->getMessage(), 500);
        }
    }

    /**
     * GET /api/health/backups
     * Lists existing backup ZIP files.
     */
    public function listBackups(): void {
        requireAdmin($this->pdo);

        $backups = $this->backupService->listBackups();

        jsonSuccess([
            'backups' => $backups,
            'total'   => count($backups),
        ]);
    }

    /**
     * GET /api/health/backups/:filename
     * Downloads a backup ZIP with path traversal sanitization.
     */
    public function downloadBackup(string $filename): void {
        requireAdmin($this->pdo);

        $cleanFilename = basename(trim($filename));
        if (!preg_match('/^backup_[a-zA-Z0-9_\-]+\.zip$/', $cleanFilename)) {
            jsonError('Nombre de archivo de respaldo no válido.', 400);
        }

        $filePath = $this->backupService->getValidBackupPath($cleanFilename);
        if (!$filePath) {
            jsonError('El archivo de respaldo solicitado no existe.', 404);
        }

        $this->sendArchive($filePath, $cleanFilename);
    }

    public function exportSite(?string $filename = null): void {
        requireAdmin($this->pdo);
        session_write_close();
        $service = new SiteExportService($this->pdo, $this->config, $this->rootDir, $this->backupsDir, $this->backupService);

        if ($filename !== null) {
            $path = $service->path($filename);
            if ($path === null) jsonError('La exportación no existe o ya venció.', 404);
            $this->sendArchive($path, $filename);
        }

        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            jsonError('Se requiere una solicitud JSON.', 415);
        }
        @set_time_limit(180);
        header('Cache-Control: no-store');
        try {
            jsonSuccess(['filename' => $service->create()]);
        } catch (LogicException $error) {
            jsonError($error->getMessage(), 409);
        } catch (Throwable $error) {
            error_log('Error al exportar iWE: ' . $error->getMessage());
            jsonError('No se pudo exportar el sitio. Verificá que los builds estén instalados y que haya espacio disponible.', 500);
        }
    }

    private function sendArchive(string $filePath, string $filename): void {
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($filePath));
        header('Cache-Control: no-cache, must-revalidate');
        header('Pragma: no-cache');

        // Flush output buffer
        if (ob_get_level()) {
            ob_end_clean();
        }

        readfile($filePath);
        exit;
    }

    /**
     * POST /api/health/notify
     * Sends manual Markdown notification to Telegram bot with current health status.
     */
    public function notifyTelegram(): void {
        requireAdmin($this->pdo);

        $telegramConfig = $this->telegramNotifier->getTelegramConfig();
        if (empty($telegramConfig['bot_token']) || empty($telegramConfig['chat_id'])) {
            jsonError('Telegram Bot no está configurado. Completa TELEGRAM_BOT_TOKEN y TELEGRAM_CHAT_ID en la sección de credenciales.', 400);
        }

        $runtime = $this->runtimeChecker->inspectRuntime();
        $dependencies = $this->dependencyChecker->inspectDependencies(false);

        $message = $this->telegramNotifier->buildTelegramReportMessage($runtime, $dependencies, true);

        $result = $this->telegramNotifier->sendTelegramMessage(
            $telegramConfig['bot_token'],
            $telegramConfig['chat_id'],
            $message
        );

        if ($result['success']) {
            jsonSuccess([
                'success'    => true,
                'message_id' => $result['message_id'] ?? null,
            ], 'Notificación enviada exitosamente a Telegram.');
        } else {
            jsonError('Error al enviar mensaje por Telegram: ' . $result['error'], 400);
        }
    }

    // -------------------------------------------------------------------------
    // Backward-Compatibility & Internal Delegation Helpers
    // -------------------------------------------------------------------------

    private function inspectRuntime(): array {
        return $this->runtimeChecker->inspectRuntime();
    }

    private function inspectDependencies(bool $forceRefresh = false): array {
        return $this->dependencyChecker->inspectDependencies($forceRefresh);
    }

    private function getTelegramConfig(): array {
        return $this->telegramNotifier->getTelegramConfig();
    }

    private function lazyNotifyIfEligible(array $runtime, array $dependencies): bool {
        return $this->telegramNotifier->lazyNotifyIfEligible($runtime, $dependencies);
    }

    private function buildTelegramReportMessage(array $runtime, array $dependencies, bool $isManual): string {
        return $this->telegramNotifier->buildTelegramReportMessage($runtime, $dependencies, $isManual);
    }

    private function sendTelegramMessage(string $botToken, string $chatId, string $message): array {
        return $this->telegramNotifier->sendTelegramMessage($botToken, $chatId, $message);
    }

    private function findMysqldumpBinary(): ?string {
        return $this->backupService->findMysqldumpBinary();
    }

    private function formatBytes(int $bytes, int $precision = 2): string {
        return $this->backupService->formatBytes($bytes, $precision);
    }
}
