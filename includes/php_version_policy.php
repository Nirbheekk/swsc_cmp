<?php
declare(strict_types=1);

/**
 * SWSC CMP - Supported PHP Version Policy Evaluator
 *
 * Documented supported staging/production release lines:
 *   - PHP 8.5.x (recommended primary deployment target)
 *   - PHP 8.6.x (tested compatibility target)
 *
 * PHP 8.0.x through 8.4.x are rejected in --strict-production mode and emit a
 * compatibility warning in non-strict local development diagnostics.
 * PHP 8.7+ and non-GA pre-release builds (alpha/beta/RC/dev) are rejected in
 * --strict-production mode unless explicitly validated and added to the policy.
 */

const SWSC_SUPPORTED_PHP_MINOR_LINES = ['8.5', '8.6'];
const SWSC_PHP_POLICY_LABEL = 'PHP 8.5.x (recommended) or PHP 8.6.x';

/**
 * Parse a PHP version string into numeric semantic components.
 *
 * @return array{major:int, minor:int, patch:int, prerelease:string, raw:string}|null
 */
function parseSemanticPhpVersion(string $version): ?array {
    $trimmed = trim($version);
    if (!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?(?:[-+]?([A-Za-z][A-Za-z0-9.\-+]*))?$/', $trimmed, $m)) {
        return null;
    }

    return [
        'major'      => (int)$m[1],
        'minor'      => (int)$m[2],
        'patch'      => isset($m[3]) && $m[3] !== '' ? (int)$m[3] : 0,
        'prerelease' => isset($m[4]) ? trim($m[4]) : '',
        'raw'        => $trimmed,
    ];
}

/**
 * Evaluate a PHP version against SWSC CMP deployment policy.
 *
 * @return array{
 *   status:string,
 *   actual_version:string,
 *   policy:string,
 *   supported_lines:string[],
 *   is_supported:bool,
 *   detail:string,
 *   remediation:string
 * }
 */
function evaluatePhpVersionPolicy(string $phpVersion, bool $strictProd = true): array {
    $parsed = parseSemanticPhpVersion($phpVersion);
    $policy = SWSC_PHP_POLICY_LABEL;

    if ($parsed === null) {
        $remediation = 'Unable to parse PHP version string. Deploy on a supported GA release: ' . $policy . '.';
        return [
            'status'          => 'FAIL',
            'actual_version'  => $phpVersion,
            'policy'          => $policy,
            'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
            'is_supported'    => false,
            'detail'          => "actual={$phpVersion} | policy={$policy} | FAIL: Unparseable PHP version. {$remediation}",
            'remediation'     => $remediation,
        ];
    }

    $major = $parsed['major'];
    $minor = $parsed['minor'];
    $pre   = $parsed['prerelease'];
    $minorLine = $major . '.' . $minor;
    $isPreRelease = ($pre !== '' && preg_match('/^(alpha|beta|rc|dev)/i', $pre) === 1);

    // Below PHP 8.0 fails in all modes (application requires PHP 8 syntax/types).
    if ($major < 8) {
        $remediation = 'Upgrade PHP immediately to ' . $policy . '. PHP < 8.0 is incompatible.';
        return [
            'status'          => 'FAIL',
            'actual_version'  => $parsed['raw'],
            'policy'          => $policy,
            'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
            'is_supported'    => false,
            'detail'          => "actual={$parsed['raw']} | policy={$policy} | FAIL: Unsupported PHP < 8.0. {$remediation}",
            'remediation'     => $remediation,
        ];
    }

    // Supported GA release lines: 8.5.x and 8.6.x.
    if (in_array($minorLine, SWSC_SUPPORTED_PHP_MINOR_LINES, true)) {
        if ($isPreRelease) {
            $status = $strictProd ? 'FAIL' : 'WARNING';
            $remediation = 'Install a stable GA patch release on ' . $policy . ' (pre-release builds are not permitted in staging/production).';
            return [
                'status'          => $status,
                'actual_version'  => $parsed['raw'],
                'policy'          => $policy,
                'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
                'is_supported'    => false,
                'detail'          => "actual={$parsed['raw']} | policy={$policy} | {$status}: Non-GA pre-release build detected. {$remediation}",
                'remediation'     => $remediation,
            ];
        }

        return [
            'status'          => 'PASS',
            'actual_version'  => $parsed['raw'],
            'policy'          => $policy,
            'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
            'is_supported'    => true,
            'detail'          => "actual={$parsed['raw']} | policy={$policy} | PASS (supported GA release line {$minorLine}.x)",
            'remediation'     => '',
        ];
    }

    // Legacy PHP 8.0.x through 8.4.x: FAIL in strict production, WARNING in local/dev diagnostics.
    if ($major === 8 && $minor >= 0 && $minor <= 4) {
        $status = $strictProd ? 'FAIL' : 'WARNING';
        $remediation = 'Upgrade deployment runtime to ' . $policy . '. PHP 8.0-8.4 is outside the supported staging/production policy.';
        $note = $strictProd
            ? 'FAIL: Unsupported PHP release line for staging/production.'
            : 'WARNING: Legacy local dev runtime only (not staging/production ready).';
        return [
            'status'          => $status,
            'actual_version'  => $parsed['raw'],
            'policy'          => $policy,
            'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
            'is_supported'    => false,
            'detail'          => "actual={$parsed['raw']} | policy={$policy} | {$note} {$remediation}",
            'remediation'     => $remediation,
        ];
    }

    // Future/unvalidated PHP 8.7+ or 9.x+: must NOT automatically pass strict production.
    $status = $strictProd ? 'FAIL' : 'WARNING';
    $remediation = 'Run full compatibility validation and explicitly update SWSC_SUPPORTED_PHP_MINOR_LINES, or deploy on ' . $policy . '.';
    $note = $strictProd
        ? "FAIL: PHP {$minorLine}.x is outside the explicitly validated support policy."
        : "WARNING: PHP {$minorLine}.x is unvalidated for staging/production.";
    return [
        'status'          => $status,
        'actual_version'  => $parsed['raw'],
        'policy'          => $policy,
        'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
        'is_supported'    => false,
        'detail'          => "actual={$parsed['raw']} | policy={$policy} | {$note} {$remediation}",
        'remediation'     => $remediation,
    ];
}
