<#
.SYNOPSIS
    Builds a minimal, credential-free PRODUCTION deployment ZIP of SWSC CMP from tracked Git files only.
    Excludes tests, Playwright configs/reports, screenshots, dev packaging scripts, audit docs,
    .git, local credentials, logs, runtime uploads, and node_modules, then audits every entry.
#>
[CmdletBinding()]
param(
    [string]$Ref = 'HEAD',
    [string]$OutputPath = ''
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$repoRoot = (git rev-parse --show-toplevel).Trim()
if (-not $repoRoot) {
    throw 'Not inside a Git repository.'
}

$shortSha = (git rev-parse --short $Ref).Trim()
$distDir = Join-Path $repoRoot 'dist'
if (-not (Test-Path $distDir)) {
    New-Item -ItemType Directory -Force -Path $distDir | Out-Null
}

if ([string]::IsNullOrWhiteSpace($OutputPath)) {
    $OutputPath = Join-Path $distDir "swsc_cmp-production-$shortSha.zip"
}

if (Test-Path $OutputPath) {
    Remove-Item -Force $OutputPath
}

# Build full tracked archive in a temp file, then filter strictly to production runtime paths
$tempFullZip = Join-Path ([System.IO.Path]::GetTempPath()) ("swsc_cmp_tmp_full_" + [guid]::NewGuid().ToString('N') + '.zip')
git -C $repoRoot archive --format=zip --prefix=swsc_cmp/ --output="$tempFullZip" $Ref
if ($LASTEXITCODE -ne 0) {
    throw "git archive failed with exit code $LASTEXITCODE"
}

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

# Strict allowlist of production runtime files and required deployment setup artifacts
$allowedPatterns = @(
    '^swsc_cmp/[^/]+\.php$',
    '^swsc_cmp/\.htaccess$',
    '^swsc_cmp/favicon\.(ico|svg)$',
    '^swsc_cmp/database\.sql$',
    '^swsc_cmp/admin/[^/]+\.php$',
    '^swsc_cmp/student/[^/]+\.php$',
    '^swsc_cmp/teacher/[^/]+\.php$',
    '^swsc_cmp/includes/(db|header|footer|mail_config\.example)\.php$',
    '^swsc_cmp/includes/\.htaccess$',
    '^swsc_cmp/mailer/(\.htaccess|[^/]+\.php)$',
    '^swsc_cmp/css/style\.css$',
    '^swsc_cmp/js/app\.js$',
    '^swsc_cmp/logs/\.htaccess$',
    '^swsc_cmp/migrations/(\.htaccess|[0-9]{3}_[^/]+\.sql)$',
    '^swsc_cmp/uploads/(\.htaccess|\.gitkeep)$',
    '^swsc_cmp/scripts/migrate_uploads_to_private\.php$',
    '^swsc_cmp/docs/DEPLOYMENT_CHECKLIST\.md$'
)

try {
    $srcZip = [System.IO.Compression.ZipFile]::OpenRead($tempFullZip)
    $dstZip = [System.IO.Compression.ZipFile]::Open($OutputPath, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($entry in $srcZip.Entries) {
            if ($entry.FullName.EndsWith('/')) { continue }
            $keep = $false
            foreach ($pat in $allowedPatterns) {
                if ($entry.FullName -match $pat) {
                    $keep = $true
                    break
                }
            }
            if (-not $keep) { continue }

            $newEntry = $dstZip.CreateEntry($entry.FullName, [System.IO.Compression.CompressionLevel]::Optimal)
            $inStream = $entry.Open()
            $outStream = $newEntry.Open()
            try {
                $inStream.CopyTo($outStream)
            } finally {
                $outStream.Dispose()
                $inStream.Dispose()
            }
        }
    } finally {
        $dstZip.Dispose()
        $srcZip.Dispose()
    }
} finally {
    if (Test-Path $tempFullZip) {
        Remove-Item -Force $tempFullZip
    }
}

# Programmatic production archive verification
$auditZip = [System.IO.Compression.ZipFile]::OpenRead($OutputPath)
try {
    $entries = @($auditZip.Entries | ForEach-Object { $_.FullName })
    $violations = New-Object System.Collections.Generic.List[string]

    $requiredFiles = @(
        'swsc_cmp/index.php',
        'swsc_cmp/login.php',
        'swsc_cmp/register.php',
        'swsc_cmp/logout.php',
        'swsc_cmp/forgot_password.php',
        'swsc_cmp/reset_password.php',
        'swsc_cmp/accept_invite.php',
        'swsc_cmp/track.php',
        'swsc_cmp/attachment.php',
        'swsc_cmp/complaint_detail.php',
        'swsc_cmp/edit_complaint.php',
        'swsc_cmp/delete_complaint.php',
        'swsc_cmp/includes/db.php',
        'swsc_cmp/includes/header.php',
        'swsc_cmp/includes/footer.php',
        'swsc_cmp/includes/mail_config.example.php',
        'swsc_cmp/includes/.htaccess',
        'swsc_cmp/admin/dashboard.php',
        'swsc_cmp/admin/complaints.php',
        'swsc_cmp/admin/view_complaint.php',
        'swsc_cmp/admin/users.php',
        'swsc_cmp/admin/export.php',
        'swsc_cmp/admin/mail_test.php',
        'swsc_cmp/student/dashboard.php',
        'swsc_cmp/student/complaint.php',
        'swsc_cmp/student/view.php',
        'swsc_cmp/teacher/dashboard.php',
        'swsc_cmp/teacher/complaint.php',
        'swsc_cmp/teacher/view.php',
        'swsc_cmp/css/style.css',
        'swsc_cmp/js/app.js',
        'swsc_cmp/mailer/PHPMailer.php',
        'swsc_cmp/database.sql',
        'swsc_cmp/migrations/001_audit_hardening.sql',
        'swsc_cmp/migrations/002_enforce_tracking_token_not_null.sql',
        'swsc_cmp/migrations/003_security_remediation.sql',
        'swsc_cmp/migrations/004_fix_complaints_user_fk.sql',
        'swsc_cmp/migrations/005_public_resolution_message.sql',
        'swsc_cmp/scripts/migrate_uploads_to_private.php',
        'swsc_cmp/docs/DEPLOYMENT_CHECKLIST.md'
    )

    foreach ($req in $requiredFiles) {
        if (-not ($entries -contains $req)) {
            $violations.Add("MISSING_REQUIRED: $req")
        }
    }

    $forbiddenPatterns = @(
        '(^|/)\.git(/|$)',
        '(^|/)tests/',
        '(^|/)node_modules/',
        '(^|/)playwright',
        '(^|/)test-results/',
        '(^|/)package(-lock)?\.json$',
        '(^|/)tsconfig\.json$',
        '(^|/)docs/screenshots/',
        '(^|/)includes/mail_config\.php$',
        '(^|/)\.env',
        '(^|/)logs/(?!\.htaccess$).+',
        '(^|/)uploads/(?!(\.gitkeep|\.htaccess)$).+',
        '\.ps1$',
        '\.log$',
        '\.jsonl$',
        'backup.*\.sql$'
    )

    foreach ($e in $entries) {
        foreach ($pat in $forbiddenPatterns) {
            if ($e -match $pat) {
                $violations.Add("FORBIDDEN_ENTRY: $e (matched $pat)")
            }
        }
    }

    # Secret scan against local git-ignored mail_config.php if present
    $localMailConfig = Join-Path $repoRoot 'includes\mail_config.php'
    $localSecret = ''
    if (Test-Path $localMailConfig) {
        $rawCfg = Get-Content $localMailConfig -Raw
        if ($rawCfg -match "MAIL_PASSWORD['""],\s*['""]([^'""]+)['""]") {
            $localSecret = $Matches[1]
        }
    }

    if ($localSecret.Length -ge 6) {
        foreach ($ze in $auditZip.Entries) {
            if ($ze.Length -eq 0 -or $ze.Length -gt 2097152) { continue }
            $sr = New-Object System.IO.StreamReader($ze.Open())
            try {
                if ($sr.ReadToEnd().Contains($localSecret)) {
                    $violations.Add("SECRET_FOUND_IN_PROD_ZIP: $($ze.FullName)")
                }
            } finally {
                $sr.Dispose()
            }
        }
    }

    Write-Output "PRODUCTION_ZIP=$OutputPath"
    Write-Output "ARCHIVE_REF=$Ref ($shortSha)"
    Write-Output "TOTAL_FILES=$($entries.Count)"
    Write-Output "VIOLATIONS=$($violations.Count)"

    if ($violations.Count -gt 0) {
        $violations | ForEach-Object { Write-Error $_ }
        throw 'Production ZIP failed security audit!'
    }
} finally {
    $auditZip.Dispose()
}
