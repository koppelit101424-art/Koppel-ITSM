# Koppel PC Monitor — Windows Agent

Opisyal na PC monitoring agent ng Koppel. Tumatakbo sa **background** (walang
window), **nag-sstart tuwing ino-on ang PC** (boot), at nag-uulat sa Koppel ITSM
ng **hostname, naka-login na user, IP, MAC, OS at specs**.

> **Hindi** kumukuha ng password. Ang local admin para sa RDP ay nasa **ITSM
> credential vault** (naka-encrypt), hiwalay dito.

Naka-bake na ang 2 server (**Production / Staging**) at ang logo — **TOKEN lang
ang i-input**.

## Laman ng folder

| File | Para saan |
|------|-----------|
| **`KoppelPCMonitor-Setup.exe`** | **Ang installer — ito ang ipamahagi.** Kumpleto na (wizard + agent + logo + icon, auto-UAC, walang .NET na kailangan) |
| `Setup-KoppelAgent.ps1` | Ang wizard (dito ang mga server URL). Pinagmumulan ng .exe |
| `itsm_agent.ps1` | Ang agent mismo (background worker); para rin sa GPO silent-install |
| `build/` | C# launcher project (ginagamit ng `scripts/build_agent_exe.sh`) |
| `Install Koppel Agent.bat` | `.ps1`-mode installer kung walang .exe |
| `Build Exe.bat` / `Build-Exe.ps1` | Alternatibong build sa Windows (ps2exe) — hindi na kailangan |
| `Koppel.ico` / `Koppel.png` | Logo/icon |

---

## Pag-install sa isang PC

1. Sa PC, i-download ang installer sa browser:
   **`https://115.88.1.63/Koppel-ITSM-staging/agent/KoppelPCMonitor-Setup.exe`**
   (o kopyahin via USB / shared folder)
2. **Double-click** → **Yes** sa UAC → bubukas ang wizard na may Koppel logo.
3. Piliin ang **Server** (Production / Staging), i-paste ang **Token**.
4. **Test connection** (dapat "OK!") → **Install**.

> **Info ng exe** (Properties → Details): IT Koppel Inc. · Koppel PC Monitor ·
> © 2026 IT Koppel Inc. Developed by Reynier Apurillo · Koppel logo.
> Hindi pa ito **digitally signed**, kaya "Unknown publisher" pa rin sa UAC.
>
> Kung may babala ang Windows SmartScreen ("Windows protected your PC"): **More
> info → Run anyway**. Lumalabas ito dahil hindi naka-code-sign ang exe.

## Pag-rebuild ng .exe (kapag binago ang wizard/agent/server URL)

Sa server:

```bash
scripts/build_agent_exe.sh
```

Gagawa ulit ng `agent/KoppelPCMonitor-Setup.exe`. Naka-install ang .NET SDK sa
`~/.dotnet` (user folder, walang sudo). Tanggalin kahit kailan: `rm -rf ~/.dotnet ~/.nuget`.

---

## Bago ito gamitin (sa ITSM — isang beses)

1. **Admin → Settings → PC Inventory** → **ON**
2. **Generate** → **Copy** ang *Agent token* → **Save**

⚠️ Sa ngayon ang PC Inventory ay nasa **staging** pa (hindi pa live sa
`/Koppel-ITSM/` production). Para gumana ang **Production** na opsyon, kailangan
muna i-release ang feature doon at i-ON ang module + token sa production.

---

## Ano'ng mangyayari pagka-Install

- Nakakopya sa `C:\Program Files\Koppel PC Monitor\`
- Background **scheduled task** (SYSTEM): **boot + logon + kada oras**, walang window
- Nagpadala agad ng unang ulat → lalabas ang PC sa **ITSM → PC Inventory**
- Token naka-restrict sa SYSTEM/Admins (`C:\ProgramData\KoppelITSM\agent.config.json`)
- Log: `C:\ProgramData\KoppelITSM\agent.log`
- Lalabas sa **Settings → Apps** bilang **Koppel PC Monitor** — Publisher **IT Koppel Inc.**, may Koppel logo at version
- Ang task sa Task Scheduler (`KoppelITSM-PCMonitor`) ay may Author **IT Koppel Inc.**
- **Uninstall:** Settings → Apps → Koppel PC Monitor → Uninstall (o `KoppelPCMonitor-Setup.exe -Uninstall`, silent: `-Uninstall -Quiet`)
- **Update / palitan ang server o token:** Start Menu → *Koppel PC Monitor*

---

## Mass deploy (GPO, silent, walang GUI)

```powershell
powershell -ExecutionPolicy Bypass -File itsm_agent.ps1 `
    -Server "https://115.88.1.63/Koppel-ITSM-staging" -Token "<token>" `
    -Path "/ITSM/pcinv_agent.php" -Insecure -Install -IntervalMinutes 60
```

Parehong background task (boot + logon + hourly, SYSTEM). `-Insecure` kung
self-signed ang HTTPS cert ng server.

## Tandaan
- SYSTEM ang nagpapatakbo pero nakukuha pa rin ang naka-login na user.
- Auto-detect ang **pc / laptop / server** (chassis type / OS product type).
- **Offline** kapag lumampas sa *Offline after N minutes* (Settings) na walang ulat.
- Pinagsasama ang agent at network scan (`scripts/pc_scan.sh`): mas kumpleto ang
  agent, ang scan ang humuhuli ng mga device na walang agent (printer/phone).
