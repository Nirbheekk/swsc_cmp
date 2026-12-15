<?php
declare(strict_types=1);

/**
 * Comprehensive MySQL / MariaDB database privilege parser and least-privilege
 * policy evaluator used by scripts/preflight.php and automated tests.
 *
 * Enforces two separate least-privilege policies:
 *   - 'runtime'   : SELECT, INSERT, UPDATE, DELETE scoped to target database only.
 *   - 'migration' : SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP
 *                   scoped to target database only (for temporary/controlled migrations).
 *
 * Never modifies grants, never prints passwords or hashes, and never reports PASS
 * when grant inspection failed or encountered unrecognized grant syntax.
 */

const SWSC_RUNTIME_ALLOWED_DB_PRIVS = [
    'SELECT',
    'INSERT',
    'UPDATE',
    'DELETE',
];

const SWSC_MIGRATION_ALLOWED_DB_PRIVS = [
    'SELECT',
    'INSERT',
    'UPDATE',
    'DELETE',
    'CREATE',
    'ALTER',
    'INDEX',
    'REFERENCES',
    'DROP',
];

/**
 * Normalize a MySQL/MariaDB identifier token from SHOW GRANTS output.
 * Strips surrounding backticks/quotes and unescapes literal \_ escapes while
 * detecting unescaped wildcard patterns (%, _).
 *
 * @return array{name: string, is_wildcard: bool}
 */
function parseGrantIdentifier(string $raw): array {
    $trimmed = trim($raw);
    if ($trimmed === '*') {
        return ['name' => '*', 'is_wildcard' => true];
    }

    $quoted = false;
    if (strlen($trimmed) >= 2 && $trimmed[0] === '`' && substr($trimmed, -1) === '`') {
        $trimmed = substr($trimmed, 1, -1);
        $trimmed = str_replace('``', '`', $trimmed);
        $quoted = true;
    }

    // Detect unescaped SQL LIKE wildcards in database grants (e.g. `swsc_%` or `swsc_db`)
    // Note: MariaDB/MySQL escapes literal underscores as \_ in DB-level SHOW GRANTS;
    // unescaped % is always a wildcard.
    $withoutEscaped = str_replace(['\\_', '\\%', '\\\\'], ['', '', ''], $trimmed);
    $hasPercentWildcard = (strpos($withoutEscaped, '%') !== false);

    // Unescape literal \_ and \% to recover actual database name
    $unescaped = str_replace(['\\_', '\\%', '\\\\'], ['_', '%', '\\'], $trimmed);

    return [
        'name'        => $unescaped,
        'is_wildcard' => $hasPercentWildcard || (!$quoted && $unescaped === '*'),
    ];
}

/**
 * Split a comma-separated SQL privilege list, stripping optional column lists
 * such as "SELECT (col1, col2)" into canonical uppercase privilege names.
 *
 * @return string[]
 */
function parsePrivilegeList(string $privText): array {
    // Remove parenthesized column lists safely before splitting on commas
    $cleaned = preg_replace('/\([^)]*\)/', '', $privText);
    $parts = explode(',', (string)$cleaned);
    $out = [];
    foreach ($parts as $part) {
        $norm = strtoupper(trim((string)preg_replace('/\s+/', ' ', $part)));
        if ($norm === '') {
            continue;
        }
        // Normalize shorthand ALL -> ALL PRIVILEGES
        if ($norm === 'ALL') {
            $norm = 'ALL PRIVILEGES';
        }
        $out[] = $norm;
    }
    return array_values(array_unique($out));
}

/**
 * Parse a single SHOW GRANTS line from MySQL 5.7/8.0/8.4 or MariaDB 10.4–11.x.
 * Strips any IDENTIFIED BY / PASSWORD clause immediately so hashes never leak.
 *
 * @return array{
 *   kind: 'privileges'|'proxy'|'role'|'unrecognized',
 *   scope_type: 'global'|'database'|'table'|'wildcard_database'|'none',
 *   database: ?string,
 *   table: ?string,
 *   privileges: string[],
 *   roles: string[],
 *   grant_option: bool,
 *   sanitized: string
 * }
 */
