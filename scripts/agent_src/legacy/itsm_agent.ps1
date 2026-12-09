<#
================================================================================
  PC INVENTORY - WINDOWS AGENT  (itsm_agent.ps1)
================================================================================
  ANO ITO : Isang maliit na PowerShell agent na pinapatakbo sa bawat Windows PC.
            Kinokolekta nito ang hostname, naka-login na user, IP, MAC, OS at
            specs, tapos ipapadala sa Koppel ITSM (ITSM/pcinv_agent.php) gamit
            ang enrollment token mula sa Settings > PC Inventory.

  GAMIT   : Manu-mano / pagsubok:
              powershell -ExecutionPolicy Bypass -File itsm_agent.ps1 `
                  -Server "http://itsm.koppel.local" -Token "<token>" -Report

            I-install bilang scheduled task (logon + kada oras):
              powershell -ExecutionPolicy Bypass -File itsm_agent.ps1 `
                  -Server "http://itsm.koppel.local" -Token "<token>" -Install

            Tanggalin ang scheduled task:
              powershell -ExecutionPolicy Bypass -File itsm_agent.ps1 -Uninstall

            Deploy sa buong network: ilagay ang -Server at -Token sa loob ng
            DEFAULT CONFIG sa ibaba, tapos i-push via GPO (tingnan ang README.md).

  DATA    : POST JSON -> ITSM/pcinv_agent.php   (header X-ITSM-Token: <token>)
  OUTPUT  : Exit 0 kung OK; nagsusulat ng log sa %ProgramData%\KoppelITSM\agent.log
================================================================================
#>

[CmdletBinding()]
param(
    [string] $Server,                 # hal. http://itsm.koppel.local  (walang trailing slash)
    [string] $Token,                  # enrollment token mula sa Settings > PC Inventory
    [string] $Path    = "/ITSM/pcinv_agent.php",
    [switch] $Report,                 # kolekta at ipadala kaagad (default kung walang switch)
    [switch] $Install,                # gumawa ng scheduled task
    [switch] $Uninstall,              # tanggalin ang scheduled task
    [int]    $IntervalMinutes = 60,   # dalas ng scheduled task
    [switch] $Insecure                # payagan ang self-signed HTTPS cert
)

# ---------------------------------------------------------------- CONFIG
$AgentVersion = "1.1"
$TaskName     = "KoppelITSM-PCMonitor"
$LogDir       = Join-Path $env:ProgramData "KoppelITSM"
$LogFile      = Join-Path $LogDir "agent.log"
$ConfigFile   = Join-Path $LogDir "agent.config.json"

# Kunin ang Server/Token mula sa config file (isinulat ng Setup wizard) kung
# hindi ipinasa sa command line. Kaya ang scheduled task ay "-Report" lang.
if ((-not $Server -or -not $Token) -and (Test-Path $ConfigFile)) {
    try {
        $cfg = Get-Content $ConfigFile -Raw -ErrorAction Stop | ConvertFrom-Json
        if (-not $Server -and $cfg.server) { $Server = [string]$cfg.server }
        if (-not $Token  -and $cfg.token)  { $Token  = [string]$cfg.token }
        if (-not $PSBoundParameters.ContainsKey('Path')     -and $cfg.path)     { $Path = [string]$cfg.path }
        if (-not $PSBoundParameters.ContainsKey('IntervalMinutes') -and $cfg.interval) { $IntervalMinutes = [int]$cfg.interval }
        if ($cfg.insecure -eq $true) { $Insecure = $true }
    } catch { }
}
if (-not $Server) { $Server = "" }
if (-not $Token)  { $Token  = "" }

# ----------------------------------------------------------------------- LOGGING
function Write-Log([string] $msg) {
    try {
        if (-not (Test-Path $LogDir)) { New-Item -ItemType Directory -Path $LogDir -Force | Out-Null }
        $line = "{0}  {1}" -f (Get-Date -Format "yyyy-MM-dd HH:mm:ss"), $msg
        Add-Content -Path $LogFile -Value $line -ErrorAction SilentlyContinue
        Write-Verbose $line
    } catch { }
}

