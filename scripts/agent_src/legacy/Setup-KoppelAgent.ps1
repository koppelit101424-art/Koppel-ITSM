<#
================================================================================
  KOPPEL PC MONITOR - SETUP  (Setup-KoppelAgent.ps1)
================================================================================
  ANO ITO : Opisyal na installer ng Koppel PC Monitor agent. Naka-bake na ang
            server (Production / Staging) at ang logo - TOKEN LANG ang i-input.
            Pagka-Install: tumatakbo sa background (SYSTEM), nag-sstart tuwing
            ino-on ang PC, walang window, at nagpapadala agad ng unang ulat.

  GAMIT   : .exe  -> i-double click ang KoppelPCMonitor-Setup.exe
            .ps1  -> i-right click "Install Koppel Agent.bat" > Run as admin
                     (o: powershell -ExecutionPolicy Bypass -File Setup-KoppelAgent.ps1)
            Tanggalin: Apps & features > Koppel PC Monitor > Uninstall
                     (o: KoppelPCMonitor-Setup.exe -Uninstall [-Quiet])

  TANDA   : Hindi kumukuha ng password. Ang local admin para sa RDP ay nasa ITSM
            credential vault (naka-encrypt), hiwalay dito.
================================================================================
#>
[CmdletBinding()]
param(
    [switch] $Uninstall,     # tanggalin nang walang wizard (galing Apps & features)
    [switch] $Quiet          # walang tanong / mensahe
)

# ------------------------------------------------------------ app info (Koppel)
$AppName      = 'Koppel PC Monitor'
$AppPublisher = 'IT Koppel Inc.'
$AppDeveloper = 'Reynier Apurillo'
$AppVersion   = '1.1.0'
$UninstKey    = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\KoppelPCMonitor'

# ------------------------------------------------- naka-bake na mga server URL
$Servers = [ordered]@{
    'Production  -  https://115.88.1.63/Koppel-ITSM'         = 'https://115.88.1.63/Koppel-ITSM'
    'Staging     -  https://115.88.1.63/Koppel-ITSM-staging' = 'https://115.88.1.63/Koppel-ITSM-staging'
    'Custom (ilagay sa ibaba)...'                            = ''
}
$DefaultInsecure = $true          # IP-based HTTPS = kadalasang self-signed
$AgentPath_Url   = '/ITSM/pcinv_agent.php'

# -------------------------- naka-embed na assets (pinupunan ng Build-Exe.ps1) --
$EmbeddedLogoB64  = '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'
$EmbeddedAgentB64 = '__AGENT_B64__'      # blangko sa folder/.ps1 mode; may laman sa .exe

# ------------------------------------------------------- admin check / assemblies
$ErrorActionPreference = 'Stop'
$me = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
$isAdmin = $me.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)

Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
[System.Windows.Forms.Application]::EnableVisualStyles()

if (-not $isAdmin) {
    [System.Windows.Forms.MessageBox]::Show(
        "Patakbuhin bilang Administrator.`n`n(.exe: right-click > Run as administrator)",
        "Koppel PC Monitor", 'OK', 'Warning') | Out-Null
    exit 1
}

# ------------------------------------------------------------------------- paths
# Galing ba sa KoppelPCMonitor-Setup.exe? Ipinapasa ng launcher ang sariling path
# sa KOPPEL_SETUP_EXE (ang wizard ay tumatakbo sa hiwalay na powershell.exe).
$LauncherExe = [string]$env:KOPPEL_SETUP_EXE
$IsExe = [bool]($LauncherExe -and (Test-Path -LiteralPath $LauncherExe))
$Self  = if ($IsExe) { $LauncherExe } else { $PSCommandPath }
$Src   = if ($IsExe) { Split-Path $LauncherExe -Parent } elseif ($PSScriptRoot) { $PSScriptRoot } else { (Get-Location).Path }

