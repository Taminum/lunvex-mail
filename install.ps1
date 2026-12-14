<#
.SYNOPSIS
    Lunvex Mail Native Windows Demo Installer (Docker Desktop Linux Containers).
.DESCRIPTION
    Installs and runs the local Lunvex Mail demo stack on Windows 10/11 x64
    using an existing Docker Desktop installation (without creating or starting
    any separate WSL distro or secondary Docker Engine).
.EXAMPLE
    irm https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2-rc.6/install.ps1 | iex
.EXAMPLE
    & ([scriptblock]::Create((irm https://raw.githubusercontent.com/taminum/lunvex-mail/v1.4.2-rc.6/install.ps1))) -Port 18089 -NoBrowser
#>
[CmdletBinding()]
param(
    [int]$Port = 0,
    [string]$StackDir = "",
    [string]$Tag = "",
    [string]$Ref = "",
    [string]$Owner = "owner",
    [string]$Context = "",
    [switch]$NoBrowser,
    [switch]$NonInteractive,
    [switch]$LocalImages,
    [switch]$DryRun,
    [switch]$Help
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

try {
    [Console]::OutputEncoding = [System.Text.Encoding]::UTF8
} catch {}

try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
} catch {}

$InstallerVersion = "1.4.2-rc.6"
$DefaultRef = "v1.4.2-rc.6"
$GitHubRepo = "taminum/lunvex-mail"
$ProjectName = "lunvex-mail-demo"
$DefaultDemoPort = 18088

if ([string]::IsNullOrWhiteSpace($Tag)) {
    if (-not [string]::IsNullOrWhiteSpace($env:LUNVEX_IMAGE_TAG)) {
        $Tag = $env:LUNVEX_IMAGE_TAG.Trim()
    } else {
        $Tag = $InstallerVersion
    }
}
if ([string]::IsNullOrWhiteSpace($Ref)) {
    if (-not [string]::IsNullOrWhiteSpace($env:LUNVEX_INSTALL_REF)) {
        $Ref = $env:LUNVEX_INSTALL_REF.Trim()
    } else {
        $Ref = $DefaultRef
    }
}

if ($Help) {
    @"
Lunvex Mail Windows Docker Desktop Installer (v$InstallerVersion)

Usage:
  install.ps1 [options]

One-line Quick Start (PowerShell 5.1 / 7+):
  irm https://raw.githubusercontent.com/$GitHubRepo/$Ref/install.ps1 | iex

With custom flags:
  & ([scriptblock]::Create((irm https://raw.githubusercontent.com/$GitHubRepo/$Ref/install.ps1))) -Port 18089 -NoBrowser

Options:
  -Port <int>         Local bind port on 127.0.0.1 (default: $DefaultDemoPort, or existing stack port on re-run)
  -StackDir <path>    Stack directory (default: %LOCALAPPDATA%\LunvexMail\demo)
  -Tag <tag>          Docker image tag (default: $InstallerVersion)
  -Ref <git-ref>      GitHub release ref/tag for payload download (default: $DefaultRef)
  -Owner <username>   Initial admin username (default: owner)
  -Context <name>     Explicit Docker Desktop Linux context name (default: auto-detect desktop-linux)
  -NoBrowser          Do not launch browser automatically after readiness check
  -NonInteractive     Skip interactive confirmations / browser launch
  -LocalImages        Use already-loaded local images instead of pulling from GHCR
  -DryRun             Validate Docker Desktop, context, paths, and port without modifying system
  -Help               Show this help text
"@ | Write-Host
    exit 0
}

function Write-Step {
    param([string]$Message)
    Write-Host "[lunvex-install] $Message"
}

function Fail-Install {
    param([string]$Message)
    Write-Host "[lunvex-install] ERROR: $Message" -ForegroundColor Red
    exit 1
}

function Write-Utf8NoBomLf {
    param([string]$Path, [string]$Content)
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    $lf = $Content.Replace("`r`n", "`n")
    [System.IO.File]::WriteAllText($Path, $lf, $utf8NoBom)
}

function Read-EnvMap {
    param([string]$EnvPath)
    $map = @{}
    if (-not (Test-Path -LiteralPath $EnvPath)) {
        return $map
    }
    foreach ($line in [System.IO.File]::ReadAllLines($EnvPath)) {
        if ($line -match '^\s*$' -or $line -match '^\s*#') { continue }
        $idx = $line.IndexOf('=')
        if ($idx -gt 0) {
            $k = $line.Substring(0, $idx).Trim()
            $v = $line.Substring($idx + 1).Trim().Trim('"')
            $map[$k] = $v
        }
    }
    return $map
}

function Invoke-DockerRaw {
    param(
        [string]$DockerExe,
        [string]$PinnedContext,
        [string[]]$Arguments
    )
    $oldHost = $env:DOCKER_HOST
    $oldCtx = $env:DOCKER_CONTEXT
    $prevEap = $ErrorActionPreference
    try {
        Remove-Item Env:DOCKER_HOST -ErrorAction SilentlyContinue
        Remove-Item Env:DOCKER_CONTEXT -ErrorAction SilentlyContinue
        $ErrorActionPreference = "Continue"
        if ([string]::IsNullOrWhiteSpace($PinnedContext)) {
            $out = & $DockerExe @Arguments 2>&1
        } else {
            $fullArgs = @("--context", $PinnedContext) + $Arguments
            $out = & $DockerExe @fullArgs 2>&1
        }
        $code = $LASTEXITCODE
        return @{
            ExitCode = $code
            Output   = @($out | Where-Object { $null -ne $_ } | ForEach-Object { $_.ToString() })
        }
    } finally {
        $ErrorActionPreference = $prevEap
        if ($null -ne $oldHost) { $env:DOCKER_HOST = $oldHost } else { Remove-Item Env:DOCKER_HOST -ErrorAction SilentlyContinue }
        if ($null -ne $oldCtx) { $env:DOCKER_CONTEXT = $oldCtx } else { Remove-Item Env:DOCKER_CONTEXT -ErrorAction SilentlyContinue }
    }
}

function Invoke-DockerStreaming {
    param(
        [string]$DockerExe,
        [string]$PinnedContext,
        [string[]]$Arguments,
        [string]$FailMessage
    )
    $oldHost = $env:DOCKER_HOST
    $oldCtx = $env:DOCKER_CONTEXT
    $prevEap = $ErrorActionPreference
    try {
        Remove-Item Env:DOCKER_HOST -ErrorAction SilentlyContinue
        Remove-Item Env:DOCKER_CONTEXT -ErrorAction SilentlyContinue
        $ErrorActionPreference = "Continue"
        if ([string]::IsNullOrWhiteSpace($PinnedContext)) {
            & $DockerExe @Arguments 2>&1 | ForEach-Object { Write-Host $_.ToString() }
        } else {
            $fullArgs = @("--context", $PinnedContext) + $Arguments
            & $DockerExe @fullArgs 2>&1 | ForEach-Object { Write-Host $_.ToString() }
        }
        $code = $LASTEXITCODE
        if ($code -ne 0) {
            Fail-Install "$FailMessage (docker exit code $code)"
        }
    } finally {
        $ErrorActionPreference = $prevEap
        if ($null -ne $oldHost) { $env:DOCKER_HOST = $oldHost } else { Remove-Item Env:DOCKER_HOST -ErrorAction SilentlyContinue }
        if ($null -ne $oldCtx) { $env:DOCKER_CONTEXT = $oldCtx } else { Remove-Item Env:DOCKER_CONTEXT -ErrorAction SilentlyContinue }
    }
}

function Resolve-DockerExe {
    $cmd = Get-Command "docker.exe" -ErrorAction SilentlyContinue
    if ($cmd -and -not [string]::IsNullOrWhiteSpace($cmd.Source)) {
        return $cmd.Source
    }
    $fallback = Join-Path $env:ProgramFiles "Docker\Docker\resources\bin\docker.exe"
    if (Test-Path -LiteralPath $fallback) {
        return $fallback
    }
    Fail-Install "Docker Desktop (docker.exe) was not found. Install Docker Desktop for Windows (Linux containers mode), start it, and re-run this command."
}

function Resolve-DockerDesktopContext {
    param([string]$DockerExe, [string]$RequestedContext)

    $ctxRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext "" -Arguments @("context", "ls", "--format", "{{.Name}}|{{.DockerEndpoint}}|{{.Current}}")
    if ($ctxRes.ExitCode -ne 0) {
        Fail-Install "Unable to query Docker contexts via '$DockerExe context ls'. Ensure Docker Desktop is installed properly."
    }

    $contexts = @()
    foreach ($line in $ctxRes.Output) {
        if ($line -match '^([^|]+)\|([^|]*)\|') {
            $contexts += @{
                Name     = $matches[1].Trim()
                Endpoint = $matches[2].Trim()
            }
        }
    }

    $chosen = $null
    if (-not [string]::IsNullOrWhiteSpace($RequestedContext)) {
        $chosen = $contexts | Where-Object { $_.Name -eq $RequestedContext } | Select-Object -First 1
        if (-not $chosen) {
            Fail-Install "Requested Docker context '$RequestedContext' was not found. Available contexts: $(($contexts | ForEach-Object { $_.Name }) -join ', ')."
        }
        if ($chosen.Endpoint -and $chosen.Endpoint -notmatch 'npipe://.*dockerDesktopLinuxEngine|npipe://.*docker_engine') {
            Fail-Install "Context '$($chosen.Name)' points to endpoint '$($chosen.Endpoint)', not a local Docker Desktop Engine. Refusing remote/secondary Engine."
        }
    } else {
        $chosen = $contexts | Where-Object { $_.Name -eq "desktop-linux" -or $_.Endpoint -match 'dockerDesktopLinuxEngine' } | Select-Object -First 1
        if (-not $chosen) {
            $defCtx = $contexts | Where-Object { $_.Name -eq "default" -and $_.Endpoint -match '^npipe:////\./pipe/docker_engine$' } | Select-Object -First 1
            if ($defCtx) {
                $chosen = $defCtx
            }
        }
        if (-not $chosen) {
            Fail-Install "Could not find Docker Desktop Linux context ('desktop-linux' / 'npipe:////./pipe/dockerDesktopLinuxEngine'). Start Docker Desktop in Linux containers mode or pass -Context <desktop-context>."
        }
    }

    $infoRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $chosen.Name -Arguments @("info", "--format", "{{.ID}}|{{.OSType}}|{{.OperatingSystem}}|{{.ServerVersion}}")
    if ($infoRes.ExitCode -ne 0) {
        $errText = ($infoRes.Output -join " ").Trim()
        Fail-Install "Docker Desktop is installed but the Engine in context '$($chosen.Name)' is not reachable. Please launch Docker Desktop, wait until 'Engine running' is shown, and re-run. Details: $errText"
    }

    $infoLine = ($infoRes.Output | Where-Object { $_ -match '^[^|]+\|[^|]+\|' } | Select-Object -First 1)
    if ([string]::IsNullOrWhiteSpace($infoLine)) {
        Fail-Install "Unexpected output from 'docker info' in context '$($chosen.Name)'."
    }
    $parts = $infoLine.Split('|', 4)
    $engineId = $parts[0].Trim()
    $osType = $parts[1].Trim()
    $osName = $parts[2].Trim()
    $serverVer = $parts[3].Trim()

    if ($osType -ne "linux") {
        Fail-Install "Docker Desktop is currently in '$osType' container mode. Switch Docker Desktop to 'Linux containers' (tray whale icon -> Switch to Linux containers...) and re-run."
    }
    if ($osName -notmatch 'Docker Desktop' -and $chosen.Endpoint -notmatch 'dockerDesktopLinuxEngine') {
        Fail-Install "Context '$($chosen.Name)' reports OS '$osName' rather than Docker Desktop. Refusing to attach to another/WSL Docker Engine."
    }

    $compRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $chosen.Name -Arguments @("compose", "version", "--short")
    if ($compRes.ExitCode -ne 0) {
        Fail-Install "Docker Compose v2 plugin is unavailable in context '$($chosen.Name)'."
    }
    $compVerRaw = (($compRes.Output | Select-Object -First 1) -replace '^v', '').Trim()
    if ($compVerRaw -match '^(\d+)\.(\d+)') {
        $maj = [int]$matches[1]
        $min = [int]$matches[2]
        if ($maj -lt 2 -or ($maj -eq 2 -and $min -lt 20)) {
            Fail-Install "Docker Compose v2.20+ is required (found v$compVerRaw). Please update Docker Desktop."
        }
    }

    return @{
        Name          = $chosen.Name
        Endpoint      = $chosen.Endpoint
        EngineId      = $engineId
        OperatingSys  = $osName
        ServerVersion = $serverVer
        ComposeVer    = $compVerRaw
    }
}

function Test-PortInUse {
    param([int]$TestPort)
    $listeners = [System.Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners()
    foreach ($ep in $listeners) {
        if ($ep.Port -eq $TestPort) {
            return $true
        }
    }
    return $false
}

function Test-PortOwnedByProject {
    param([string]$DockerExe, [string]$PinnedContext, [int]$TestPort, [string]$ComposeProject)
    $res = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $PinnedContext -Arguments @("ps", "--filter", "label=com.docker.compose.project=$ComposeProject", "--format", "{{.Ports}}")
    if ($res.ExitCode -ne 0) { return $false }
    $joined = ($res.Output -join "`n")
    return ($joined -match "(^|[ ,\n]):$TestPort->|127\.0\.0\.1:$TestPort->|0\.0\.0\.0:$TestPort->")
}

function Find-NextFreePort {
    param([int]$StartPort)
    for ($p = $StartPort + 1; $p -le ($StartPort + 50); $p++) {
        if (-not (Test-PortInUse -TestPort $p)) {
            return $p
        }
    }
    return ($StartPort + 1)
}

function Set-StrictSecretAcl {
    param([string]$TargetPath, [bool]$IsDirectory)
    try {
        $me = [System.Security.Principal.WindowsIdentity]::GetCurrent().User
        $systemSid = New-Object System.Security.Principal.SecurityIdentifier("S-1-5-18")
        if ($IsDirectory) {
            $acl = New-Object System.Security.AccessControl.DirectorySecurity
        } else {
            $acl = New-Object System.Security.AccessControl.FileSecurity
        }
        $acl.SetAccessRuleProtection($true, $false)
        $rights = [System.Security.AccessControl.FileSystemRights]::FullControl
        $allow = [System.Security.AccessControl.AccessControlType]::Allow
        if ($IsDirectory) {
            $inherit = [System.Security.AccessControl.InheritanceFlags]"ContainerInherit, ObjectInherit"
            $prop = [System.Security.AccessControl.PropagationFlags]::None
            $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($me, $rights, $inherit, $prop, $allow)))
            $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($systemSid, $rights, $inherit, $prop, $allow)))
        } else {
            $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($me, $rights, $allow)))
            $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($systemSid, $rights, $allow)))
        }
        Set-Acl -LiteralPath $TargetPath -AclObject $acl
    } catch {
        Write-Step "Warning: Could not tighten NTFS ACL on '$TargetPath': $($_.Exception.Message)"
    }
}