function parseGrantStatement(string $rawLine): array {
    $line = trim($rawLine);
    // Strip any password/auth clause so secrets/hashes are never retained
    $sanitized = (string)preg_replace(
        '/\s+IDENTIFIED\s+BY\s+(?:PASSWORD\s+)?(?:\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/i',
        ' IDENTIFIED BY [REDACTED]',
        $line
    );

    $grantOption = (bool)preg_match('/\bWITH\s+GRANT\s+OPTION\b/i', $sanitized);

    // 1. GRANT PROXY ON ... TO ...
    if (preg_match('/^GRANT\s+PROXY\s+ON\s+/i', $sanitized)) {
        return [
            'kind'         => 'proxy',
            'scope_type'   => 'global',
            'database'     => null,
            'table'        => null,
            'privileges'   => ['PROXY'],
            'roles'        => [],
            'grant_option' => $grantOption,
            'sanitized'    => $sanitized,
        ];
    }

    // 2. Standard privilege grant: GRANT <privs> ON [TABLE|FUNCTION|PROCEDURE] <obj> TO <grantee> ...
    if (preg_match('/^GRANT\s+(.+?)\s+ON\s+(?:(?:TABLE|FUNCTION|PROCEDURE)\s+)?(.+?)\s+TO\s+/i', $sanitized, $m)) {
        $privs = parsePrivilegeList($m[1]);
        $targetObj = trim($m[2]);

        if (count($privs) === 0) {
            return [
                'kind'         => 'unrecognized',
                'scope_type'   => 'none',
                'database'     => null,
                'table'        => null,
                'privileges'   => [],
                'roles'        => [],
                'grant_option' => $grantOption,
                'sanitized'    => $sanitized,
            ];
        }

        // Parse <db>.<table_or_star>
        if (preg_match('/^(`(?:[^`]|``)+`|\*|[A-Za-z0-9_$\-%\\\\]+)\.(`(?:[^`]|``)+`|\*|[A-Za-z0-9_$\-%\\\\]+)$/', $targetObj, $om)) {
            $dbPart = parseGrantIdentifier($om[1]);
            $tblPart = parseGrantIdentifier($om[2]);

            if ($dbPart['name'] === '*' && $tblPart['name'] === '*') {
                $scopeType = 'global';
            } elseif ($dbPart['is_wildcard']) {
                $scopeType = 'wildcard_database';
            } elseif ($tblPart['name'] === '*') {
                $scopeType = 'database';
            } else {
                $scopeType = 'table';
            }

            return [
                'kind'         => 'privileges',
                'scope_type'   => $scopeType,
                'database'     => $dbPart['name'] === '*' ? null : $dbPart['name'],
                'table'        => $tblPart['name'] === '*' ? null : $tblPart['name'],
                'privileges'   => $privs,
                'roles'        => [],
                'grant_option' => $grantOption,
                'sanitized'    => $sanitized,
            ];
        }
    }

    // 3. Role grant: GRANT `role1`@`%`, ... TO `user`@`host` (no ON clause)
    if (preg_match('/^GRANT\s+(.+?)\s+TO\s+/i', $sanitized, $rm) && !preg_match('/\s+ON\s+/i', $sanitized)) {
        $roles = array_values(array_filter(array_map('trim', explode(',', $rm[1]))));
        if (count($roles) > 0) {
            return [
                'kind'         => 'role',
                'scope_type'   => 'global',
                'database'     => null,
                'table'        => null,
                'privileges'   => [],
                'roles'        => $roles,
                'grant_option' => $grantOption,
                'sanitized'    => $sanitized,
            ];
        }
    }

    return [
        'kind'         => 'unrecognized',
        'scope_type'   => 'none',
        'database'     => null,
        'table'        => null,
        'privileges'   => [],
        'roles'        => [],
        'grant_option' => $grantOption,
        'sanitized'    => $sanitized,
    ];
}

/**
 * Evaluate parsed SHOW GRANTS statements against the 'runtime' or 'migration' policy.
 *
 * @param string[] $grantLines
 * @return array{
 *   status: 'PASS'|'FAIL'|'NOT VERIFIED',
 *   policy: string,
 *   target_db: string,
 *   global_privileges: string[],
 *   target_db_privileges: string[],
 *   other_scope_grants: string[],
 *   violations: string[],
 *   missing_required: string[],
 *   unrecognized: string[],
 *   has_grant_option: bool
 * }
 */
