<#
.SYNOPSIS
    Builds a clean, credential-free release ZIP archive of SWSC CMP from tracked Git files only
    and verifies the archive contents programmatically.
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
    $OutputPath = Join-Path $distDir "swsc_cmp-release-$shortSha.zip"
}

if (Test-Path $OutputPath) {
    Remove-Item -Force $OutputPath
}

# Build archive strictly from Git tracked tree (never includes .git, ignored secrets, logs, runtime uploads, or node_modules)
git -C $repoRoot archive --format=zip --prefix=swsc_cmp/ --output="$OutputPath" $Ref
if ($LASTEXITCODE -ne 0) {
    throw "git archive failed with exit code $LASTEXITCODE"
}

# Programmatic contents audit
Add-Type -AssemblyName System.IO.Compression.FileSystem
$zip = [System.IO.Compression.ZipFile]::OpenRead($OutputPath)
try {
    $entries = @($zip.Entries | ForEach-Object { $_.FullName })
    $violations = New-Object System.Collections.Generic.List[string]

    $forbiddenPatterns = @(
        '(^|/)\.git(/|$)',
        '(^|/)includes/mail_config\.php$',
        '(^|/)\.env(\.|$)',
        '(^|/)logs/(?!\.htaccess$).+',
        '(^|/)uploads/(?!(\.gitkeep|\.htaccess)$).+',
        '(^|/)node_modules/',
        '(^|/)playwright-report/',
        '(^|/)test-results/',
        '(^|/)dist/',
        'backup.*\.sql$',
        '\.sql\.bak$',
        '\.log$',
        '\.jsonl$'
    )

    $seen = New-Object 'System.Collections.Generic.HashSet[string]' ([System.StringComparer]::OrdinalIgnoreCase)
    foreach ($entry in $entries) {
        if ($entry -match '(^|/)\.\.(/|$)') {
            $violations.Add("PATH_TRAVERSAL_ENTRY: $entry")
        }
        if (-not $seen.Add($entry)) {
            $violations.Add("DUPLICATE_ENTRY: $entry")
        }
        if ($entry.EndsWith('/')) { continue }
        foreach ($pat in $forbiddenPatterns) {
            if ($entry -match $pat) {
                $violations.Add("FORBIDDEN_ENTRY: $entry (matched $pat)")
            }
        }
    }

    # Verify required safe template is included and has empty MAIL_PASSWORD placeholder
    if (-not ($entries -contains 'swsc_cmp/includes/mail_config.example.php')) {
        $violations.Add('MISSING_REQUIRED: swsc_cmp/includes/mail_config.example.php')
    } else {
        $exEntry = $zip.GetEntry('swsc_cmp/includes/mail_config.example.php')
        $exSr = New-Object System.IO.StreamReader($exEntry.Open())
        try {
            $exText = $exSr.ReadToEnd()
            if ($exText -notmatch "define\('MAIL_PASSWORD',\s*''\)") {
                $violations.Add('NON_PLACEHOLDER_MAIL_EXAMPLE: MAIL_PASSWORD is not empty in mail_config.example.php')
            }
        } finally {
            $exSr.Dispose()
        }
    }

    # Verify no hardcoded local Windows XAMPP path leaks in runtime PHP/JS/CSS
    foreach ($ze in $zip.Entries) {
        if ($ze.FullName -match '^swsc_cmp/(?:[^/]+\.php|(?:admin|student|teacher|includes)/[^/]+\.php|css/style\.css|js/app\.js)$') {
            $srLoc = New-Object System.IO.StreamReader($ze.Open())
            try {
                $txtLoc = $srLoc.ReadToEnd()
                if ($txtLoc -match '(?i)C:[\\/]xampp[\\/]htdocs') {
                    $violations.Add("LOCAL_PATH_LEAK: $($ze.FullName)")
                }
            } finally {
                $srLoc.Dispose()
            }
        }
    }

    # If a local git-ignored includes/mail_config.php exists, verify its secret never appears in any ZIP entry
    $localMailConfig = Join-Path $repoRoot 'includes\mail_config.php'
    $localSecret = ''
    if (Test-Path $localMailConfig) {
        $rawCfg = Get-Content $localMailConfig -Raw
        if ($rawCfg -match "MAIL_PASSWORD['""],\s*['""]([^'""]+)['""]") {
            $localSecret = $Matches[1]
        }
    }

    if ($localSecret.Length -ge 6) {
        foreach ($ze in $zip.Entries) {
            if ($ze.FullName.EndsWith('/') -or $ze.Length -eq 0 -or $ze.Length -gt 2097152) { continue }
            $sr = New-Object System.IO.StreamReader($ze.Open())
            try {
                $text = $sr.ReadToEnd()
                if ($text.Contains($localSecret)) {
                    $violations.Add("SECRET_FOUND_IN_ZIP: $($ze.FullName)")
                }
            } finally {
                $sr.Dispose()
            }
        }
    }

    $fileCount = @($entries | Where-Object { -not $_.EndsWith('/') }).Count
    $sha256 = (Get-FileHash -Path $OutputPath -Algorithm SHA256).Hash.ToLowerInvariant()
    Write-Output "RELEASE_ZIP=$OutputPath"
    Write-Output "ARCHIVE_REF=$Ref ($shortSha)"
    Write-Output "TOTAL_FILES=$fileCount"
    Write-Output "TOTAL_ENTRIES=$($entries.Count)"
    Write-Output "SHA256=$sha256"
    Write-Output "VIOLATIONS=$($violations.Count)"

    if ($violations.Count -gt 0) {
        $violations | ForEach-Object { Write-Error $_ }
        throw 'Release ZIP failed security audit!'
    }
} finally {
    $zip.Dispose()
}