$AppDir   = Join-Path $env:ProgramFiles 'Koppel PC Monitor'
$DataDir  = Join-Path $env:ProgramData  'KoppelITSM'
$Agent    = Join-Path $AppDir  'itsm_agent.ps1'
$IcoPath  = Join-Path $AppDir  'Koppel.ico'
$Config   = Join-Path $DataDir 'agent.config.json'
$SrcAgent = Join-Path $Src 'itsm_agent.ps1'
$SrcIco   = Join-Path $Src 'Koppel.ico'
$TaskName = 'KoppelITSM-PCMonitor'
$PsExe    = (Get-Command powershell.exe).Source
$SetupName = if ($IsExe) { 'KoppelPCMonitor-Setup.exe' } else { 'Setup-KoppelAgent.ps1' }
$AppSetup  = Join-Path $AppDir $SetupName      # kopya ng installer sa Program Files
$Shortcut  = Join-Path $env:ProgramData 'Microsoft\Windows\Start Menu\Programs\Koppel PC Monitor.lnk'

function Test-SamePath([string] $a, [string] $b) {
    try { return [IO.Path]::GetFullPath($a).TrimEnd('\') -ieq [IO.Path]::GetFullPath($b).TrimEnd('\') } catch { return $false }
}

# Ihanda ang laman ng agent script (embedded o file)
function Get-AgentText {
    if ($EmbeddedAgentB64 -and $EmbeddedAgentB64 -ne '__AGENT_B64__') {
        return [System.Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($EmbeddedAgentB64))
    }
    if (Test-Path $SrcAgent) { return (Get-Content $SrcAgent -Raw) }
    throw 'Hindi makita ang itsm_agent.ps1 (at walang embedded). Ilagay ito sa tabi ng setup.'
}

# ------------------------------------------------------------------ helper: run
function Invoke-Agent([string] $AgentFile, [string[]] $agentArgs) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName  = $PsExe
    $psi.Arguments = (@('-NoProfile','-ExecutionPolicy','Bypass','-File',("`"$AgentFile`"")) + $agentArgs) -join ' '
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError  = $true
    $psi.CreateNoWindow = $true
    $p = [System.Diagnostics.Process]::Start($psi)
    $o = $p.StandardOutput.ReadToEnd(); $e = $p.StandardError.ReadToEnd()
    $p.WaitForExit()
    [pscustomobject]@{ Code = $p.ExitCode; Out = ($o + $e).Trim() }
}

# ------------------------------------------------ Apps & features (Koppel info)
# Para makilala ng Windows bilang naka-install na app: pangalan, publisher,
# developer, version, logo at Uninstall button sa Settings > Apps.
function Register-KoppelApp([string] $server) {
    New-Item -Path $UninstKey -Force | Out-Null
    $icon = if ($IsExe) { "`"$AppSetup`",0" } elseif (Test-Path $IcoPath) { $IcoPath } else { '' }
    $unin = if ($IsExe) { "`"$AppSetup`" -Uninstall" }
            else { "`"$PsExe`" -NoProfile -ExecutionPolicy Bypass -File `"$AppSetup`" -Uninstall" }
    $kb = [int](((Get-ChildItem $AppDir -Recurse -File -ErrorAction SilentlyContinue | Measure-Object Length -Sum).Sum) / 1KB)
    $str = [ordered]@{
        DisplayName          = $AppName
        DisplayVersion       = $AppVersion
        Publisher            = $AppPublisher
        Contact              = "$AppDeveloper ($AppPublisher)"
        Comments             = "Official PC monitoring agent of $AppPublisher. Developer: $AppDeveloper"
        DisplayIcon          = $icon
        InstallLocation      = $AppDir
        URLInfoAbout         = $server
        HelpLink             = $server
        UninstallString      = $unin
        QuietUninstallString = "$unin -Quiet"
        InstallDate          = (Get-Date -Format 'yyyyMMdd')
    }
    foreach ($k in $str.Keys) { New-ItemProperty -Path $UninstKey -Name $k -Value ([string]$str[$k]) -PropertyType String -Force | Out-Null }
    foreach ($k in 'NoModify', 'NoRepair') { New-ItemProperty -Path $UninstKey -Name $k -Value 1 -PropertyType DWord -Force | Out-Null }
    New-ItemProperty -Path $UninstKey -Name EstimatedSize -Value $kb -PropertyType DWord -Force | Out-Null
}

# ---------------------------------------------------------- buong pagtanggal
function Remove-KoppelApp {
    if (Test-Path $Agent) { Invoke-Agent $Agent @('-Uninstall') | Out-Null }
    try { Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction SilentlyContinue } catch {}
    Remove-Item $Config    -Force -ErrorAction SilentlyContinue
    Remove-Item $Shortcut  -Force -ErrorAction SilentlyContinue
    Remove-Item $UninstKey -Recurse -Force -ErrorAction SilentlyContinue
    # Kapag ang tumatakbong installer ay nasa Program Files mismo (galing Apps &
    # features), hindi ito mabubura habang bukas: burahin ilang segundo pagkasara.
    $inside = $Self -and ([IO.Path]::GetFullPath($Self)).StartsWith([IO.Path]::GetFullPath($AppDir), [StringComparison]::OrdinalIgnoreCase)
    if ($inside) {
        Start-Process -FilePath "$env:SystemRoot\System32\cmd.exe" -WindowStyle Hidden `
            -ArgumentList "/c ping -n 6 127.0.0.1 >nul & rmdir /s /q `"$AppDir`""
    } else {
        Remove-Item $AppDir -Recurse -Force -ErrorAction SilentlyContinue
    }
}

# ------------------------------------------------- -Uninstall (walang wizard)
if ($Uninstall) {
    if (-not $Quiet) {
        $ans = [System.Windows.Forms.MessageBox]::Show("Tanggalin ang $AppName sa PC na ito?", $AppName, 'YesNo', 'Question')
        if ($ans -ne 'Yes') { exit 1 }
    }
    try { Remove-KoppelApp } catch {}
    if (-not $Quiet) { [System.Windows.Forms.MessageBox]::Show("Natanggal na ang $AppName.", $AppName, 'OK', 'Information') | Out-Null }
    exit 0
}

# ============================================================================ UI
$form = New-Object System.Windows.Forms.Form
$form.Text = "$AppName $AppVersion - Setup  |  $AppPublisher"
$form.Size = New-Object System.Drawing.Size(500, 450)
$form.StartPosition = 'CenterScreen'
$form.FormBorderStyle = 'FixedDialog'
$form.MaximizeBox = $false
$form.BackColor = [System.Drawing.Color]::White
try {
    if ($EmbeddedLogoB64 -and $EmbeddedLogoB64 -ne '__LOGO_B64__') {
        $ms = New-Object System.IO.MemoryStream(,[Convert]::FromBase64String($EmbeddedLogoB64))
        $ico = [System.Drawing.Icon]::FromHandle(([System.Drawing.Bitmap]::new($ms)).GetHicon())
        $form.Icon = $ico
    } elseif (Test-Path $SrcIco) { $form.Icon = New-Object System.Drawing.Icon($SrcIco) }
} catch {}

# --- logo banner (embedded) ---
$logo = New-Object System.Windows.Forms.PictureBox
$logo.SizeMode = 'Zoom'
$logo.Size = New-Object System.Drawing.Size(230, 70)
$logo.Location = New-Object System.Drawing.Point(20, 16)
try {
    if ($EmbeddedLogoB64 -and $EmbeddedLogoB64 -ne '__LOGO_B64__') {
        $ms2 = New-Object System.IO.MemoryStream(,[Convert]::FromBase64String($EmbeddedLogoB64))
        $logo.Image = [System.Drawing.Image]::FromStream($ms2)
    } elseif (Test-Path (Join-Path $Src 'Koppel.png')) {
        $logo.Image = [System.Drawing.Image]::FromFile((Join-Path $Src 'Koppel.png'))
    }
} catch {}
$form.Controls.Add($logo)

$sub = New-Object System.Windows.Forms.Label
$sub.Text = "Official PC monitoring agent  ·  $AppPublisher"
$sub.Font = New-Object System.Drawing.Font('Segoe UI', 9)
$sub.ForeColor = [System.Drawing.Color]::FromArgb(90,90,90)
$sub.AutoSize = $true
$sub.Location = New-Object System.Drawing.Point(23, 90)
$form.Controls.Add($sub)

$sep = New-Object System.Windows.Forms.Label
$sep.BorderStyle = 'Fixed3D'; $sep.AutoSize = $false
$sep.Size = New-Object System.Drawing.Size(445, 2)
$sep.Location = New-Object System.Drawing.Point(20, 116)
$form.Controls.Add($sep)

function New-Label($text, $y) {
    $l = New-Object System.Windows.Forms.Label
    $l.Text = $text; $l.AutoSize = $true
    $l.Font = New-Object System.Drawing.Font('Segoe UI', 9, [System.Drawing.FontStyle]::Bold)
    $l.Location = New-Object System.Drawing.Point(22, $y)
    $form.Controls.Add($l); return $l
}

New-Label 'Server' 128 | Out-Null
$cmbServer = New-Object System.Windows.Forms.ComboBox
$cmbServer.DropDownStyle = 'DropDownList'
$cmbServer.Size = New-Object System.Drawing.Size(445, 24)
$cmbServer.Font = New-Object System.Drawing.Font('Segoe UI', 10)
$cmbServer.Location = New-Object System.Drawing.Point(22, 148)
foreach ($k in $Servers.Keys) { [void]$cmbServer.Items.Add($k) }
$cmbServer.SelectedIndex = 0
$form.Controls.Add($cmbServer)

$txtCustom = New-Object System.Windows.Forms.TextBox
$txtCustom.Size = New-Object System.Drawing.Size(445, 24)
$txtCustom.Font = New-Object System.Drawing.Font('Segoe UI', 10)
$txtCustom.Location = New-Object System.Drawing.Point(22, 176)
$txtCustom.Visible = $false
$txtCustom.Text = 'https://'
$form.Controls.Add($txtCustom)
$cmbServer.Add_SelectedIndexChanged({ $txtCustom.Visible = ($Servers[$cmbServer.SelectedItem] -eq '') })

New-Label 'Enrollment Token  (Settings > PC Inventory > Generate)' 206 | Out-Null
$txtToken = New-Object System.Windows.Forms.TextBox
$txtToken.Size = New-Object System.Drawing.Size(445, 24)
$txtToken.Font = New-Object System.Drawing.Font('Segoe UI', 10)
$txtToken.Location = New-Object System.Drawing.Point(22, 226)
$form.Controls.Add($txtToken)

$chkInsecure = New-Object System.Windows.Forms.CheckBox
$chkInsecure.Text = 'Huwag i-verify ang HTTPS certificate (self-signed)'
$chkInsecure.AutoSize = $true
$chkInsecure.Checked = $DefaultInsecure
$chkInsecure.Location = New-Object System.Drawing.Point(22, 256)
$form.Controls.Add($chkInsecure)

# --- status ---
$status = New-Object System.Windows.Forms.Label
$status.Text = 'Piliin ang server, i-paste ang token, tapos Install.'
$status.AutoSize = $false
$status.Size = New-Object System.Drawing.Size(445, 36)
$status.Location = New-Object System.Drawing.Point(22, 282)
$status.ForeColor = [System.Drawing.Color]::FromArgb(60,60,60)
$form.Controls.Add($status)
function Set-Status($msg, $color) { $status.Text = $msg; $status.ForeColor = $color; $form.Refresh() }

# --- footer (info ng app) ---
$foot = New-Object System.Windows.Forms.Label
$foot.Text = "© 2026 $AppPublisher  ·  Developed by $AppDeveloper  ·  v$AppVersion"
$foot.Font = New-Object System.Drawing.Font('Segoe UI', 8)
$foot.ForeColor = [System.Drawing.Color]::FromArgb(130,130,130)
$foot.AutoSize = $true
$foot.Location = New-Object System.Drawing.Point(22, 372)
$form.Controls.Add($foot)

# --- buttons ---
$btnTest = New-Object System.Windows.Forms.Button
$btnTest.Text = 'Test connection'; $btnTest.Size = New-Object System.Drawing.Size(130, 34)
$btnTest.Location = New-Object System.Drawing.Point(22, 330)
$form.Controls.Add($btnTest)

$btnInstall = New-Object System.Windows.Forms.Button
$btnInstall.Text = 'Install'; $btnInstall.Size = New-Object System.Drawing.Size(150, 38)
$btnInstall.Location = New-Object System.Drawing.Point(165, 328)
$btnInstall.Font = New-Object System.Drawing.Font('Segoe UI', 10, [System.Drawing.FontStyle]::Bold)
$btnInstall.BackColor = [System.Drawing.Color]::FromArgb(30, 58, 138)
$btnInstall.ForeColor = [System.Drawing.Color]::White
$btnInstall.FlatStyle = 'Flat'
$form.Controls.Add($btnInstall)

$btnUninstall = New-Object System.Windows.Forms.Button
$btnUninstall.Text = 'Uninstall'; $btnUninstall.Size = New-Object System.Drawing.Size(120, 34)
$btnUninstall.Location = New-Object System.Drawing.Point(345, 330)
$form.Controls.Add($btnUninstall)

# ----------------------------------------------------------- prefill from config
if (Test-Path $Config) {
    try {
        $c = Get-Content $Config -Raw | ConvertFrom-Json
        $hit = $false
        foreach ($k in $Servers.Keys) { if ($Servers[$k] -eq $c.server) { $cmbServer.SelectedItem = $k; $hit = $true; break } }
        if (-not $hit -and $c.server) { $cmbServer.SelectedIndex = $cmbServer.Items.Count - 1; $txtCustom.Visible = $true; $txtCustom.Text = [string]$c.server }
        if ($c.token)  { $txtToken.Text = [string]$c.token }
        $chkInsecure.Checked = [bool]$c.insecure
        Set-Status 'Naka-install na. Puwedeng i-update o i-uninstall.' ([System.Drawing.Color]::FromArgb(20,110,20))
        $btnInstall.Text = 'Update'
    } catch {}
}

# -------------------------------------------------------------------- validation
function Get-Values {
    $s = $Servers[$cmbServer.SelectedItem]
    if ($s -eq '') { $s = $txtCustom.Text.Trim() }
    $s = $s.TrimEnd('/')
    $t = $txtToken.Text.Trim()
    if (-not $s) { throw 'Walang server. Pumili o maglagay ng URL.' }
    if ($s -notmatch '^https?://') { throw 'Dapat mag-umpisa ang server sa http:// o https://' }
    if (-not $t) { throw 'Kailangan ang token.' }
    [pscustomobject]@{ Server = $s; Token = $t; Insecure = $chkInsecure.Checked }
}

# -------------------------------------------------------------------- Test click
$btnTest.Add_Click({
    try {
        $v = Get-Values
        Set-Status 'Sinusubukan ang koneksyon...' ([System.Drawing.Color]::FromArgb(60,60,60))
        # Isulat ang agent sa temp para matest kahit .exe mode
        $tmp = Join-Path $env:TEMP 'koppel_agent_test.ps1'
        Get-AgentText | Set-Content -Path $tmp -Encoding UTF8
        $a = @('-Server', "`"$($v.Server)`"", '-Token', "`"$($v.Token)`"", '-Report')
        if ($v.Insecure) { $a += '-Insecure' }
        $r = Invoke-Agent $tmp $a
        Remove-Item $tmp -Force -ErrorAction SilentlyContinue
        if ($r.Code -eq 0) { Set-Status ("OK! Natanggap ng server. ($($r.Out))") ([System.Drawing.Color]::FromArgb(20,110,20)) }
        else               { Set-Status ("Nabigo: $($r.Out)") ([System.Drawing.Color]::FromArgb(170,20,20)) }
    } catch { Set-Status $_.Exception.Message ([System.Drawing.Color]::FromArgb(170,20,20)) }
})

# ----------------------------------------------------------------- Install click
$btnInstall.Add_Click({
    try {
        $v = Get-Values
        Set-Status 'Nag-i-install...' ([System.Drawing.Color]::FromArgb(60,60,60))

        New-Item -ItemType Directory -Path $AppDir  -Force | Out-Null
        New-Item -ItemType Directory -Path $DataDir -Force | Out-Null

        # 1) isulat ang agent (embedded o file) sa Program Files
        Get-AgentText | Set-Content -Path $Agent -Encoding UTF8

        # 2) kopya ng installer sa Program Files (para sa Start Menu at sa
        #    Apps & features > Uninstall) + icon kung .ps1 mode
        if ($Self -and -not (Test-SamePath $Self $AppSetup)) { Copy-Item -LiteralPath $Self -Destination $AppSetup -Force }
        if (-not $IsExe -and (Test-Path $SrcIco) -and -not (Test-SamePath $SrcIco $IcoPath)) { Copy-Item $SrcIco $IcoPath -Force }

        # 3) config.json (dito kinukuha ng task ang server/token)
        $cfg = [ordered]@{ server = $v.Server; token = $v.Token; path = $AgentPath_Url; insecure = [bool]$v.Insecure; interval = 60 }
        ($cfg | ConvertTo-Json) | Set-Content -Path $Config -Encoding UTF8

        # 4) i-restrict ang config sa SYSTEM + Administrators lang
        & icacls "$Config" /inheritance:r /grant:r "SYSTEM:(F)" "Administrators:(F)" 2>$null | Out-Null

        # 5) scheduled task (boot + logon + hourly, SYSTEM, hidden)
        $r1 = Invoke-Agent $Agent @('-Install')
        if ($r1.Code -ne 0) { throw "Hindi ma-register ang task: $($r1.Out)" }

        # 6) unang ulat agad
        $r2 = Invoke-Agent $Agent @('-Report')

        # 7) Start Menu shortcut (tumuturo sa kopya sa Program Files, may Koppel logo)
        try {
            $ws = New-Object -ComObject WScript.Shell
            $lnk = $ws.CreateShortcut($Shortcut)
            if ($IsExe) { $lnk.TargetPath = $AppSetup; $lnk.IconLocation = "$AppSetup,0" }
            else {
                $lnk.TargetPath = $PsExe
                $lnk.Arguments  = "-NoProfile -ExecutionPolicy Bypass -File `"$AppSetup`""
                if (Test-Path $IcoPath) { $lnk.IconLocation = $IcoPath }
            }
            $lnk.WorkingDirectory = $AppDir
            $lnk.Description = "$AppName - $AppPublisher"
            $lnk.Save()
        } catch {}

        # 8) Apps & features: Koppel PC Monitor / IT Koppel Inc. / logo / Uninstall
        try { Register-KoppelApp $v.Server } catch {}

        $tail = if ($r2.Code -eq 0) { "Unang ulat: OK ($($r2.Out))." } else { "(Unang ulat: $($r2.Out))" }
        Set-Status "Tapos! Tumatakbo na sa background tuwing bu-boot. $tail" ([System.Drawing.Color]::FromArgb(20,110,20))
        $btnInstall.Text = 'Update'
        [System.Windows.Forms.MessageBox]::Show("Matagumpay na na-install ang $AppName.`n`nLalabas ang PC na ito sa ITSM > PC Inventory, at sa Settings > Apps bilang '$AppName' ($AppPublisher).",$AppName,'OK','Information') | Out-Null
    } catch { Set-Status $_.Exception.Message ([System.Drawing.Color]::FromArgb(170,20,20)) }
})

# --------------------------------------------------------------- Uninstall click
$btnUninstall.Add_Click({
    if ([System.Windows.Forms.MessageBox]::Show("Tanggalin ang Koppel PC Monitor sa PC na ito?","Koppel PC Monitor",'YesNo','Question') -ne 'Yes') { return }
    try {
        Remove-KoppelApp
        Set-Status 'Natanggal na ang Koppel PC Monitor.' ([System.Drawing.Color]::FromArgb(60,60,60))
        $btnInstall.Text = 'Install'
    } catch { Set-Status $_.Exception.Message ([System.Drawing.Color]::FromArgb(170,20,20)) }
})

[void]$form.ShowDialog()