function evaluateDatabaseGrants(array $grantLines, string $targetDb, string $policy = 'runtime'): array {
    $policyNorm = ($policy === 'migration') ? 'migration' : 'runtime';
    $allowedDbPrivs = ($policyNorm === 'migration') ? SWSC_MIGRATION_ALLOWED_DB_PRIVS : SWSC_RUNTIME_ALLOWED_DB_PRIVS;
    $requiredDbPrivs = ($policyNorm === 'migration') ? SWSC_MIGRATION_ALLOWED_DB_PRIVS : SWSC_RUNTIME_ALLOWED_DB_PRIVS;

    $cleanLines = array_values(array_filter(array_map('trim', $grantLines), fn(string $l): bool => $l !== ''));
    if (count($cleanLines) === 0) {
        return [
            'status'               => 'NOT VERIFIED',
            'policy'               => $policyNorm,
            'target_db'            => $targetDb,
            'global_privileges'    => [],
            'target_db_privileges' => [],
            'other_scope_grants'   => [],
            'violations'           => ['No GRANT statements were returned; least-privilege compliance cannot be verified.'],
            'missing_required'     => $requiredDbPrivs,
            'unrecognized'         => [],
            'has_grant_option'     => false,
        ];
    }

    $globalPrivs = [];
    $targetDbPrivs = [];
    $otherScopeGrants = [];
    $violations = [];
    $unrecognized = [];
    $hasGrantOption = false;

    foreach ($cleanLines as $rawLine) {
        $parsed = parseGrantStatement($rawLine);

        if ($parsed['grant_option']) {
            $hasGrantOption = true;
            $violations[] = 'Account holds WITH GRANT OPTION (forbidden for ' . $policyNorm . ' accounts).';
        }

        if ($parsed['kind'] === 'unrecognized') {
            $unrecognized[] = $parsed['sanitized'];
            $violations[] = 'Unrecognized or unsupported GRANT statement cannot be safely verified: ' . $parsed['sanitized'];
            continue;
        }

        if ($parsed['kind'] === 'proxy') {
            $violations[] = 'Account holds PROXY privilege (forbidden for ' . $policyNorm . ' accounts).';
            continue;
        }

        if ($parsed['kind'] === 'role') {
            $violations[] = 'Account is granted database role(s) (' . implode(', ', $parsed['roles']) . '); verify role privileges manually or replace with direct database-scoped grants.';
            continue;
        }

        // Standard privilege grant
        if ($parsed['scope_type'] === 'global') {
            foreach ($parsed['privileges'] as $priv) {
                $globalPrivs[] = $priv;
                if ($priv !== 'USAGE') {
                    $violations[] = 'Forbidden global privilege on *.*: ' . $priv . ' (only USAGE is permitted globally).';
                }
            }
            continue;
        }

        if ($parsed['scope_type'] === 'wildcard_database') {
            $otherScopeGrants[] = (string)$parsed['database'] . '.*';
            $violations[] = 'Wildcard database-level grant (' . (string)$parsed['database'] . '.*) exceeds single-database scope "' . $targetDb . '".';
            continue;
        }

        $grantDb = (string)($parsed['database'] ?? '');
        if (strcasecmp($grantDb, $targetDb) !== 0) {
            $scopeLabel = $grantDb . '.' . ($parsed['table'] ?? '*');
            $otherScopeGrants[] = $scopeLabel;
            $violations[] = 'Account has privileges on non-application schema "' . $scopeLabel . '" (expected "' . $targetDb . '" only).';
            continue;
        }

        // Target database grant (database-wide or table-scoped)
        foreach ($parsed['privileges'] as $priv) {
            if ($parsed['scope_type'] === 'database') {
                $targetDbPrivs[] = $priv;
            }
            if (!in_array($priv, $allowedDbPrivs, true)) {
                $scopeStr = ($parsed['scope_type'] === 'table')
                    ? ($targetDb . '.' . (string)$parsed['table'])
                    : ($targetDb . '.*');
                $violations[] = 'Excessive ' . $policyNorm . ' privilege on ' . $scopeStr . ': ' . $priv . '.';
            }
        }
    }

    $globalPrivs = array_values(array_unique($globalPrivs));
    $targetDbPrivs = array_values(array_unique($targetDbPrivs));
    $otherScopeGrants = array_values(array_unique($otherScopeGrants));
    $missingRequired = array_values(array_diff($requiredDbPrivs, $targetDbPrivs));

    if (count($missingRequired) > 0) {
        $violations[] = 'Missing required ' . $policyNorm . ' database privilege(s) on `' . $targetDb . '`.*: ' . implode(', ', $missingRequired) . '.';
    }

    $violations = array_values(array_unique($violations));
    $status = (count($violations) === 0) ? 'PASS' : 'FAIL';

    return [
        'status'               => $status,
        'policy'               => $policyNorm,
        'target_db'            => $targetDb,
        'global_privileges'    => $globalPrivs,
        'target_db_privileges' => $targetDbPrivs,
        'other_scope_grants'   => $otherScopeGrants,
        'violations'           => $violations,
        'missing_required'     => $missingRequired,
        'unrecognized'         => $unrecognized,
        'has_grant_option'     => $hasGrantOption,
    ];
}