# -------------------------------------------------------------- INSTALL / REMOVE
function Install-Task {
    if (-not $Server -or -not $Token) {
        Write-Error "Kailangan ng -Server at -Token (o agent.config.json) bago mag-install."
        exit 2
    }
    # Tatakbo mula sa kasalukuyang lokasyon (inilagay na ng Setup wizard sa Program Files).
    $dest = $PSCommandPath

    $ps  = (Get-Command powershell.exe).Source
    # Walang token sa command line: binabasa ng script ang agent.config.json.
    $arg = "-ExecutionPolicy Bypass -NoProfile -WindowStyle Hidden -File `"$dest`" -Report"

    $action   = New-ScheduledTaskAction -Execute $ps -Argument $arg
    # Boot: tumatakbo tuwing ino-on ang PC, kahit walang naka-login pa.
    $tBoot    = New-ScheduledTaskTrigger -AtStartup
    $tLogon   = New-ScheduledTaskTrigger -AtLogOn
    $tRepeat  = New-ScheduledTaskTrigger -Once -At (Get-Date).Date `
                    -RepetitionInterval (New-TimeSpan -Minutes $IntervalMinutes) `
                    -RepetitionDuration ([TimeSpan]::MaxValue)
    # SYSTEM account: tumatakbo sa background kahit walang naka-login; nakukuha pa rin ang console user.
    $principal = New-ScheduledTaskPrincipal -UserId "SYSTEM" -LogonType ServiceAccount -RunLevel Highest
    $settings  = New-ScheduledTaskSettingsSet -StartWhenAvailable -DontStopOnIdleEnd `
                    -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
                    -ExecutionTimeLimit (New-TimeSpan -Minutes 5)

    # Koppel info sa Task Scheduler (Author / Description)
    $task = New-ScheduledTask -Action $action -Trigger @($tBoot, $tLogon, $tRepeat) -Principal $principal `
                -Settings $settings -Description "Koppel PC Monitor - official PC monitoring agent of IT Koppel Inc. (developer: Reynier Apurillo). Reports this PC's inventory to Koppel ITSM."
    $task.Author = 'IT Koppel Inc.'
    Register-ScheduledTask -TaskName $TaskName -InputObject $task -Force | Out-Null
    Write-Log "Na-install ang scheduled task '$TaskName' (boot + logon + kada $IntervalMinutes min)."
    Write-Output "Installed scheduled task '$TaskName'."
}

function Uninstall-Task {
    try {
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction Stop
        Write-Log "Natanggal ang scheduled task '$TaskName'."
        Write-Output "Removed scheduled task '$TaskName'."
    } catch {
        Write-Output "Walang scheduled task na '$TaskName'."
    }
}

# ------------------------------------------------------------------ KOLEKTA DATA
function Get-Inventory {
    $cs  = Get-CimInstance Win32_ComputerSystem      -ErrorAction SilentlyContinue
    $os  = Get-CimInstance Win32_OperatingSystem     -ErrorAction SilentlyContinue
    $bio = Get-CimInstance Win32_BIOS                 -ErrorAction SilentlyContinue
    $cpu = Get-CimInstance Win32_Processor            -ErrorAction SilentlyContinue | Select-Object -First 1
    $enc = Get-CimInstance Win32_SystemEnclosure      -ErrorAction SilentlyContinue | Select-Object -First 1

    # --- Aktibong network adapter (may IPv4 gateway = ang talagang ginagamit) ---
    $ipc = $null
    try {
        $ipc = Get-NetIPConfiguration -ErrorAction Stop |
               Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' } |
               Select-Object -First 1
    } catch { }

    $mac = ""; $ip = ""
    if ($ipc) {
        $mac = $ipc.NetAdapter.MacAddress
        $ip  = ($ipc.IPv4Address | Select-Object -First 1).IPAddress
    } else {
        # Fallback para sa lumang Windows (walang Get-NetIPConfiguration)
        $nic = Get-CimInstance Win32_NetworkAdapterConfiguration -ErrorAction SilentlyContinue |
               Where-Object { $_.IPEnabled -and $_.DefaultIPGateway } | Select-Object -First 1
        if ($nic) {
            $mac = $nic.MACAddress
            $ip  = ($nic.IPAddress | Where-Object { $_ -match '^\d+\.\d+\.\d+\.\d+$' } | Select-Object -First 1)
        }
    }

    # --- Naka-login na user (console session) ---
    $user = ""; $domain = ""
    if ($cs -and $cs.UserName) {
        $parts  = $cs.UserName -split '\\', 2
        if ($parts.Count -eq 2) { $domain = $parts[0]; $user = $parts[1] }
        else                    { $user   = $cs.UserName }
    }
    if (-not $domain -and $cs) { $domain = $cs.Domain }

    # --- PC ba o laptop? (chassis type) ---
    $laptopChassis = 8,9,10,11,12,14,18,21,30,31,32   # portable/laptop/notebook/tablet
    $dtype = "pc"
    if ($enc -and $enc.ChassisTypes) {
        foreach ($c in $enc.ChassisTypes) { if ($laptopChassis -contains [int]$c) { $dtype = "laptop"; break } }
    }
    if ($os -and $os.ProductType -eq 3) { $dtype = "server" }   # 1=workstation 2=DC 3=server

    # --- Disk (total ng lahat ng fixed drive) ---
    $disk = ""
    try {
        $tot = (Get-CimInstance Win32_DiskDrive -ErrorAction Stop |
                Measure-Object -Property Size -Sum).Sum
        if ($tot) { $disk = "{0} GB" -f [math]::Round($tot / 1GB) }
    } catch { }

    $ram = ""
    if ($cs -and $cs.TotalPhysicalMemory) { $ram = "{0} GB" -f [math]::Round($cs.TotalPhysicalMemory / 1GB) }

    [ordered]@{
        hostname     = $env:COMPUTERNAME
        mac          = $mac
        ip           = $ip
        os           = if ($os) { ($os.Caption -replace '^Microsoft ', '').Trim() + " " + $os.Version } else { "" }
        user         = $user
        domain       = $domain
        cpu          = if ($cpu) { $cpu.Name.Trim() } else { "" }
        ram          = $ram
        disk         = $disk
        serial       = if ($bio) { $bio.SerialNumber } else { "" }
        model        = if ($cs)  { $cs.Model }        else { "" }
        manufacturer = if ($cs)  { $cs.Manufacturer } else { "" }
        dtype        = $dtype
        agent_ver    = $AgentVersion
    }
}

# ------------------------------------------------------------------- IPADALA
function Send-Report {
    if (-not $Server -or -not $Token) {
        Write-Error "Kailangan ng -Server at -Token (o ilagay sa DEFAULT CONFIG)."
        exit 2
    }
    $url  = ($Server.TrimEnd('/')) + $Path
    $data = Get-Inventory
    $json = $data | ConvertTo-Json -Compress

    Write-Log ("Report: {0} / {1} / {2} / user={3}" -f $data.hostname, $data.ip, $data.mac, $data.user)

    # Self-signed cert support (para sa internal HTTPS)
    if ($Insecure) {
        try { [System.Net.ServicePointManager]::ServerCertificateValidationCallback = { $true } } catch { }
    }
    try { [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.SecurityProtocolType]::Tls12 } catch { }

    try {
        $resp = Invoke-RestMethod -Uri $url -Method Post -Body $json `
                    -ContentType "application/json" `
                    -Headers @{ "X-ITSM-Token" = $Token } `
                    -TimeoutSec 30 -ErrorAction Stop
        if ($resp.ok) {
            Write-Log ("OK (pc_id={0})" -f $resp.id)
            Write-Output ("OK - pc_id {0}" -f $resp.id)
            exit 0
        } else {
            Write-Log ("Server tumanggi: {0}" -f $resp.msg)
            Write-Output ("Server rejected: {0}" -f $resp.msg)
            exit 1
        }
    } catch {
        Write-Log ("Nabigo ang pagpapadala: {0}" -f $_.Exception.Message)
        Write-Output ("Failed: {0}" -f $_.Exception.Message)
        exit 1
    }
}

# --------------------------------------------------------------------- ROUTER
if     ($Install)   { Install-Task }
elseif ($Uninstall) { Uninstall-Task }
else                { Send-Report }    # default = -Report
