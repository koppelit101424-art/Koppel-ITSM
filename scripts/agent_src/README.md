# Koppel PC Monitor (Windows app)

This is the official PC monitoring app of IT Koppel Inc. One exe contains everything:

- **Setup wizard**: Install, Update, Repair, Uninstall.
- **Background service** (`KoppelPCMonitor`, runs as SYSTEM, starts at boot).
- **Tray icon** with a right-click menu.
- **Control Panel** for servers, tokens and settings.

It reports hostname, signed-in user, IP, MAC, OS and specs to Koppel ITSM (`/ITSM/pcinv_agent.php`). It **never** reads or sends passwords. RDP credentials stay in the ITSM vault.

Requirements: Windows 10/11 (.NET Framework 4.8 is built in).

## Files

| Path | What it is |
|------|------------|
| `agent/KoppelPCMonitor-Setup.exe` | **The installer to distribute.** It is also the update file the PCs download. |
| `agent/manifest.json` | Read by every PC: latest version, checksum, release notes, server list |
| `scripts/agent_src/servers.json` | Server list sent to the PCs (change an address here, then `build_agent_exe.sh manifest`) |
| `scripts/agent_src/RELEASE_NOTES.txt` | "What's new" text shown in the update prompt |
| `scripts/agent_src/src/` | C# source code (`ui/` = wizard, Control Panel, tray) |
| `scripts/agent_src/assets/` | Koppel logo and icon (embedded in the exe) |
| `scripts/agent_src/codesign_setup.sh` | One-time setup for signing as IT Koppel Inc. |
| `scripts/build_agent_exe.sh` | Build (and sign) → `agent/KoppelPCMonitor-Setup.exe` |
| `scripts/agent_src/legacy/` | The old PowerShell version. Not used; safe to delete. |

## Build

```bash
bash scripts/build_agent_exe.sh check   # is .NET / signing ready?
bash scripts/build_agent_exe.sh         # build (+ sign if ready)
```

## Releasing an update (cloud)

1. Raise the version in `KoppelPCMonitor.csproj` (`Version`, `FileVersion`, `AssemblyVersion`, `InformationalVersion`) and in `app.manifest`.
2. Write `RELEASE_NOTES.txt`.
3. `bash scripts/build_agent_exe.sh`. Add `--mandatory` to install it on every PC without asking.
4. Commit & Push and release ITSM as usual. `agent/` must be committed so Production gets it.

What happens on the PCs:
- The service checks `<ITSM>/agent/manifest.json` every 6 hours. It uses Production first and falls back to Staging while Production has no manifest; Control Panel → Settings can switch a PC to Staging.
- The tray asks the user: **Update now / Later** (4 hours) **/ Cancel** (until next sign-in) **/ Don't ask me again** (then only via tray menu → "Install update").
- The service (SYSTEM) downloads and installs it, so no password is needed. The file must match the checksum **and** be signed by the IT Koppel Inc. certificate.
- The tray restarts into the new version by itself.
- A new setup file also downloads the newest version from the server before installing (it falls back to its own copy if offline).

> **Watch out:** until Production has `agent/manifest.json`, every PC updates from **Staging**, so any version you build on staging reaches all PCs within about 6 hours.

PCs still on 1.2.0 have no updater: run the 1.3.0 setup on them once.

## What a PC reports (v1.3.2)

Every **1 minute** by default (Control Panel → Settings can change it). PCs that still had the old default of 5 minutes switch to 1 once.

- Hostname, user, IP, MAC, OS and specs.
- CPU, RAM and GPU usage. GPU usage is the busiest engine, the same way Task Manager shows it.
- Graphics cards, with their real video memory and driver.
- Every drive:
  - capacity, used, free and available space;
  - SSD/HDD, the bus type and the model;
  - health, temperature and wear (SSD), from SMART.
- **USB / flash drives** while they are plugged in. ITSM also keeps a history of when each one was plugged in and by whom.
- Internet access, with its response time.
- Remote Desktop state.

It never reports passwords.

**Temperatures:** Windows has no driver-free way to read CPU or RAM temperature, and the app does not install a kernel driver, because antivirus software blocks such drivers. What is shown:
- Drives: from SMART.
- NVIDIA GPUs: from `nvidia-smi`.
- The board: the ACPI thermal zone, if the PC has one.

## Remote Desktop

Setup turns on Remote Desktop (checkbox "Turn on Remote Desktop", on by default).
- Network Level Authentication stays on, so users still have to sign in.
- The firewall is opened for Domain and Private networks only, not Public.
- It is skipped on Windows Home, and when Group Policy turns Remote Desktop off.
- PCs that update from an older version get this **once**.
- Silent install: add `--no-rdp` to leave it unchanged.

## Tray icon

The tray icon starts when a user signs in (HKLM Run, normal user, no UAC, no window). Clicking it shows the menu. Only "Open Control Panel" asks for an administrator password.

After an update, the service replaces the old tray icon for every signed-in user. It does not reopen the icon where the user hid it.

## Rename from ITSM

PC Inventory → device → **Windows computer name**. The PC applies it on its next report and the tray asks the user to restart. Domain-joined PCs usually need a domain admin to rename (the device shows the exact message). **Display name** is an ITSM-only label.

## Control Panel = administrators only

Opening it from the tray or Start menu always asks for an administrator password (UAC). Regular users can only see the tray status, report now and install updates.

## Signing as IT Koppel Inc. (once)

```bash
bash scripts/agent_src/codesign_setup.sh
bash scripts/build_agent_exe.sh
```

This creates a self-signed **IT Koppel Inc.** code-signing certificate in `~/.koppel-codesign/` (private, never in the repo or web folder). The public part (`codesign.cer`) is embedded in the exe.

How PCs come to trust it:

| PC | How |
|----|-----|
| **AD-joined** | GPO: *Computer Configuration → Policies → Windows Settings → Security Settings → Public Key Policies* → import `codesign.cer` into **Trusted Root Certification Authorities** and **Trusted Publishers**. |
| **Not joined** | Setup adds the certificate itself (option "Trust IT Koppel Inc. on this PC", on by default). Uninstall removes it again. |

On a non-joined PC, the **first** run still shows "Unknown publisher" and possibly SmartScreen ("More info → Run anyway"). This is because the PC does not trust the certificate yet. After setup, updates show **IT Koppel Inc.** Only a certificate from a paid CA removes the first-run warning.

## Silent install (GPO / remote)

```
KoppelPCMonitor-Setup.exe --install --token <TOKEN> [--token <TOKEN2>] [--dir "C:\Program Files\Koppel PC Monitor"] [--no-tray] [--no-shortcut] [--no-cert] [--no-rdp] --quiet
KoppelPCMonitor.exe --uninstall --quiet [--keep-data]
```

- Give the staging token and the production token. Each server uses the token it recognizes. Prod 1 and Prod 2 share one token.
- Safe to run at every startup: it does nothing when the same (or a newer) version is installed and the tokens are already saved.

## Other switches

`--control [overview|servers|settings|activity|about]` · `--tray` · `--setup` · `--report` (one report, for troubleshooting)

## Data on the PC

- `%ProgramData%\KoppelITSM\monitor.config.json`: servers and tokens. Tokens are DPAPI-encrypted; the file is readable by Administrators/SYSTEM only.
- `monitor.status.json` (last result, no tokens) and `monitor.log` (activity).
