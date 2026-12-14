<#
.SYNOPSIS
    Lunvex Mail Docker Desktop Operational CLI Wrapper for Windows (PowerShell 5.1 / 7+).
#>
[CmdletBinding()]
param(
    [Parameter(ValueFromRemainingArguments = $true)]
    [string[]]$CliArgs = @()
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"
if ($null -eq $CliArgs) { $CliArgs = @() }

try {
    [Console]::OutputEncoding = [System.Text.Encoding]::UTF8
} catch {}
try {
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
} catch {}

$Version = "1.4.2-rc.6"
$GitHubRepo = "taminum/lunvex-mail"
$StackDir = $env:LUNVEX_STACK_DIR
$script:LastDockerExitCode = 0
$script:LastDoctorExitCode = 0

function Write-Info {
    param([string]$Message)
    Write-Host "[lunvex-mail] $Message"
}

function Fail-Cli {
    param([string]$Message)
    Write-Host "[lunvex-mail] ERROR: $Message" -ForegroundColor Red
    exit 1
}

function Write-Utf8NoBomLf {
    param([string]$Path, [string]$Content)
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($Path, $Content.Replace("`r`n", "`n"), $utf8NoBom)
}

function Show-Usage {
    @"
Lunvex Mail CLI (Windows Docker Desktop Stack Manager v$Version)

Usage:
  lunvex-mail [--stack-dir <path> | -StackDir <path>] <command> [options]

Commands:
  status                                    Show containers, URL, context, mode, and version
  logs [service] [--tail N | -Tail N] [-f]  Tail container logs
  restart [service]                         Restart all services or a single service
  backup [--mode essential|full]            Trigger immediate backup (--test-remote, --retention-dry-run)
  restore [args...]                         Run backup inspection/restore CLI (--wipe requires confirm or --yes)
  owner <username>                          Create owner account or reset password interactively
  update [--tag <tag>] [--lockfile <path>]  Run full backup + DB snapshot, update, migrate, verify doctor
  rollback [--restore-db] [--yes]           Revert to previous tag & digest lockfile saved before update
  doctor                                    Verify Docker Desktop context, health, preflight, and host HTTP
  uninstall [--purge | -Purge] [--yes]      Stop containers cleanly (data preserved unless -Purge -Yes)
  version                                   Print CLI version
"@ | Write-Host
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
    Fail-Cli "docker.exe was not found. Ensure Docker Desktop for Windows is installed and running."
}

function Invoke-DockerRaw {
    param([string]$DockerExe, [string]$PinnedContext, [string[]]$Arguments)
    $oldHost = $env:DOCKER_HOST
    $oldCtx = $env:DOCKER_CONTEXT
    $prevEap = $ErrorActionPreference
    try {
        Remove-Item Env:DOCKER_HOST -ErrorAction SilentlyContinue
        Remove-Item Env:DOCKER_CONTEXT -ErrorAction SilentlyContinue
        $ErrorActionPreference = "Continue"
        $fullArgs = @("--context", $PinnedContext) + $Arguments
        $out = & $DockerExe @fullArgs 2>&1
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

function Invoke-DockerPassthrough {
    param([string]$DockerExe, [string]$PinnedContext, [string[]]$Arguments)
    $oldHost = $env:DOCKER_HOST
    $oldCtx = $env:DOCKER_CONTEXT
    $prevEap = $ErrorActionPreference
    $script:LastDockerExitCode = 1
    try {
        Remove-Item Env:DOCKER_HOST -ErrorAction SilentlyContinue
        Remove-Item Env:DOCKER_CONTEXT -ErrorAction SilentlyContinue
        $ErrorActionPreference = "Continue"
        $fullArgs = @("--context", $PinnedContext) + $Arguments
        & $DockerExe @fullArgs
        $script:LastDockerExitCode = [int]$LASTEXITCODE
    } finally {
        $ErrorActionPreference = $prevEap
        if ($null -ne $oldHost) { $env:DOCKER_HOST = $oldHost } else { Remove-Item Env:DOCKER_HOST -ErrorAction SilentlyContinue }
        if ($null -ne $oldCtx) { $env:DOCKER_CONTEXT = $oldCtx } else { Remove-Item Env:DOCKER_CONTEXT -ErrorAction SilentlyContinue }
    }
}

function Resolve-StackDir {
    if (-not [string]::IsNullOrWhiteSpace($script:StackDir)) {
        if (-not (Test-Path -LiteralPath $script:StackDir)) {
            Fail-Cli "Stack directory does not exist: $($script:StackDir)"
        }
    } else {
        $localRoot = if (-not [string]::IsNullOrWhiteSpace($env:LOCALAPPDATA)) { $env:LOCALAPPDATA } else { Join-Path $env:USERPROFILE "AppData\Local" }
        $pointer = Join-Path $localRoot "LunvexMail\stack-path"
        $defDir = Join-Path $localRoot "LunvexMail\demo"
        if (Test-Path -LiteralPath $pointer) {
            $script:StackDir = [System.IO.File]::ReadAllText($pointer).Trim()
        } elseif (Test-Path -LiteralPath $defDir) {
            $script:StackDir = $defDir
        } else {
            Fail-Cli "Could not locate Lunvex Mail stack directory. Pass -StackDir <path> or run install.ps1 first."
        }
    }
    $composePath = Join-Path $script:StackDir "compose.yml"
    $envPath = Join-Path $script:StackDir ".env"
    if (-not (Test-Path -LiteralPath $composePath) -or -not (Test-Path -LiteralPath $envPath)) {
        Fail-Cli "Invalid stack directory (missing compose.yml or .env): $($script:StackDir)"
    }
}

function Read-EnvMap {
    param([string]$EnvPath)
    $map = @{}
    if (-not (Test-Path -LiteralPath $EnvPath)) { return $map }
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

function Read-EnvVar {
    param([string]$Key, [string]$DefaultVal = "")
    $map = Read-EnvMap -EnvPath (Join-Path $script:StackDir ".env")
    if ($map.ContainsKey($Key) -and $map[$Key] -ne "") {
        return $map[$Key]
    }
    return $DefaultVal
}

function Set-EnvVar {
    param([string]$Key, [string]$Value)
    $envPath = Join-Path $script:StackDir ".env"
    $lines = [System.IO.File]::ReadAllLines($envPath)
    $out = New-Object System.Collections.Generic.List[string]
    $updated = $false
    foreach ($line in $lines) {
        if ($line -match "^$([regex]::Escape($Key))=") {
            $out.Add("$Key=$Value")
            $updated = $true
        } else {
            $out.Add($line)
        }
    }
    if (-not $updated) {
        $out.Add("$Key=$Value")
    }
    Write-Utf8NoBomLf -Path $envPath -Content (($out -join "`n") + "`n")
}

function Get-StackContext {
    param([string]$DockerExe)
    Resolve-StackDir
    $ctx = Read-EnvVar -Key "LUNVEX_DOCKER_CONTEXT" -DefaultVal "desktop-linux"
    $infoRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("info", "--format", "{{.ID}}|{{.OSType}}|{{.OperatingSystem}}")
    if ($infoRes.ExitCode -ne 0) {
        $errText = ($infoRes.Output -join " ").Trim()
        Fail-Cli "Docker Desktop context '$ctx' is unavailable. Start Docker Desktop (Linux containers mode) and try again. Details: $errText"
    }
    $line = ($infoRes.Output | Where-Object { $_ -match '^[^|]+\|' } | Select-Object -First 1)
    if ($line -and ($line.Split('|')[1].Trim() -ne "linux")) {
        Fail-Cli "Docker Desktop context '$ctx' is not running Linux containers."
    }
    return $ctx
}

function Get-ComposeBaseArgs {
    Resolve-StackDir
    $project = Read-EnvVar -Key "LUNVEX_PROJECT_NAME" -DefaultVal "lunvex-mail-demo"
    $envPath = Join-Path $script:StackDir ".env"
    $argsList = New-Object System.Collections.Generic.List[string]
    $argsList.Add("compose")
    $argsList.Add("--project-directory")
    $argsList.Add($script:StackDir)
    $argsList.Add("-p")
    $argsList.Add($project)
    $argsList.Add("--env-file")
    $argsList.Add($envPath)
    $argsList.Add("-f")
    $argsList.Add((Join-Path $script:StackDir "compose.yml"))

    $overrides = Read-EnvVar -Key "LUNVEX_COMPOSE_OVERRIDES" -DefaultVal ""
    if (-not [string]::IsNullOrWhiteSpace($overrides)) {
        foreach ($item in ($overrides -split ',')) {
            $trimmed = $item.Trim()
            if (-not [string]::IsNullOrWhiteSpace($trimmed)) {
                $p = Join-Path $script:StackDir $trimmed
                if (Test-Path -LiteralPath $p) {
                    $argsList.Add("-f")
                    $argsList.Add($p)
                }
            }
        }
    }
    $lockPath = Join-Path $script:StackDir "compose.release-lock.yml"
    if ((Test-Path -LiteralPath $lockPath) -and ((",$overrides,") -notlike "*,compose.release-lock.yml,*")) {
        $argsList.Add("-f")
        $argsList.Add($lockPath)
    }
    return ,$argsList.ToArray()
}

function Wait-ForHealthy {
    param([string]$DockerExe, [string]$PinnedContext, [string[]]$ComposeBase)
    Write-Info "Waiting for services to report healthy (up to 90s)..."
    $lastBad = @("pending")
    for ($i = 0; $i -lt 45; $i++) {
        $psRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $PinnedContext -Arguments ($ComposeBase + @("ps", "--format", "json"))
        $bad = @()
        if ($psRes.ExitCode -eq 0 -and $psRes.Output.Count -gt 0) {
            foreach ($line in $psRes.Output) {
                $t = $line.Trim()
                if ([string]::IsNullOrWhiteSpace($t) -or -not $t.StartsWith("{")) { continue }
                try {
                    $c = $t | ConvertFrom-Json
                    if ($c.Service -in @("demo-seed", "migrate")) { continue }
                    if ($c.State -ne "running" -or (-not [string]::IsNullOrWhiteSpace($c.Health) -and $c.Health -ne "healthy")) {
                        $bad += "$($c.Service):$($c.State)/$($c.Health)"
                    }
                } catch {}
            }
        } else {
            $bad += "compose_ps_unavailable"
        }
        $lastBad = $bad
        if ($bad.Count -eq 0) {
            return $true
        }
        Start-Sleep -Seconds 2
    }
    Write-Host "[WARN] Timed out waiting for services to become healthy: $($lastBad -join ', ')" -ForegroundColor Yellow
    return $false
}

function Wait-ForHostHttp {
    param([string]$AppUrl)
    for ($i = 0; $i -lt 15; $i++) {
        try {
            $resp = Invoke-WebRequest -UseBasicParsing -Uri "$AppUrl/api/session" -TimeoutSec 5
            $body = if ($resp.Content -is [byte[]]) { [System.Text.Encoding]::UTF8.GetString($resp.Content) } else { [string]$resp.Content }
            if ($resp.StatusCode -eq 200 -and $body -match '"authenticated"\s*:\s*false') {
                return $true
            }
        } catch {}
        Start-Sleep -Seconds 2
    }
    return $false
}

# ---- Parse top-level flags ----
$idx = 0
while ($idx -lt $CliArgs.Count) {
    $a = $CliArgs[$idx]
    if ($a -in @("--stack-dir", "-StackDir")) {
        if ($idx + 1 -ge $CliArgs.Count) { Fail-Cli "Missing path after $a" }
        $StackDir = $CliArgs[$idx + 1]
        $idx += 2
    } elseif ($a -like "--stack-dir=*") {
        $StackDir = $a.Substring("--stack-dir=".Length)
        $idx += 1
    } elseif ($a -in @("--help", "-Help", "-h")) {
        Show-Usage
        exit 0
    } elseif ($a -in @("version", "--version", "-Version", "-v")) {
        Write-Host "lunvex-mail $Version"
        exit 0
    } else {
        break
    }
}

if ($idx -ge $CliArgs.Count) {
    Show-Usage
    exit 1
}

$subCmd = $CliArgs[$idx].ToLowerInvariant()
$rest = @()
if ($idx + 1 -lt $CliArgs.Count) {
    $rest = @($CliArgs[($idx + 1)..($CliArgs.Count - 1)])
}

function Invoke-Doctor {
    param([string]$DockerExe)
    $ctx = Get-StackContext -DockerExe $DockerExe
    $base = Get-ComposeBaseArgs
    $appUrl = Read-EnvVar "APP_URL" "http://127.0.0.1:18088"
    $demoMode = Read-EnvVar "LUNVEX_DEMO_MODE" "false"
    $failures = 0

    Write-Info "Checking Docker Desktop context '$ctx' and containers..."
    Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("ps", "--format", "table {{.Service}}\t{{.State}}\t{{.Status}}"))
    if ($script:LastDockerExitCode -ne 0) { $failures++ }

    $psRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("ps", "--format", "json"))
    $bad = @()
    if ($psRes.ExitCode -eq 0) {
        foreach ($line in $psRes.Output) {
            $t = $line.Trim()
            if ([string]::IsNullOrWhiteSpace($t) -or -not $t.StartsWith("{")) { continue }
            try {
                $c = $t | ConvertFrom-Json
                if ($c.Service -in @("demo-seed", "migrate")) { continue }
                if ($c.State -ne "running" -or (-not [string]::IsNullOrWhiteSpace($c.Health) -and $c.Health -ne "healthy")) {
                    $bad += "$($c.Service):$($c.State)/$($c.Health)"
                }
            } catch {}
        }
    } else {
        $bad += "compose_ps_error"
    }
    if ($bad.Count -gt 0) {
        Write-Host "[WARN] Unhealthy or stopped services: $($bad -join ', ')" -ForegroundColor Yellow
        $failures++
    } else {
        Write-Info "All running services report healthy."
    }

    Write-Info "Running application & DB preflight inside app container..."
    Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("exec", "-T", "app", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli", "/app/bin/preflight.php", "--verify-db"))
    if ($script:LastDockerExitCode -ne 0) { $failures++ }

    Write-Info "Running backup worker preflight inside backup-worker container..."
    Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("exec", "-T", "backup-worker", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli-backup", "/app/bin/preflight.php", "--verify-worker"))
    if ($script:LastDockerExitCode -ne 0) { $failures++ }

    Write-Info "Checking Windows host reachability ($appUrl/api/session)..."
    if (-not (Wait-ForHostHttp -AppUrl $appUrl)) {
        Write-Host "[WARN] Windows host HTTP check failed on $appUrl/api/session" -ForegroundColor Yellow
        $failures++
    } else {
        Write-Info "Host HTTP check passed ($appUrl/api/session -> 200)."
    }

    if ($demoMode -eq "true") {
        $webPortRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("ps", "-q", "web"))
        if ($webPortRes.ExitCode -eq 0 -and $webPortRes.Output.Count -gt 0) {
            $cid = $webPortRes.Output[0].Trim()
            $portsInspect = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("inspect", "--format", "{{json .NetworkSettings.Ports}}", $cid)
            $portsJson = ($portsInspect.Output -join "")
            if ($portsJson -match '"HostIp":"0\.0\.0\.0"' -or $portsJson -match '"HostIp":"::"') {
                Write-Host "[WARN] Demo web container is bound publicly instead of 127.0.0.1!" -ForegroundColor Yellow
                $failures++
            }
        }
        $pfPortRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("ps", "-q", "postfix"))
        if ($pfPortRes.ExitCode -eq 0 -and $pfPortRes.Output.Count -gt 0) {
            $pcid = $pfPortRes.Output[0].Trim()
            $pInspect = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("inspect", "--format", "{{json .NetworkSettings.Ports}}", $pcid)
            if (($pInspect.Output -join "") -match '"HostPort"') {
                Write-Host "[WARN] Demo postfix container unexpectedly published a host port!" -ForegroundColor Yellow
                $failures++
            }
        }
    }

    if ($failures -gt 0) {
        $script:LastDoctorExitCode = 1
        return
    }
    Write-Info "Doctor passed cleanly."
    $script:LastDoctorExitCode = 0
}

$DockerExe = Resolve-DockerExe

switch ($subCmd) {
    "status" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        $appUrl = Read-EnvVar "APP_URL"
        $webHost = Read-EnvVar "LUNVEX_WEB_HOST"
        $mailHost = Read-EnvVar "MAIL_HOST"
        $primary = Read-EnvVar "MAIL_PRIMARY_DOMAIN"
        $tlsMode = Read-EnvVar "TLS_MODE" "disabled"
        $demoMode = Read-EnvVar "LUNVEX_DEMO_MODE" "false"
        $tag = Read-EnvVar "LUNVEX_IMAGE_TAG" $Version
        Write-Host "Stack directory : $StackDir"
        Write-Host "Docker context  : $ctx"
        Write-Host "Application URL : $appUrl"
        Write-Host "Primary domain  : $primary (MX: $mailHost, Web: $webHost)"
        Write-Host "Image tag       : $tag"
        Write-Host "Mode / TLS      : demo=$demoMode, tls=$tlsMode"
        Write-Host ""
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("ps"))
        exit $script:LastDockerExitCode
    }

    "logs" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        $follow = $false
        $tail = "100"
        $svc = ""
        $i = 0
        while ($i -lt $rest.Count) {
            $arg = $rest[$i]
            if ($arg -in @("-f", "--follow", "-Follow")) {
                $follow = $true; $i++
            } elseif ($arg -in @("--tail", "-Tail")) {
                if ($i + 1 -lt $rest.Count) { $tail = $rest[$i + 1]; $i += 2 } else { Fail-Cli "Missing number after $arg" }
            } elseif ($arg -like "--tail=*") {
                $tail = $arg.Substring("--tail=".Length); $i++
            } else {
                $svc = $arg; $i++
            }
        }
        $cmdArgs = $base + @("logs", "--tail=$tail")
        if ($follow) { $cmdArgs += "-f" }
        if (-not [string]::IsNullOrWhiteSpace($svc)) { $cmdArgs += $svc }
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments $cmdArgs
        exit $script:LastDockerExitCode
    }

    "restart" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("restart") + $rest)
        exit $script:LastDockerExitCode
    }

    "backup" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        $mode = "essential"
        $action = "run-now"
        $i = 0
        while ($i -lt $rest.Count) {
            $arg = $rest[$i]
            if ($arg -in @("--mode", "-Mode")) {
                if ($i + 1 -lt $rest.Count) { $mode = $rest[$i + 1]; $i += 2 } else { Fail-Cli "Missing value after $arg" }
            } elseif ($arg -like "--mode=*") {
                $mode = $arg.Substring("--mode=".Length); $i++
            } elseif ($arg -in @("--test-remote", "-TestRemote")) {
                $action = "test-remote"; $i++
            } elseif ($arg -in @("--retention-dry-run", "-RetentionDryRun")) {
                $action = "retention-dry-run"; $i++
            } else {
                Fail-Cli "Unknown backup option: $arg"
            }
        }
        switch ($action) {
            "run-now" {
                if ($mode -notin @("essential", "full")) { Fail-Cli "Invalid --mode '$mode' (expected essential or full)." }
                Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("exec", "-T", "backup-worker", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli-backup", "/app/bin/worker.php", "--run-now", "--mode=$mode"))
                exit $script:LastDockerExitCode
            }
            "test-remote" {
                Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("exec", "-T", "backup-worker", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli-backup", "/app/bin/worker.php", "--test-remote"))
                exit $script:LastDockerExitCode
            }
            "retention-dry-run" {
                Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("exec", "-T", "backup-worker", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli-backup", "/app/bin/worker.php", "--retention-dry-run"))
                exit $script:LastDockerExitCode
            }
        }
    }

    "restore" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        $hasWipe = $false
        $yes = $false
        $fwd = New-Object System.Collections.Generic.List[string]
        $i = 0
        while ($i -lt $rest.Count) {
            $arg = $rest[$i]
            if ($arg -in @("--yes", "-Yes", "-y")) {
                $yes = $true; $i++
            } elseif ($arg -in @("--wipe", "-Wipe")) {
                $hasWipe = $true; $fwd.Add("--wipe"); $i++
            } elseif ($arg -eq "-From") {
                if ($i + 1 -ge $rest.Count) { Fail-Cli "Missing archive path after -From" }
                $fwd.Add("--from=$($rest[$i + 1])"); $i += 2
            } elseif ($arg -eq "-DryRun") {
                $fwd.Add("--dry-run"); $i++
            } else {
                $fwd.Add($arg); $i++
            }
        }
        if ($hasWipe -and -not $yes) {
            if ([Environment]::UserInteractive -and -not [Console]::IsInputRedirected) {
                $ans = Read-Host "DESTRUCTIVE RESTORE (--wipe) will overwrite database tables and storage files. Type RESTORE to confirm"
                if ($ans -ne "RESTORE") { Fail-Cli "Restore cancelled." }
            } else {
                Fail-Cli "Refusing destructive restore (--wipe) without --yes/-Yes confirmation."
            }
        }
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("run", "--rm", "-T", "app", "cli", "/app/bin/restore.php") + $fwd.ToArray())
        exit $script:LastDockerExitCode
    }

    "owner" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        if ($rest.Count -lt 1 -or [string]::IsNullOrWhiteSpace($rest[0])) {
            Fail-Cli "Usage: lunvex-mail owner <username>"
        }
        $username = $rest[0]
        $execArgs = if ([Console]::IsInputRedirected) {
            @("exec", "-T", "app", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli", "/app/bin/owner.php", "--username=$username")
        } else {
            @("exec", "app", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli", "/app/bin/owner.php", "--username=$username")
        }
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + $execArgs)
        exit $script:LastDockerExitCode
    }

    "doctor" {
        Invoke-Doctor -DockerExe $DockerExe
        exit $script:LastDoctorExitCode
    }

    "update" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        $newTag = ""
        $newLock = ""
        $localOnly = $false
        $i = 0
        while ($i -lt $rest.Count) {
            $arg = $rest[$i]
            if ($arg -in @("--tag", "-Tag")) {
                if ($i + 1 -ge $rest.Count) { Fail-Cli "Missing tag after $arg" }
                $newTag = $rest[$i + 1]; $i += 2
            } elseif ($arg -like "--tag=*") {
                $newTag = $arg.Substring("--tag=".Length); $i++
            } elseif ($arg -in @("--lockfile", "-Lockfile")) {
                if ($i + 1 -ge $rest.Count) { Fail-Cli "Missing file after $arg" }
                $newLock = $rest[$i + 1]; $i += 2
            } elseif ($arg -in @("--local-images", "-LocalImages")) {
                $localOnly = $true; $i++
            } else {
                Fail-Cli "Unknown update option: $arg"
            }
        }
        if (-not [string]::IsNullOrWhiteSpace($newLock) -and -not (Test-Path -LiteralPath $newLock)) {
            Fail-Cli "Lockfile not found: $newLock"
        }

        $curTag = Read-EnvVar "LUNVEX_IMAGE_TAG" $Version
        $ts = (Get-Date).ToUniversalTime().ToString("yyyyMMddTHHmmssZ")
        $dumpDir = Join-Path $StackDir "pre-update-dumps"
        New-Item -ItemType Directory -Path $dumpDir -Force | Out-Null
        $dumpFile = Join-Path $dumpDir "db-pre-update-$curTag-$ts.sql.gz"
        $dbName = Read-EnvVar "DB_NAME" "lunvex_mail"
        $rootPwFile = Join-Path $StackDir "secrets\db_root_password"
        if (-not (Test-Path -LiteralPath $rootPwFile)) { Fail-Cli "Missing root secret: $rootPwFile" }
        $rootPw = [System.IO.File]::ReadAllText($rootPwFile).Trim()

        Write-Info "Running verified full application backup before update..."
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("exec", "-T", "backup-worker", "/usr/local/bin/lunvex-app-entrypoint.sh", "cli-backup", "/app/bin/worker.php", "--run-now", "--mode=full"))
        if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Pre-update application backup failed (exit code $($script:LastDockerExitCode)); aborting update." }

        Write-Info "Saving rollback state (tag=$curTag) and taking pre-update MariaDB snapshot..."
        $lockPath = Join-Path $StackDir "compose.release-lock.yml"
        $rollbackLock = Join-Path $StackDir ".rollback-lock.yml"
        if (Test-Path -LiteralPath $lockPath) {
            Copy-Item -LiteralPath $lockPath -Destination $rollbackLock -Force
        } else {
            Remove-Item -LiteralPath $rollbackLock -Force -ErrorAction SilentlyContinue
        }
        Write-Utf8NoBomLf -Path (Join-Path $StackDir ".rollback-state") -Content "PREV_TAG=$curTag`nTIMESTAMP=$ts`nDUMP_FILE=$dumpFile`n"

        $dbCidRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("ps", "-q", "db"))
        if ($dbCidRes.ExitCode -ne 0 -or $dbCidRes.Output.Count -eq 0) { Fail-Cli "MariaDB container is not running; aborting update." }
        $dbCid = $dbCidRes.Output[0].Trim()
        $tmpInContainer = "/tmp/lunvex-pre-update-$ts.sql.gz"
        $escapedRootPw = $rootPw.Replace("'", "'""'""'")
        $dumpCmd = "MYSQL_PWD='$escapedRootPw' mariadb-dump -uroot --single-transaction --routines --triggers '$dbName' | gzip -c > '$tmpInContainer'"
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("exec", $dbCid, "sh", "-c", $dumpCmd)
        if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Pre-update MariaDB snapshot failed (exit code $($script:LastDockerExitCode))." }
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("cp", "${dbCid}:${tmpInContainer}", $dumpFile)
        $cpCode = $script:LastDockerExitCode
        $null = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("exec", $dbCid, "rm", "-f", $tmpInContainer)
        if ($cpCode -ne 0 -or -not (Test-Path -LiteralPath $dumpFile) -or ((Get-Item -LiteralPath $dumpFile).Length -eq 0)) {
            Fail-Cli "Failed exporting pre-update MariaDB snapshot to '$dumpFile'."
        }
        Write-Info "Database snapshot written: $dumpFile"

        if (-not [string]::IsNullOrWhiteSpace($newTag)) {
            if ($newTag -notmatch '^[A-Za-z0-9._-]+$') { Fail-Cli "Invalid image tag format: $newTag" }
            Set-EnvVar -Key "LUNVEX_IMAGE_TAG" -Value $newTag
        }

        if (-not [string]::IsNullOrWhiteSpace($newLock)) {
            Copy-Item -LiteralPath $newLock -Destination $lockPath -Force
        } elseif (-not [string]::IsNullOrWhiteSpace($newTag) -and ($newTag -ne $curTag) -and (Test-Path -LiteralPath $lockPath)) {
            $refTag = "v$($newTag -replace '^v', '')"
            $tmpLock = "$lockPath.tmp"
            $fetchedLock = $false
            if (-not $localOnly) {
                try {
                    Invoke-WebRequest -UseBasicParsing -Uri "https://github.com/$GitHubRepo/releases/download/$refTag/compose.release-lock.yml" -OutFile $tmpLock
                    if ((Test-Path -LiteralPath $tmpLock) -and ([System.IO.File]::ReadAllText($tmpLock) -match 'services:')) {
                        Move-Item -LiteralPath $tmpLock -Destination $lockPath -Force
                        Write-Info "Updated compose.release-lock.yml from release $refTag."
                        $fetchedLock = $true
                    }
                } catch {}
            }
            if (-not $fetchedLock) {
                Remove-Item -LiteralPath $tmpLock -Force -ErrorAction SilentlyContinue
                Remove-Item -LiteralPath $lockPath -Force -ErrorAction SilentlyContinue
                Write-Info "Removed previous tag digest lockfile so target tag '$newTag' takes effect."
            }
        }

        $newBase = Get-ComposeBaseArgs
        if (-not $localOnly) {
            Write-Info "Pulling container images..."
            Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($newBase + @("pull"))
            if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Image pull failed (exit code $($script:LastDockerExitCode))." }
        }

        Write-Info "Running isolated database migrations..."
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($newBase + @("run", "--rm", "-T", "migrate"))
        if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Database migration failed (exit code $($script:LastDockerExitCode))." }

        Write-Info "Restarting stack services..."
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($newBase + @("up", "-d", "--remove-orphans"))
        if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Failed restarting stack services (exit code $($script:LastDockerExitCode))." }

        if (-not (Wait-ForHealthy -DockerExe $DockerExe -PinnedContext $ctx -ComposeBase $newBase)) {
            Fail-Cli "Updated services did not become healthy in time."
        }
        $appUrl = Read-EnvVar "APP_URL" "http://127.0.0.1:18088"
        if (-not (Wait-ForHostHttp -AppUrl $appUrl)) {
            Fail-Cli "Updated web UI did not respond cleanly on $appUrl."
        }
        Write-Info "Update completed cleanly. Running doctor..."
        Invoke-Doctor -DockerExe $DockerExe
        exit $script:LastDoctorExitCode
    }

    "rollback" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $rollbackState = Join-Path $StackDir ".rollback-state"
        if (-not (Test-Path -LiteralPath $rollbackState)) {
            Fail-Cli "No previous update rollback state found in $rollbackState."
        }

        $restoreDb = $false
        $yes = $false
        $localOnly = $false
        foreach ($arg in $rest) {
            if ($arg -in @("--restore-db", "-RestoreDb")) { $restoreDb = $true }
            elseif ($arg -in @("--yes", "-Yes", "-y")) { $yes = $true }
            elseif ($arg -in @("--local-images", "-LocalImages")) { $localOnly = $true }
            else { Fail-Cli "Unknown rollback option: $arg" }
        }

        $stateMap = Read-EnvMap -EnvPath $rollbackState
        $prevTag = $stateMap["PREV_TAG"]
        $dumpFile = $stateMap["DUMP_FILE"]
        if ([string]::IsNullOrWhiteSpace($prevTag)) { Fail-Cli "Rollback state missing PREV_TAG." }

        Write-Info "Rolling back LUNVEX_IMAGE_TAG to $prevTag..."
        Write-Host "[lunvex-mail] WARNING: Forward DB schema migrations are NOT automatically downgraded. If the target version requires an earlier schema, pass -RestoreDb (or run 'lunvex-mail restore --wipe'); any data written after the update would be lost." -ForegroundColor Yellow

        Set-EnvVar -Key "LUNVEX_IMAGE_TAG" -Value $prevTag
        $lockPath = Join-Path $StackDir "compose.release-lock.yml"
        $rollbackLock = Join-Path $StackDir ".rollback-lock.yml"
        if (Test-Path -LiteralPath $rollbackLock) {
            Copy-Item -LiteralPath $rollbackLock -Destination $lockPath -Force
        } else {
            Remove-Item -LiteralPath $lockPath -Force -ErrorAction SilentlyContinue
        }

        $newBase = Get-ComposeBaseArgs
        if ($restoreDb) {
            if ([string]::IsNullOrWhiteSpace($dumpFile) -or -not (Test-Path -LiteralPath $dumpFile)) {
                Fail-Cli "Pre-update dump file not found: $dumpFile"
            }
            if (-not $yes) {
                if ([Environment]::UserInteractive -and -not [Console]::IsInputRedirected) {
                    $ans = Read-Host "Restoring '$dumpFile' overwrites database changes made after update. Type RESTORE to confirm"
                    if ($ans -ne "RESTORE") { Fail-Cli "Rollback DB restore cancelled." }
                } else {
                    Fail-Cli "Refusing -RestoreDb without -Yes/--yes confirmation."
                }
            }
            $dbCidRes = Invoke-DockerRaw -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($newBase + @("ps", "-q", "db"))
            if ($dbCidRes.ExitCode -ne 0 -or $dbCidRes.Output.Count -eq 0) { Fail-Cli "MariaDB container is not running." }
            $dbCid = $dbCidRes.Output[0].Trim()
            $dbName = Read-EnvVar "DB_NAME" "lunvex_mail"
            $rootPw = [System.IO.File]::ReadAllText((Join-Path $StackDir "secrets\db_root_password")).Trim()
            $escapedRootPw = $rootPw.Replace("'", "'""'""'")
            $tmpIn = "/tmp/lunvex-restore-pre.sql.gz"
            Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("cp", $dumpFile, "${dbCid}:${tmpIn}")
            if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Failed copying dump file into db container." }
            Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments @("exec", $dbCid, "sh", "-c", "gzip -dc '$tmpIn' | MYSQL_PWD='$escapedRootPw' mariadb -uroot '$dbName'; rc=`$?; rm -f '$tmpIn'; exit `$rc")
            if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Failed restoring pre-update database snapshot (exit code $($script:LastDockerExitCode))." }
            Write-Info "Pre-update database snapshot restored from $dumpFile."
        }

        if (-not $localOnly) {
            Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($newBase + @("pull"))
            if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Failed pulling rollback images (exit code $($script:LastDockerExitCode))." }
        }
        Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($newBase + @("up", "-d", "--remove-orphans"))
        if ($script:LastDockerExitCode -ne 0) { Fail-Cli "Failed restarting rolled-back services (exit code $($script:LastDockerExitCode))." }

        if (-not (Wait-ForHealthy -DockerExe $DockerExe -PinnedContext $ctx -ComposeBase $newBase)) {
            Fail-Cli "Rolled-back services did not become healthy in time."
        }
        Invoke-Doctor -DockerExe $DockerExe
        exit $script:LastDoctorExitCode
    }

    "uninstall" {
        $ctx = Get-StackContext -DockerExe $DockerExe
        $base = Get-ComposeBaseArgs
        $purge = $false
        $yes = $false
        foreach ($arg in $rest) {
            if ($arg -in @("--purge", "-Purge")) { $purge = $true }
            elseif ($arg -in @("--yes", "-Yes", "-y")) { $yes = $true }
            else { Fail-Cli "Unknown uninstall option: $arg" }
        }

        if ($purge) {
            if (-not $yes) {
                if ([Environment]::UserInteractive -and -not [Console]::IsInputRedirected) {
                    $ans = Read-Host "PERMANENTLY DELETE Lunvex Mail demo containers, database, emails, backups, and '$StackDir'? Type DELETE to confirm"
                    if ($ans -ne "DELETE") { Fail-Cli "Purge cancelled." }
                } else {
                    Fail-Cli "Refusing purge without -Yes/--yes confirmation."
                }
            }
            Write-Info "Purging Lunvex Mail stack and volumes in '$StackDir'..."
            Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("down", "-v", "--remove-orphans"))
            if ($script:LastDockerExitCode -ne 0) { Fail-Cli "docker compose down -v failed (exit code $($script:LastDockerExitCode))." }
            Remove-Item -LiteralPath $StackDir -Recurse -Force -ErrorAction SilentlyContinue
            $localRoot = if (-not [string]::IsNullOrWhiteSpace($env:LOCALAPPDATA)) { $env:LOCALAPPDATA } else { Join-Path $env:USERPROFILE "AppData\Local" }
            $pointer = Join-Path $localRoot "LunvexMail\stack-path"
            if ((Test-Path -LiteralPath $pointer) -and ([System.IO.File]::ReadAllText($pointer).Trim() -eq $StackDir)) {
                Remove-Item -LiteralPath $pointer -Force -ErrorAction SilentlyContinue
            }
            Write-Info "Stack purged cleanly."
            exit 0
        } else {
            Write-Info "Stopping Lunvex Mail containers and removing compose networks (data volumes & secrets preserved)..."
            Invoke-DockerPassthrough -DockerExe $DockerExe -PinnedContext $ctx -Arguments ($base + @("down", "--remove-orphans"))
            if ($script:LastDockerExitCode -ne 0) { Fail-Cli "docker compose down failed (exit code $($script:LastDockerExitCode))." }
            Write-Info "Data preserved cleanly in '$StackDir' and named Docker volumes."
            Write-Info "To permanently delete all demo data later, run: lunvex-mail uninstall -Purge"
            exit 0
        }
    }

    default {
        Fail-Cli "Unknown command '$subCmd'. Run 'lunvex-mail --help'."
    }
}