function New-RandomSecret {
    param([int]$Length, [ValidateSet("hex", "alnum")][string]$Mode)
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        if ($Mode -eq "hex") {
            $bytes = New-Object byte[] $Length
            $rng.GetBytes($bytes)
            return (($bytes | ForEach-Object { $_.ToString("x2") }) -join "")
        }
        $alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789".ToCharArray()
        $chars = New-Object char[] $Length
        $buf = New-Object byte[] ($Length * 4)
        $pos = 0
        while ($pos -lt $Length) {
            $rng.GetBytes($buf)
            foreach ($b in $buf) {
                if ($b -lt 248) { # 248 = 62 * 4, avoids modulo bias
                    $chars[$pos] = $alphabet[$b % 62]
                    $pos++
                    if ($pos -ge $Length) { break }
                }
            }
        }
        return -join $chars
    } finally {
        $rng.Dispose()
    }
}

function Ensure-SecretFile {
    param([string]$Path, [int]$Length, [string]$Mode)
    if (Test-Path -LiteralPath $Path) {
        $existing = [System.IO.File]::ReadAllText($Path).Trim()
        if ($existing.Length -gt 0) {
            Set-StrictSecretAcl -TargetPath $Path -IsDirectory $false
            return $false
        }
    }
    $val = New-RandomSecret -Length $Length -Mode $Mode
    Write-Utf8NoBomLf -Path $Path -Content $val
    Set-StrictSecretAcl -TargetPath $Path -IsDirectory $false
    return $true
}

