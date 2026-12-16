<#
.SYNOPSIS
    Updates SHA256SUMS & normalizes LF, cleans Google Drive desktop.ini inside .git/,
    commits changes cleanly, and pushes to GitHub (origin/main) and optional cpanel remote.
#>
param(
    [string]$Message = '',
    [switch]$SkipHash,
    [switch]$SkipCpanel,
    [string]$Tag = ''
)

$ErrorActionPreference = 'Stop'
$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$repoRoot = Split-Path -Parent $scriptDir

$gitCmd = Get-Command git -ErrorAction SilentlyContinue
if (-not $gitCmd) {
    throw "Git CLI (git) tidak ditemukan di PATH. Install Git for Windows terlebih dahulu."
}

Push-Location $repoRoot
try {
    if (-not $SkipHash) {
        $global:LASTEXITCODE = 0
        & (Join-Path $scriptDir 'update-hashes.ps1')
        if ($LASTEXITCODE -and $LASTEXITCODE -ne 0) { throw "update-hashes.ps1 failed with exit code $LASTEXITCODE" }
    }

    if (Test-Path '.git') {
        Get-ChildItem -LiteralPath '.git' -Recurse -Force -Filter 'desktop.ini' -ErrorAction SilentlyContinue |
            Remove-Item -Force -ErrorAction SilentlyContinue
    }

    & git config core.hooksPath .githooks
    & git config core.autocrlf false
    & git config http.sslBackend openssl

    $dirty = & git status --porcelain
    if ($LASTEXITCODE -ne 0) { throw "git status failed" }

    if ($dirty) {
        if ([string]::IsNullOrWhiteSpace($Message)) {
            $Message = 'chore(KisiEditorialOffice): sync updates'
        }
        & git add -A
        if ($LASTEXITCODE -ne 0) { throw "git add failed" }
        & git commit -m $Message
        if ($LASTEXITCODE -ne 0) { throw "git commit failed" }
    }

    if (Test-Path '.git') {
        Get-ChildItem -LiteralPath '.git' -Recurse -Force -Filter 'desktop.ini' -ErrorAction SilentlyContinue |
            Remove-Item -Force -ErrorAction SilentlyContinue
    }

    & git push -u origin main
    if ($LASTEXITCODE -ne 0) { throw "git push origin main failed" }

    if (-not $SkipCpanel) {
        $remotes = @(& git remote)
        if ($remotes -contains 'cpanel') {
            & git push cpanel main
            if ($LASTEXITCODE -ne 0) { throw "git push cpanel main failed" }
            Write-Host "Direct cPanel Git push completed." -ForegroundColor Cyan
        }
    }

    if (-not [string]::IsNullOrWhiteSpace($Tag)) {
        & git tag -a $Tag -m "Release $Tag"
        if ($LASTEXITCODE -ne 0) { throw "git tag failed" }
        & git push origin $Tag
        if ($LASTEXITCODE -ne 0) { throw "git push tag failed" }
    }

    Write-Host "KisiEditorialOffice GitHub sync completed cleanly." -ForegroundColor Green
} finally {
    Pop-Location
}