/**
 * Format a safe manual SHOW GRANTS SQL command for an administrator without exposing passwords.
 */
function formatManualShowGrantsSql(string $currentUserAccount): string {
    if (preg_match('/^([^@]+)@(.+)$/', $currentUserAccount, $m)) {
        $u = str_replace("'", "''", $m[1]);
        $h = str_replace("'", "''", $m[2]);
        return "SHOW GRANTS FOR '$u'@'$h';";
    }
    return 'SHOW GRANTS FOR CURRENT_USER();';
}

/**
 * Inspect the authenticated MySQL/MariaDB account's effective grants using
 * live database metadata and evaluate against the requested policy.
 *
 * Accepts an optional $grantFetcher callable for testing permission-denied / error paths.
 *
 * @return array{
 *   status: 'PASS'|'FAIL'|'NOT VERIFIED',
 *   engine: string,
 *   server_version: string,
 *   current_user: string,
 *   manual_sql: string,
 *   evaluation: array<string, mixed>,
 *   inspection_error: ?string
 * }
 */
function inspectDatabasePrivileges(
    mysqli $conn,
    string $targetDb,
    string $policy = 'runtime',
    ?callable $grantFetcher = null
): array {
    $serverVersion = (string)$conn->server_info;
    $currentUser = '';
    try {
        $metaRes = $conn->query('SELECT VERSION() AS server_version, CURRENT_USER() AS cur_user');
        if ($metaRes) {
            $meta = $metaRes->fetch_assoc();
            if ($meta) {
                $serverVersion = (string)($meta['server_version'] ?? $serverVersion);
                $currentUser = (string)($meta['cur_user'] ?? '');
            }
        }
    } catch (\Throwable $e) {
        // Proceed with server_info fallback
    }

    $engine = (stripos($serverVersion, 'mariadb') !== false) ? 'MariaDB' : 'MySQL';
    $manualSql = formatManualShowGrantsSql($currentUser);

    try {
        if ($grantFetcher !== null) {
            $grantLines = (array)$grantFetcher($conn);
        } else {
            $grantLines = [];
            $res = $conn->query('SHOW GRANTS FOR CURRENT_USER()');
            if ($res) {
                while ($row = $res->fetch_row()) {
                    if (isset($row[0]) && trim((string)$row[0]) !== '') {
                        $grantLines[] = (string)$row[0];
                    }
                }
            }
        }
    } catch (\Throwable $e) {
        return [
            'status'           => 'NOT VERIFIED',
            'engine'           => $engine,
            'server_version'   => $serverVersion,
            'current_user'     => $currentUser,
            'manual_sql'       => $manualSql,
            'evaluation'       => [
                'status'               => 'NOT VERIFIED',
                'policy'               => ($policy === 'migration') ? 'migration' : 'runtime',
                'target_db'            => $targetDb,
                'global_privileges'    => [],
                'target_db_privileges' => [],
                'other_scope_grants'   => [],
                'violations'           => ['Unable to inspect database grants (permission denied or unsupported): ' . $e->getMessage()],
                'missing_required'     => [],
                'unrecognized'         => [],
                'has_grant_option'     => false,
            ],
            'inspection_error' => $e->getMessage(),
        ];
    }

    $eval = evaluateDatabaseGrants($grantLines, $targetDb, $policy);

    return [
        'status'           => $eval['status'],
        'engine'           => $engine,
        'server_version'   => $serverVersion,
        'current_user'     => $currentUser,
        'manual_sql'       => $manualSql,
        'evaluation'       => $eval,
        'inspection_error' => null,
    ];
}

/**
 * Return safe placeholder-only SQL remediation guidance for runtime & migration accounts.
 */
function formatSafeDbRemediation(string $targetDb): string {
    $safeDb = preg_replace('/[^A-Za-z0-9_]/', '', $targetDb) ?: 'swsc_cmp_db';
    return
        "Runtime account (PHP web app):\n" .
        "  CREATE USER 'swsc_app'@'localhost' IDENTIFIED BY '<strong-unique-runtime-password>';\n" .
        "  GRANT SELECT, INSERT, UPDATE, DELETE ON `{$safeDb}`.* TO 'swsc_app'@'localhost';\n" .
        "Separate temporary/deployment migration account:\n" .
        "  CREATE USER 'swsc_migrator'@'localhost' IDENTIFIED BY '<strong-unique-migration-password>';\n" .
        "  GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP ON `{$safeDb}`.* TO 'swsc_migrator'@'localhost';\n" .
        "  FLUSH PRIVILEGES;";
}