# ---- Step 1: Host & Docker Desktop Validation ----
Write-Step "[1/6] Checking Windows host and Docker Desktop..."

if (-not [Environment]::Is64BitOperatingSystem) {
    Fail-Install "64-bit Windows (x64) is required."
}
$procArch = $env:PROCESSOR_ARCHITECTURE
if ($procArch -and $procArch -notin @("AMD64", "EM64T")) {
    Fail-Install "Architecture '$procArch' is not supported in v$InstallerVersion (Windows x64 / amd64 required)."
}

if ($Tag -notmatch '^[A-Za-z0-9._-]+$') {
    Fail-Install "Invalid image tag '$Tag'."
}
if ($Owner -notmatch '^[a-z0-9._-]{3,32}$') {
    Fail-Install "Invalid owner username '$Owner' (expected 3-32 lowercase [a-z0-9._-])."
}

$DockerExe = Resolve-DockerExe
$Desktop = Resolve-DockerDesktopContext -DockerExe $DockerExe -RequestedContext $Context

$LocalDataRoot = if (-not [string]::IsNullOrWhiteSpace($env:LOCALAPPDATA)) {
    $env:LOCALAPPDATA
} else {
    Join-Path $env:USERPROFILE "AppData\Local"
}

if ([string]::IsNullOrWhiteSpace($StackDir)) {
    $StackDir = Join-Path $LocalDataRoot "LunvexMail\demo"
}
$CliBinDir = Join-Path $LocalDataRoot "LunvexMail\bin"
$PointerFile = Join-Path $LocalDataRoot "LunvexMail\stack-path"
$MarkerFile = Join-Path $StackDir ".lunvex-docker-install"
$EnvFile = Join-Path $StackDir ".env"

