<?php
declare(strict_types=1);

/**
 * SWSC CMP - Supported PHP Version Policy Evaluator
 *
 * Documented supported staging/production release lines:
 *   - PHP 8.5.x stable GA (recommended primary deployment target)
 *   - PHP 8.6.x stable GA (tested compatibility target)
 *
 * Strict SemVer 2.0.0 parsing rules:
 *   - Requires numeric MAJOR.MINOR.PATCH (no leading "v", no missing patch, no leading zeros).
 *   - Any prerelease identifier after "-" (regardless of suffix name) is rejected in
 *     --strict-production mode (never stripped or matched via a name blacklist).
 *   - Valid SemVer build metadata after "+" is permitted on stable GA releases because
 *     build metadata does not alter release precedence or make a GA release a prerelease.
 *   - Malformed version strings fail in both strict-production and development modes.
 *   - PHP 8.0.x-8.4.x and PHP 8.7+ fail in --strict-production and emit WARNING in dev mode.
 */

const SWSC_SUPPORTED_PHP_MINOR_LINES = ['8.5', '8.6'];
const SWSC_PHP_POLICY_LABEL = 'PHP 8.5.x (recommended) or PHP 8.6.x stable GA';

/**
 * Parse a PHP version string strictly according to SemVer 2.0.0 grammar:
 *   MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]
 *
 * @return array{major:int, minor:int, patch:int, prerelease:string, build:string, raw:string}|null
 */
function parseSemanticPhpVersion(string $version): ?array {
    if ($version === '' || $version !== trim($version)) {
        return null;
    }

    // Strict SemVer 2.0.0 grammar:
    // - Numeric core: MAJOR.MINOR.PATCH (no leading zeros except single 0)
    // - Optional prerelease: "-" followed by dot-separated valid SemVer prerelease identifiers
    // - Optional build metadata: "+" followed by dot-separated [0-9A-Za-z-]+ identifiers
    $pattern = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)'
        . '(?:-((?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*))?'
        . '(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/';

    if (preg_match($pattern, $version, $m) !== 1) {
        return null;
    }

    return [
        'major'      => (int)$m[1],
        'minor'      => (int)$m[2],
        'patch'      => (int)$m[3],
        'prerelease' => isset($m[4]) ? (string)$m[4] : '',
        'build'      => isset($m[5]) ? (string)$m[5] : '',
        'raw'        => $version,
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
 *   is_prerelease:bool,
 *   build_metadata:string,
 *   detail:string,
 *   remediation:string
 * }
 */
function evaluatePhpVersionPolicy(string $phpVersion, bool $strictProd = true): array {
    $parsed = parseSemanticPhpVersion($phpVersion);
    $policy = SWSC_PHP_POLICY_LABEL;

    if ($parsed === null) {
        $displayVer = ($phpVersion === '') ? '<empty>' : $phpVersion;
        $remediation = 'Malformed PHP version string. Deploy on a valid stable GA release: ' . $policy . '.';
        return [
            'status'          => 'FAIL',
            'actual_version'  => $phpVersion,
            'policy'          => $policy,
            'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
            'is_supported'    => false,
            'is_prerelease'   => false,
            'build_metadata'  => '',
            'detail'          => "actual={$displayVer} | policy={$policy} | FAIL: Malformed PHP version. {$remediation}",
            'remediation'     => $remediation,
        ];
    }

    $major        = $parsed['major'];
    $minor        = $parsed['minor'];
    $prerelease   = $parsed['prerelease'];
    $buildMeta    = $parsed['build'];
    $minorLine    = $major . '.' . $minor;
    $isPreRelease = ($prerelease !== '');

    // Below PHP 8.0 fails in all modes (application requires PHP 8 syntax/types).
    if ($major < 8) {
        $remediation = 'Upgrade PHP immediately to ' . $policy . '. PHP < 8.0 is incompatible.';
        return [
            'status'          => 'FAIL',
            'actual_version'  => $parsed['raw'],
            'policy'          => $policy,
            'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
            'is_supported'    => false,
            'is_prerelease'   => $isPreRelease,
            'build_metadata'  => $buildMeta,
            'detail'          => "actual={$parsed['raw']} | policy={$policy} | FAIL: Unsupported PHP < 8.0. {$remediation}",
            'remediation'     => $remediation,
        ];
    }

    // Supported release lines: PHP 8.5.x and PHP 8.6.x.
    if (in_array($minorLine, SWSC_SUPPORTED_PHP_MINOR_LINES, true)) {
        // Any prerelease identifier after "-" is rejected in strict-production regardless of name.
        if ($isPreRelease) {
            $status = $strictProd ? 'FAIL' : 'WARNING';
            $remediation = 'Install a stable GA release on ' . $policy . ' (prerelease suffix "-' . $prerelease . '" is not permitted in staging/production).';
            $note = $strictProd
                ? "FAIL: Prerelease build (-{$prerelease}) rejected."
                : "WARNING: Prerelease build (-{$prerelease}) is not staging/production ready.";
            return [
                'status'          => $status,
                'actual_version'  => $parsed['raw'],
                'policy'          => $policy,
                'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
                'is_supported'    => false,
                'is_prerelease'   => true,
                'build_metadata'  => $buildMeta,
                'detail'          => "actual={$parsed['raw']} | policy={$policy} | {$note} {$remediation}",
                'remediation'     => $remediation,
            ];
        }

        $metaNote = ($buildMeta !== '') ? ", build=+{$buildMeta}" : '';
        return [
            'status'          => 'PASS',
            'actual_version'  => $parsed['raw'],
            'policy'          => $policy,
            'supported_lines' => SWSC_SUPPORTED_PHP_MINOR_LINES,
            'is_supported'    => true,
            'is_prerelease'   => false,
            'build_metadata'  => $buildMeta,
            'detail'          => "actual={$parsed['raw']} | policy={$policy} | PASS (supported stable GA release line {$minorLine}.x{$metaNote})",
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
            'is_prerelease'   => $isPreRelease,
            'build_metadata'  => $buildMeta,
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
        'is_prerelease'   => $isPreRelease,
        'build_metadata'  => $buildMeta,
        'detail'          => "actual={$parsed['raw']} | policy={$policy} | {$note} {$remediation}",
        'remediation'     => $remediation,
    ];
}
