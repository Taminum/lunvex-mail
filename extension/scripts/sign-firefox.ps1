param(
    [string]$EnvFile = $env:AMO_ENV_FILE,
    [string]$Origin = $env:LUNVEX_ORIGIN,
    [string]$ExtensionId = $env:LUNVEX_EXTENSION_ID,
    [string]$UpdateUrl = $env:LUNVEX_UPDATE_URL,
    [int]$TimeoutSeconds = 600
)

$ErrorActionPreference = "Stop"

$ExtDir = Resolve-Path (Join-Path $PSScriptRoot "..")
$RepoRoot = Resolve-Path (Join-Path $ExtDir "..")
$PkgJson = Get-Content -Raw -Path (Join-Path $ExtDir "package.json") | ConvertFrom-Json
$Version = [string]$PkgJson.version

if (-not $EnvFile) {
    throw "AMO credentials path is required. Pass -EnvFile or set AMO_ENV_FILE."
}
if (-not (Test-Path -LiteralPath $EnvFile -PathType Leaf)) {
    throw "AMO credentials file not found at specified path. Set AMO_ENV_FILE or pass -EnvFile."
}
if (-not $Origin) {
    throw "LUNVEX_ORIGIN is required. Pass -Origin or set LUNVEX_ORIGIN."
}
if (-not $ExtensionId) {
    throw "LUNVEX_EXTENSION_ID is required. Pass -ExtensionId or set LUNVEX_EXTENSION_ID."
}
$NormalizedOrigin = $Origin.Trim().TrimEnd('/')

function Parse-AmoCredentials {
    param([string]$Path)

    $lines = [System.IO.File]::ReadAllLines($Path)
    $keyValMap = @{}
    $bareTokens = New-Object System.Collections.Generic.List[string]

    foreach ($rawLine in $lines) {
        $line = $rawLine.Trim()
        if ($line -eq "" -or $line.StartsWith("#")) { continue }
        if ($line -match '^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.+)$') {
            $k = $matches[1]
            $v = $matches[2].Trim()
            if (($v.StartsWith('"') -and $v.EndsWith('"')) -or ($v.StartsWith("'") -and $v.EndsWith("'"))) {
                $v = $v.Substring(1, $v.Length - 2)
            }
            $keyValMap[$k] = $v
        } else {
            $bareTokens.Add($line)
        }
    }

    $issuer = $null
    $secret = $null

    foreach ($k in @("WEB_EXT_API_KEY", "AMO_JWT_ISSUER", "AMO_API_KEY")) {
        if ($keyValMap.ContainsKey($k) -and $keyValMap[$k]) {
            $issuer = $keyValMap[$k]
            break
        }
    }
    foreach ($k in @("WEB_EXT_API_SECRET", "AMO_JWT_SECRET", "AMO_API_SECRET")) {
        if ($keyValMap.ContainsKey($k) -and $keyValMap[$k]) {
            $secret = $keyValMap[$k]
            break
        }
    }

    # Support bare multi-line credential format (e.g. label line + issuer line + label line + hex secret line)
    if (-not $issuer) {
        foreach ($tok in $bareTokens) {
            if ($tok -match '^user:[A-Za-z0-9:._-]{4,}$') {
                $issuer = $tok
                break
            }
        }
    }
    if (-not $secret) {
        foreach ($tok in $bareTokens) {
            if ($tok -match '^[0-9a-fA-F]{32,256}$') {
                $secret = $tok
                break
            }
        }
    }

    if (-not $issuer -or -not $secret) {
        throw "Failed to locate AMO JWT issuer/secret pair in credentials file (neither KEY=VAL nor bare issuer/secret lines matched)."
    }

    return @{
        Issuer = $issuer
        Secret = $secret
    }
}