if (Test-Path -LiteralPath $StackDir) {
    $items = @(Get-ChildItem -LiteralPath $StackDir -Force -ErrorAction SilentlyContinue)
    if ($items.Count -gt 0 -and -not (Test-Path -LiteralPath $MarkerFile)) {
        Fail-Install "Target directory '$StackDir' already exists with unrelated files. Specify a clean -StackDir and re-run."
    }
}

$ExistingEnv = Read-EnvMap -EnvPath $EnvFile
if ($Port -eq 0) {
    if ($ExistingEnv.ContainsKey("LUNVEX_DEMO_PORT") -and $ExistingEnv["LUNVEX_DEMO_PORT"] -match '^\d+$') {
        $Port = [int]$ExistingEnv["LUNVEX_DEMO_PORT"]
    } else {
        $Port = $DefaultDemoPort
    }
}
if ($Port -lt 1 -or $Port -gt 65535) {
    Fail-Install "Invalid -Port '$Port' (expected 1..65535)."
}

if (Test-PortInUse -TestPort $Port) {
    if (Test-PortOwnedByProject -DockerExe $DockerExe -PinnedContext $Desktop.Name -TestPort $Port -ComposeProject $ProjectName) {
        Write-Step "Port $Port is already used by existing '$ProjectName' container (idempotent update)."
    } else {
        $suggestedPort = Find-NextFreePort -StartPort $Port
        Fail-Install "TCP port $Port is already in use on this host. Suggested free port: $suggestedPort. Re-run with: -Port $suggestedPort"
    }
}

