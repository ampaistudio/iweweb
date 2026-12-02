<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/core/health/HealthDependencyChecker.php';

class NodeCompatibilityFixture extends HealthDependencyChecker {
    public function fetchNpmLatestVersion(string $pkgName, bool $forceRefresh = false, ?int $major = null): ?string {
        return [0 => '26.6.11', 24 => '24.19.4'][$major ?? 0] ?? null;
    }
}

function inspect(?int $major, string $installed): array {
    $fixture = new NodeCompatibilityFixture(__DIR__, __DIR__, 'admin-panel', $major);
    return $fixture->inspectSinglePackage('@types/node', 'Node', __DIR__, [], [
        'packages' => ['node_modules/@types/node' => ['version' => $installed]],
    ], false);
}

function verify(bool $value, string $message): void {
    if (!$value) throw new RuntimeException($message);
}

$current = inspect(24, '24.19.4');
verify($current['severity'] === 'green', 'Bad severity for latest compatible version');
verify($current['compatible_latest_version'] === '24.19.4', 'Missing compatible version');
verify(str_contains($current['status_text'], '26.6.11'), 'Missing tracked next major');
verify(inspect(24, '24.19.3')['severity'] === 'yellow', 'Missing compatible patch');
verify(inspect(24, '26.6.11')['severity'] === 'red', 'Missing mismatch on a newer installed major');
verify(inspect(23, '23.0.0')['severity'] === 'yellow', 'Unknown compatibility was not reported');
verify(inspect(null, '24.19.4')['severity'] === 'red', 'Baseline behavior changed without runtime metadata');
echo "PASS compatible Node types, patch, major mismatch, missing registry data and legacy release\n";
