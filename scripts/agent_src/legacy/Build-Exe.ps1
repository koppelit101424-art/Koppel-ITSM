<#
================================================================================
  BUILD KOPPEL PC MONITOR -> .EXE   (Build-Exe.ps1)
================================================================================
  ANO ITO : Ginagawa nitong SINGLE .exe ang Setup-KoppelAgent.ps1 - naka-embed
            na ang agent, logo at icon, kaya isang file lang ang ipapamahagi.
            Patakbuhin ITO SA WINDOWS (hindi kaya sa Linux server - walang
            PowerShell/.NET doon).

  GAMIT   : Sa isang Windows PC na may internet (para sa ps2exe module):
              1) Ilagay ang buong "agent" folder dito.
              2) Right-click "Build Exe.bat" > Run as administrator
                 (o: powershell -ExecutionPolicy Bypass -File Build-Exe.ps1)
            Output: KoppelPCMonitor-Setup.exe  (sa parehong folder)

  RESULTA : Ang .exe ay naka-sign ng Koppel icon, auto-UAC (requireAdmin),
            at kumpleto - server naka-bake na, token lang i-input.
================================================================================
#>
$ErrorActionPreference = 'Stop'
$here   = $PSScriptRoot
$setup  = Join-Path $here 'Setup-KoppelAgent.ps1'
$agent  = Join-Path $here 'itsm_agent.ps1'
$ico    = Join-Path $here 'Koppel.ico'
$outExe = Join-Path $here 'KoppelPCMonitor-Setup.exe'
$combined = Join-Path $env:TEMP 'KoppelSetup.combined.ps1'

foreach ($f in @($setup, $agent)) { if (-not (Test-Path $f)) { throw "Kulang: $f" } }

Write-Host "1/4  Ini-embed ang itsm_agent.ps1 sa setup..." -ForegroundColor Cyan
$agentB64 = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes((Get-Content $agent -Raw)))
$src = Get-Content $setup -Raw
# Palitan ang placeholder ng agent base64 (nasa loob ng single quotes)
$src = $src -replace "__AGENT_B64__", $agentB64
Set-Content -Path $combined -Value $src -Encoding UTF8

Write-Host "2/4  Sinisiguro ang ps2exe module..." -ForegroundColor Cyan
# TLS 1.2 para sa PSGallery (kailangan ng lumang Windows PowerShell)
try { [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12 } catch {}

if (-not (Get-Command Invoke-ps2exe -ErrorAction SilentlyContinue)) {
    $ok = $false
    try { Import-Module ps2exe -ErrorAction Stop; $ok = $true } catch {}

    if (-not $ok) {
        try { if (-not (Get-PackageProvider -Name NuGet -ErrorAction SilentlyContinue)) {
            Install-PackageProvider -Name NuGet -MinimumVersion 2.8.5.201 -Force -Scope CurrentUser | Out-Null } } catch {}
        try { Set-PSRepository -Name PSGallery -InstallationPolicy Trusted -ErrorAction SilentlyContinue } catch {}

        # Pangunahing paraan: i-download (Save-Module) sa SARILING folder - iwas sa
        # sira na "Documents\WindowsPowerShell\Modules" path (OneDrive redirection).
        $modDir = Join-Path $here 'ps2exe_module'
        Write-Host "     Dinadownload ang ps2exe sa: $modDir" -ForegroundColor Yellow
        try {
            New-Item -ItemType Directory -Path $modDir -Force | Out-Null
            Save-Module -Name ps2exe -Path $modDir -Force -ErrorAction Stop
            $psd = Get-ChildItem -Path $modDir -Recurse -Filter 'ps2exe.psd1' -ErrorAction SilentlyContinue | Select-Object -First 1
            if ($psd) { Import-Module $psd.FullName -Force; $ok = (Get-Command Invoke-ps2exe -ErrorAction SilentlyContinue) -ne $null }
        } catch { Write-Host "     Save-Module nabigo: $($_.Exception.Message)" -ForegroundColor DarkYellow }
    }

    if (-not $ok) {
        # Fallback: AllUsers (Program Files) - gumagana dahil admin ito
        try { Install-Module ps2exe -Scope AllUsers -Force -AllowClobber -ErrorAction Stop; Import-Module ps2exe; $ok = $true } catch {}
    }

    if (-not (Get-Command Invoke-ps2exe -ErrorAction SilentlyContinue)) {
        throw "Hindi ma-setup ang ps2exe. Subukan nang manu-mano (as admin): Install-Module ps2exe -Scope AllUsers -Force"
    }
}

Write-Host "3/4  Ginagawa ang .exe..." -ForegroundColor Cyan
$params = @{
    inputFile   = $combined
    outputFile  = $outExe
    noConsole   = $true
    requireAdmin= $true
    title       = 'Koppel PC Monitor'
    product     = 'Koppel PC Monitor'
    company     = 'Koppel'
    version     = '1.1.0.0'
}
if (Test-Path $ico) { $params.iconFile = $ico }
Invoke-ps2exe @params

Remove-Item $combined -Force -ErrorAction SilentlyContinue

if (Test-Path $outExe) {
    Write-Host "4/4  TAPOS: $outExe" -ForegroundColor Green
    Write-Host "     Ipamahagi ang file na ito. I-double click sa bawat PC, token lang ang i-input." -ForegroundColor Green
} else {
    throw "Hindi nagawa ang .exe. Tingnan ang mensahe sa itaas."
}