# Check disk space >= 2 GiB on target drive
try {
    $rootPath = [System.IO.Path]::GetPathRoot($StackDir)
    if ([string]::IsNullOrWhiteSpace($rootPath)) { $rootPath = [System.IO.Path]::GetPathRoot($LocalDataRoot) }
    $driveName = $rootPath.TrimEnd('\', ':')
    $driveInfo = Get-PSDrive -Name $driveName -ErrorAction SilentlyContinue
    if ($driveInfo -and $driveInfo.Free -lt (2GB)) {
        $freeMb = [math]::Floor($driveInfo.Free / 1MB)
        Fail-Install "Insufficient free disk space on drive ${driveName}: ($freeMb MiB free, require at least 2048 MiB)."
    }
} catch {}

if ($DryRun) {
    Write-Host ""
    Write-Host "=== Lunvex Mail Windows Installer Dry-Run Plan ==="
    Write-Host "Docker Context   : $($Desktop.Name) ($($Desktop.Endpoint))"
    Write-Host "Engine ID        : $($Desktop.EngineId) ($($Desktop.OperatingSys), Docker $($Desktop.ServerVersion), Compose $($Desktop.ComposeVer))"
    Write-Host "Compose Project  : $ProjectName"
    Write-Host "Stack Directory  : $StackDir"
    Write-Host "CLI Directory    : $CliBinDir"
    Write-Host "Web UI URL       : http://127.0.0.1:$Port"
    Write-Host "Image Tag        : $Tag (LocalImages=$LocalImages)"
    Write-Host "Owner Username   : $Owner"
    Write-Host "Dry-run complete. No changes were written."
    exit 0
}

# ---- Step 2: Acquire & Verify Release Payload ----
$PayloadDir = ""
$TempDownloadDir = $null
$HasLocalCheckout = $false
if (-not [string]::IsNullOrWhiteSpace($PSScriptRoot)) {
    $localCompose = Join-Path $PSScriptRoot "deploy\docker\compose.yml"
    $localCli = Join-Path $PSScriptRoot "deploy\bin\lunvex-mail.ps1"
    if ((Test-Path -LiteralPath $localCompose) -and (Test-Path -LiteralPath $localCli)) {
        $HasLocalCheckout = $true
        $PayloadDir = Join-Path $PSScriptRoot "deploy"
    }
}

try {
    if ($HasLocalCheckout) {
        Write-Step "[2/6] Using local repository deployment assets ($PayloadDir)..."
    } else {
        Write-Step "[2/6] Downloading release $Ref and verifying SHA-256 checksums..."
        $tarExe = (Get-Command "tar.exe" -ErrorAction SilentlyContinue)
        if (-not $tarExe) {
            Fail-Install "Built-in Windows 'tar.exe' was not found. Windows 10 1803+ / Windows 11 is required."
        }
        $refVer = $Ref -replace '^v', ''
        $tarUrl = if (-not [string]::IsNullOrWhiteSpace($env:LUNVEX_TARBALL_URL)) { $env:LUNVEX_TARBALL_URL } else { "https://github.com/$GitHubRepo/releases/download/v$refVer/lunvex-mail-v$refVer.tar.gz" }
        $shaUrl = if (-not [string]::IsNullOrWhiteSpace($env:LUNVEX_SHA256SUMS_URL)) { $env:LUNVEX_SHA256SUMS_URL } else { "$tarUrl.sha256" }
        $allSumsUrl = if (-not [string]::IsNullOrWhiteSpace($env:LUNVEX_ALL_SHA256SUMS_URL)) { $env:LUNVEX_ALL_SHA256SUMS_URL } else { "https://github.com/$GitHubRepo/releases/download/v$refVer/SHA256SUMS.txt" }
        $lockUrl = if (-not [string]::IsNullOrWhiteSpace($env:LUNVEX_LOCKFILE_URL)) { $env:LUNVEX_LOCKFILE_URL } else { "https://github.com/$GitHubRepo/releases/download/v$refVer/compose.release-lock.yml" }

        $TempDownloadDir = Join-Path ([System.IO.Path]::GetTempPath()) ("lunvex-install-" + [Guid]::NewGuid().ToString("N"))
        New-Item -ItemType Directory -Path $TempDownloadDir -Force | Out-Null

        $tarFile = Join-Path $TempDownloadDir "release.tar.gz"
        $shaFile = Join-Path $TempDownloadDir "release.sha256"
        $allSumsFile = Join-Path $TempDownloadDir "SHA256SUMS.txt"
        $lockFileTmp = Join-Path $TempDownloadDir "compose.release-lock.yml"

        Invoke-WebRequest -UseBasicParsing -Uri $tarUrl -OutFile $tarFile
        Invoke-WebRequest -UseBasicParsing -Uri $shaUrl -OutFile $shaFile

        $shaRaw = ([System.IO.File]::ReadAllText($shaFile).Trim() -split '\s+')[0]
        if ($shaRaw -notmatch '^[0-9a-fA-F]{64}$') {
            Fail-Install "Invalid SHA-256 checksum format received from $shaUrl."
        }
        $actualSha = (Get-FileHash -LiteralPath $tarFile -Algorithm SHA256).Hash.ToLowerInvariant()
        if ($actualSha -ne $shaRaw.ToLowerInvariant()) {
            Fail-Install "SHA-256 checksum mismatch for release payload! Expected $shaRaw, got $actualSha."
        }
        Write-Step "Release archive SHA-256 verified: $actualSha"

        if (-not $LocalImages) {
            try {
                Invoke-WebRequest -UseBasicParsing -Uri $lockUrl -OutFile $lockFileTmp
                try {
                    Invoke-WebRequest -UseBasicParsing -Uri $allSumsUrl -OutFile $allSumsFile
                    $lockExpectedLine = [System.IO.File]::ReadAllLines($allSumsFile) | Where-Object { $_ -match '\s+compose\.release-lock\.yml$' } | Select-Object -First 1
                    if ($lockExpectedLine -and ($lockExpectedLine.Trim() -match '^([0-9a-fA-F]{64})\s+')) {
                        $lockExpectedHash = $matches[1].ToLowerInvariant()
                        $lockActualHash = (Get-FileHash -LiteralPath $lockFileTmp -Algorithm SHA256).Hash.ToLowerInvariant()
                        if ($lockActualHash -ne $lockExpectedHash) {
                            Fail-Install "SHA-256 checksum mismatch for compose.release-lock.yml! Expected $lockExpectedHash, got $lockActualHash."
                        }
                        Write-Step "Digest lockfile SHA-256 verified: $lockActualHash"
                    }
                } catch {}
            } catch {
                Write-Step "Note: compose.release-lock.yml not fetched for $Ref ($($_.Exception.Message)); falling back to tag $Tag."
                Remove-Item -LiteralPath $lockFileTmp -Force -ErrorAction SilentlyContinue
            }
        }

        & $tarExe.Source -xzf $tarFile -C $TempDownloadDir
        if ($LASTEXITCODE -ne 0) {
            Fail-Install "Failed extracting release archive with tar.exe (exit code $LASTEXITCODE)."
        }
        $foundCompose = Get-ChildItem -LiteralPath $TempDownloadDir -Recurse -Filter "compose.yml" -File | Where-Object { $_.DirectoryName -match '[\\/]deploy[\\/]docker$' } | Select-Object -First 1
        if (-not $foundCompose) {
            Fail-Install "Extracted archive does not contain deploy/docker/compose.yml."
        }
        $PayloadDir = Split-Path -Parent $foundCompose.DirectoryName
    }

    # ---- Prepare stack directory, secrets & configuration ----
    $SecretsDir = Join-Path $StackDir "secrets"
    New-Item -ItemType Directory -Path $SecretsDir -Force | Out-Null
    Set-StrictSecretAcl -TargetPath $SecretsDir -IsDirectory $true

    $DockerPayload = Join-Path $PayloadDir "docker"
    Copy-Item -LiteralPath (Join-Path $DockerPayload "compose.yml") -Destination (Join-Path $StackDir "compose.yml") -Force
    Copy-Item -LiteralPath (Join-Path $DockerPayload "compose.demo.yml") -Destination (Join-Path $StackDir "compose.demo.yml") -Force
    Copy-Item -LiteralPath (Join-Path $DockerPayload "compose.external-proxy.yml") -Destination (Join-Path $StackDir "compose.external-proxy.yml") -Force
    Copy-Item -LiteralPath (Join-Path $DockerPayload "certbot-entrypoint.sh") -Destination (Join-Path $StackDir "certbot-entrypoint.sh") -Force
    $downloadedLock = if ($TempDownloadDir) { Join-Path $TempDownloadDir "compose.release-lock.yml" } else { "" }
    $targetLock = Join-Path $StackDir "compose.release-lock.yml"
    if ((-not $LocalImages) -and $downloadedLock -and (Test-Path -LiteralPath $downloadedLock)) {
        Copy-Item -LiteralPath $downloadedLock -Destination $targetLock -Force
    }
    Write-Utf8NoBomLf -Path $MarkerFile -Content "lunvex-docker-windows-v$InstallerVersion`n"

    $null = Ensure-SecretFile -Path (Join-Path $SecretsDir "app_secret") -Length 32 -Mode "hex"
    $null = Ensure-SecretFile -Path (Join-Path $SecretsDir "db_app_password") -Length 32 -Mode "alnum"
    $null = Ensure-SecretFile -Path (Join-Path $SecretsDir "db_ingest_password") -Length 32 -Mode "alnum"
    $null = Ensure-SecretFile -Path (Join-Path $SecretsDir "db_postfix_password") -Length 32 -Mode "alnum"
    $null = Ensure-SecretFile -Path (Join-Path $SecretsDir "db_root_password") -Length 32 -Mode "alnum"
    $demoPwCreated = Ensure-SecretFile -Path (Join-Path $SecretsDir "demo_owner_password") -Length 20 -Mode "alnum"
    $DemoPassword = [System.IO.File]::ReadAllText((Join-Path $SecretsDir "demo_owner_password")).Trim()

    $envContent = @"
LUNVEX_PROJECT_NAME=$ProjectName
LUNVEX_IMAGE_APP=ghcr.io/$GitHubRepo
LUNVEX_IMAGE_WEB=ghcr.io/${GitHubRepo}-web
LUNVEX_IMAGE_POSTFIX=ghcr.io/${GitHubRepo}-postfix
LUNVEX_IMAGE_TAG=$Tag
LUNVEX_DOCKER_CONTEXT=$($Desktop.Name)
LUNVEX_DOCKER_ENGINE_ID=$($Desktop.EngineId)
LUNVEX_SECRETS_DIR=./secrets
LUNVEX_COMPOSE_OVERRIDES=compose.demo.yml
COMPOSE_PROFILES=demo
APP_ENV=production
APP_DEBUG=false
LUNVEX_WEB_HOST=localhost
APP_URL=http://127.0.0.1:$Port
MAIL_PRIMARY_DOMAIN=demo.lunvex.local
MAIL_HOST=mail.demo.lunvex.local
MAIL_HOST_IPV6_ENABLED=false
TLS_MODE=disabled
LUNVEX_TLS_CERT_DIR=localhost
LUNVEX_TLS_MAIL_CERT_DIR=localhost
LUNVEX_ACME_EMAIL=
LUNVEX_DEMO_MODE=true
LUNVEX_DEMO_PORT=$Port
LUNVEX_PROXY_PORT=8080
SESSION_COOKIE_SECURE=false
SESSION_COOKIE_SAMESITE=Lax
DB_NAME=lunvex_mail
DB_USER=lunvex_app
INGEST_DB_USER=lunvex_ingest
POSTFIX_DB_USER=lunvex_postfix
DEMO_OWNER_USER=$Owner
RSPAMD_URL=
"@
    Write-Utf8NoBomLf -Path $EnvFile -Content $envContent

    # Install Windows CLI wrapper & add %LOCALAPPDATA%\LunvexMail\bin to User PATH
    New-Item -ItemType Directory -Path $CliBinDir -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $PayloadDir "bin\lunvex-mail.ps1") -Destination (Join-Path $CliBinDir "lunvex-mail.ps1") -Force
    Copy-Item -LiteralPath (Join-Path $PayloadDir "bin\lunvex-mail.cmd") -Destination (Join-Path $CliBinDir "lunvex-mail.cmd") -Force
    Write-Utf8NoBomLf -Path $PointerFile -Content "$StackDir`n"

    try {
        $regPath = "HKCU:\Environment"
        $userPath = (Get-ItemProperty -LiteralPath $regPath -Name Path -ErrorAction SilentlyContinue).Path
        $entries = @()
        if (-not [string]::IsNullOrWhiteSpace($userPath)) {
            $entries = @($userPath -split ';' | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
        }
        if ($entries -notcontains $CliBinDir) {
            $newUserPath = (($entries + $CliBinDir) -join ';')
            Set-ItemProperty -LiteralPath $regPath -Name Path -Value $newUserPath
        }
        if (($env:Path -split ';') -notcontains $CliBinDir) {
            $env:Path = "$CliBinDir;$env:Path"
        }
    } catch {
        Write-Step "Note: Add '$CliBinDir' to your Windows PATH to invoke 'lunvex-mail' directly."
    }

    $ComposeArgs = @(
        "compose",
        "--project-directory", $StackDir,
        "-p", $ProjectName,
        "--env-file", $EnvFile,
        "-f", (Join-Path $StackDir "compose.yml"),
        "-f", (Join-Path $StackDir "compose.demo.yml")
    )
    if ((-not $LocalImages) -and (Test-Path -LiteralPath $targetLock)) {
        $ComposeArgs += @("-f", $targetLock)
    }

    # ---- Step 3: Pull Images & Isolated Migration ----
    if (-not $LocalImages) {
        Write-Step "[3/6] Pulling Lunvex Mail images into Docker Desktop ($($Desktop.Name))..."
        Invoke-DockerStreaming -DockerExe $DockerExe -PinnedContext $Desktop.Name -Arguments ($ComposeArgs + @("pull")) -FailMessage "Failed pulling container images from GHCR"
    } else {
        Write-Step "[3/6] Using local images loaded in Docker Desktop ($($Desktop.Name))..."
    }

    Write-Step "[4/6] Starting MariaDB and running isolated schema migration..."
    Invoke-DockerStreaming -DockerExe $DockerExe -PinnedContext $Desktop.Name -Arguments ($ComposeArgs + @("up", "-d", "db")) -FailMessage "Failed starting MariaDB container"
    Invoke-DockerStreaming -DockerExe $DockerExe -PinnedContext $Desktop.Name -Arguments ($ComposeArgs + @("run", "--rm", "-T", "migrate")) -FailMessage "Isolated database migration failed"

    # ---- Step 5: Start Services & Seed Demo Data ----
    Write-Step "[5/6] Starting containers and seeding demo inbox..."
    Invoke-DockerStreaming -DockerExe $DockerExe -PinnedContext $Desktop.Name -Arguments ($ComposeArgs + @("up", "-d", "app", "web", "ingest", "postfix", "scheduler", "backup-worker")) -FailMessage "Failed starting Lunvex Mail containers"
    Invoke-DockerStreaming -DockerExe $DockerExe -PinnedContext $Desktop.Name -Arguments ($ComposeArgs + @("run", "--rm", "-T", "demo-seed")) -FailMessage "Demo data initialization failed"

    # ---- Step 6: Verify Healthchecks AND Real Host HTTP Availability ----
    Write-Step "[6/6] Waiting for container health and Windows localhost reachability (http://127.0.0.1:$Port)..."
    $appUrl = "http://127.0.0.1:$Port"
    $containersReady = $false
    $lastUnhealthy = @("pending")
    for ($i = 0; $i -lt 45; $i++) {
        $psRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $Desktop.Name -Arguments ($ComposeArgs + @("ps", "--format", "json"))
        $bad = @()
        if ($psRes.ExitCode -eq 0 -and $psRes.Output.Count -gt 0) {
            foreach ($line in $psRes.Output) {
                $trimmed = $line.Trim()
                if ([string]::IsNullOrWhiteSpace($trimmed) -or -not $trimmed.StartsWith("{")) { continue }
                try {
                    $obj = $trimmed | ConvertFrom-Json
                    if ($obj.Service -in @("demo-seed", "migrate")) { continue }
                    if ($obj.State -ne "running" -or (-not [string]::IsNullOrWhiteSpace($obj.Health) -and $obj.Health -ne "healthy")) {
                        $bad += "$($obj.Service):$($obj.State)/$($obj.Health)"
                    }
                } catch {}
            }
        } else {
            $bad += "compose_ps_unavailable"
        }
        $lastUnhealthy = $bad
        if ($bad.Count -eq 0) {
            $containersReady = $true
            break
        }
        Start-Sleep -Seconds 2
    }

    if (-not $containersReady) {
        Write-Host ""
        Write-Host "Timed out waiting for containers to report healthy: $($lastUnhealthy -join ', ')" -ForegroundColor Red
        Write-Host "Diagnostics:"
        Write-Host "  `"$CliBinDir\lunvex-mail.cmd`" status"
        Write-Host "  `"$CliBinDir\lunvex-mail.cmd`" logs --tail 50"
        exit 1
    }

    $httpReady = $false
    $lastHttpErr = ""
    for ($j = 0; $j -lt 20; $j++) {
        try {
            $resp = Invoke-WebRequest -UseBasicParsing -Uri "$appUrl/api/session" -TimeoutSec 5
            $bodyStr = if ($resp.Content -is [byte[]]) { [System.Text.Encoding]::UTF8.GetString($resp.Content) } else { [string]$resp.Content }
            if ($resp.StatusCode -eq 200 -and $bodyStr -match '"authenticated"\s*:\s*false') {
                $httpReady = $true
                break
            }
            $lastHttpErr = "HTTP $($resp.StatusCode)"
        } catch {
            $lastHttpErr = $_.Exception.Message
        }
        Start-Sleep -Seconds 2
    }

    if (-not $httpReady) {
        Write-Host ""
        Write-Host "Containers started, but $appUrl/api/session did not become reachable from Windows ($lastHttpErr)." -ForegroundColor Red
        Write-Host "Diagnostics:"
        Write-Host "  `"$CliBinDir\lunvex-mail.cmd`" doctor"
        Write-Host "  `"$CliBinDir\lunvex-mail.cmd`" logs web --tail 50"
        exit 1
    }

    $pwNote = if ($demoPwCreated) { $DemoPassword } else { "$DemoPassword (preserved existing demo password)" }
    Write-Host ""
    Write-Host "========================================================================"
    Write-Host "READY - Lunvex Mail Local Demo is running in Docker Desktop ($($Desktop.Name))!"
    Write-Host "========================================================================"
    Write-Host "  Web UI URL   : $appUrl"
    Write-Host "  Username     : $Owner"
    Write-Host "  Password     : $pwNote"
    Write-Host "  Mail Domain  : demo.lunvex.local (synthetic OTP messages seeded)"
    Write-Host "  Stack Dir    : $StackDir"
    Write-Host "  CLI Wrapper  : $CliBinDir\lunvex-mail.cmd"
    Write-Host ""
    Write-Host "Manage stack:"
    Write-Host "  lunvex-mail status"
    Write-Host "  lunvex-mail doctor"
    Write-Host "  lunvex-mail logs -f"
    Write-Host "  lunvex-mail uninstall         (stops containers; preserves volumes & secrets)"
    Write-Host "  lunvex-mail uninstall -Purge  (deletes only this demo stack and its volumes)"
    Write-Host "========================================================================"

    if (-not $NoBrowser -and -not $NonInteractive) {
        try {
            Start-Process $appUrl | Out-Null
        } catch {
            Write-Step "Open $appUrl in your browser to sign in."
        }
    }
} finally {
    if ($TempDownloadDir -and (Test-Path -LiteralPath $TempDownloadDir)) {
        Remove-Item -LiteralPath $TempDownloadDir -Recurse -Force -ErrorAction SilentlyContinue
    }
}