$creds = $null
$prevOrigin = $env:LUNVEX_ORIGIN
$prevExtId = $env:LUNVEX_EXTENSION_ID
$prevUpdateUrl = $env:LUNVEX_UPDATE_URL
try {
    Push-Location $ExtDir

    if (-not (Test-Path -Path (Join-Path $ExtDir "node_modules\.bin\web-ext.cmd"))) {
        throw "web-ext binary missing under extension/node_modules/.bin. Run 'npm install' inside extension/ first."
    }

    $env:LUNVEX_ORIGIN = $NormalizedOrigin
    $env:LUNVEX_EXTENSION_ID = $ExtensionId.Trim()
    if ($UpdateUrl) {
        $env:LUNVEX_UPDATE_URL = $UpdateUrl.Trim()
    } else {
        $env:LUNVEX_UPDATE_URL = $null
    }

    Write-Host "[1/5] Generating icons and building extension targets..."
    & node (Join-Path $ExtDir "scripts\generate-icons.mjs")
    if ($LASTEXITCODE -ne 0) { throw "Icon generation failed with exit code $LASTEXITCODE" }

    & node (Join-Path $ExtDir "scripts\build.mjs")
    if ($LASTEXITCODE -ne 0) { throw "Extension build failed with exit code $LASTEXITCODE" }

    $ProdDir = Join-Path $ExtDir "dist\firefox-prod"
    $SignedOutDir = Join-Path $ExtDir "artifacts\firefox-signed"
    if (Test-Path -LiteralPath $SignedOutDir) {
        Remove-Item -Recurse -Force -LiteralPath $SignedOutDir
    }
    New-Item -ItemType Directory -Force -Path $SignedOutDir | Out-Null

    Write-Host "[2/5] Running web-ext lint (--self-hosted) on dist/firefox-prod..."
    & (Join-Path $ExtDir "node_modules\.bin\web-ext.cmd") lint --self-hosted --source-dir $ProdDir
    if ($LASTEXITCODE -ne 0) { throw "web-ext lint failed with exit code $LASTEXITCODE" }

    Write-Host "[3/5] Loading AMO credentials strictly into child-process memory..."
    $creds = Parse-AmoCredentials -Path $EnvFile
    [Environment]::SetEnvironmentVariable("WEB_EXT_API_KEY", $creds.Issuer, "Process")
    [Environment]::SetEnvironmentVariable("WEB_EXT_API_SECRET", $creds.Secret, "Process")

    $ManifestObj = Get-Content -Raw -Path (Join-Path $ProdDir "manifest.json") | ConvertFrom-Json
    $AddonId = [string]$ManifestObj.browser_specific_settings.gecko.id

    Write-Host "[4/5] Checking AMO for existing approved version $Version or submitting unlisted build..."
    & node (Join-Path $ExtDir "scripts\download-amo-signed.mjs") $AddonId $Version $SignedOutDir $TimeoutSeconds
    $dlExit = $LASTEXITCODE
    if ($dlExit -eq 2) {
        & (Join-Path $ExtDir "node_modules\.bin\web-ext.cmd") sign `
            --channel=unlisted `
            --source-dir $ProdDir `
            --artifacts-dir $SignedOutDir `
            --timeout ($TimeoutSeconds * 1000)

        if ($LASTEXITCODE -ne 0) {
            throw "AMO unlisted signing exited with status $LASTEXITCODE (credentials never logged)."
        }
    } elseif ($dlExit -ne 0) {
        throw "AMO existing-version check/download exited with status $dlExit (credentials never logged)."
    }

    $xpiFiles = @(Get-ChildItem -LiteralPath $SignedOutDir -Filter "*.xpi" | Sort-Object LastWriteTime -Descending)
    if ($xpiFiles.Count -eq 0) {
        throw "web-ext sign returned 0, but no signed .xpi file was produced in artifacts/firefox-signed."
    }
    $SignedXpi = $xpiFiles[0]

    $ReleaseExtDir = Join-Path $RepoRoot "dist\extensions"
    $PublicExtDir = Join-Path $RepoRoot "public\downloads\extensions"
    New-Item -ItemType Directory -Force -Path $ReleaseExtDir | Out-Null
    New-Item -ItemType Directory -Force -Path $PublicExtDir | Out-Null

    $NamedXpi = "lunvex-mail-companion-firefox-v$Version.xpi"
    $ReleaseXpiPath = Join-Path $ReleaseExtDir $NamedXpi
    $PublicVersionedXpiPath = Join-Path $PublicExtDir $NamedXpi
    $PublicXpiPath = Join-Path $PublicExtDir "lunvex-mail-companion-firefox.xpi"

    # Preserve all historical signed XPI files (v1.0.0, v1.0.1, etc.) before writing current metadata
    Get-ChildItem -LiteralPath $ReleaseExtDir -Filter "lunvex-mail-companion-firefox-v*.xpi" | ForEach-Object {
        if ($_.Name -ne $NamedXpi) {
            Copy-Item -Force -LiteralPath $_.FullName -Destination (Join-Path $PublicExtDir $_.Name)
        }
    }

    # Publish signed XPI files BEFORE updating catalog.json and updates.json
    Copy-Item -Force -LiteralPath $SignedXpi.FullName -Destination $ReleaseXpiPath
    Copy-Item -Force -LiteralPath $SignedXpi.FullName -Destination $PublicVersionedXpiPath
    Copy-Item -Force -LiteralPath $SignedXpi.FullName -Destination $PublicXpiPath

    $XpiSha256 = (Get-FileHash -Algorithm SHA256 -LiteralPath $ReleaseXpiPath).Hash.ToLowerInvariant()
    [System.IO.File]::WriteAllText("$ReleaseXpiPath.sha256", "$XpiSha256  $NamedXpi`n", [System.Text.UTF8Encoding]::new($false))

    Write-Host "[5/5] Updating public/downloads/extensions/catalog.json and updates.json..."
    $CatalogPath = Join-Path $PublicExtDir "catalog.json"
    $CatalogObj = Get-Content -Raw -Path $CatalogPath | ConvertFrom-Json
    $CatalogObj.companionVersion = $Version
    $CatalogObj.releasedAtUtc = ([DateTime]::UtcNow.ToString("yyyy-MM-ddTHH:mm:ssZ"))
    $CatalogObj.firefox.id = $AddonId
    $CatalogObj.firefox.minBrowserVersion = "140.0"
    $CatalogObj.firefox.signingStatus = "signed"
    $CatalogObj.firefox.downloadUrl = "/downloads/extensions/$NamedXpi"
    $CatalogObj.firefox.updateManifestUrl = "/downloads/extensions/updates.json"
    $CatalogObj.firefox.sha256 = $XpiSha256
    [System.IO.File]::WriteAllText($CatalogPath, ($CatalogObj | ConvertTo-Json -Depth 10) + "`n", [System.Text.UTF8Encoding]::new($false))

    $UpdatesEntries = @()
    $AllVersionedXpis = Get-ChildItem -LiteralPath $PublicExtDir -Filter "lunvex-mail-companion-firefox-v*.xpi" | Sort-Object {
        if ($_.Name -match "lunvex-mail-companion-firefox-v(\d+\.\d+\.\d+)\.xpi$") {
            [version]$Matches[1]
        } else {
            [version]"0.0.0"
        }
    }
    foreach ($xpiFile in $AllVersionedXpis) {
        if ($xpiFile.Name -match "lunvex-mail-companion-firefox-v(\d+\.\d+\.\d+)\.xpi$") {
            $verStr = $Matches[1]
            $verSha = (Get-FileHash -Algorithm SHA256 -LiteralPath $xpiFile.FullName).Hash.ToLowerInvariant()
            $minFfVer = if ($verStr -eq "1.0.0") { "128.0" } else { "140.0" }
            $UpdatesEntries += [ordered]@{
                version = $verStr
                update_link = "$NormalizedOrigin/downloads/extensions/$($xpiFile.Name)"
                update_hash = "sha256:$verSha"
                applications = [ordered]@{
                    gecko = [ordered]@{
                        strict_min_version = $minFfVer
                    }
                }
            }
        }
    }

    $UpdatesObj = [ordered]@{
        addons = [ordered]@{
            $AddonId = [ordered]@{
                updates = $UpdatesEntries
            }
        }
    }
    $UpdatesPath = Join-Path $PublicExtDir "updates.json"
    [System.IO.File]::WriteAllText($UpdatesPath, ($UpdatesObj | ConvertTo-Json -Depth 10) + "`n", [System.Text.UTF8Encoding]::new($false))

    Write-Host "FIREFOX_SIGNED_OK"
    Write-Host "Artifact: dist/extensions/$NamedXpi"
    Write-Host "Public:   public/downloads/extensions/$NamedXpi"
    Write-Host "SHA-256:  $XpiSha256"
} finally {
    [Environment]::SetEnvironmentVariable("WEB_EXT_API_KEY", $null, "Process")
    [Environment]::SetEnvironmentVariable("WEB_EXT_API_SECRET", $null, "Process")
    [Environment]::SetEnvironmentVariable("LUNVEX_ORIGIN", $prevOrigin, "Process")
    [Environment]::SetEnvironmentVariable("LUNVEX_EXTENSION_ID", $prevExtId, "Process")
    [Environment]::SetEnvironmentVariable("LUNVEX_UPDATE_URL", $prevUpdateUrl, "Process")
    $creds = $null
    Pop-Location
}
