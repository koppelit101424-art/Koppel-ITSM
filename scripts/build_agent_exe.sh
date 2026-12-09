#!/usr/bin/env bash
# ============================================================================
#  BUILD KOPPEL PC MONITOR .EXE  (dito sa Linux server)
# ============================================================================
#  ANO ITO : Gumagawa ng agent/KoppelPCMonitor-Setup.exe - iisang exe na
#            setup wizard + background service + tray + Control Panel.
#            .NET Framework 4.8 (kasama na sa Windows 10/11, walang install).
#
#  GAMIT   : scripts/build_agent_exe.sh                # build (+ sign) + manifest; KUSANG ini-install sa lahat ng PC
#            scripts/build_agent_exe.sh --ask          # ...pero magtatanong muna sa user (Now / Later)
#            scripts/build_agent_exe.sh manifest       # manifest lang (hal. binago ang servers.json; --ask puwede rin)
#            scripts/build_agent_exe.sh check          # tingnan kung handa ang .NET / signing
#
#  DATA    : scripts/agent_src/                    (C# source, logo, icon)
#            ~/.dotnet                             (.NET SDK, user install)
#            ~/.koppel-codesign/                   (IT Koppel Inc. certificate -
#                                                   gawa ng scripts/agent_src/codesign_setup.sh)
#            ~/.local/opt/jre, ~/.local/opt/jsign  (pang-sign)
#
#  OUTPUT  : agent/KoppelPCMonitor-Setup.exe  (644)  - installer at update file
#            agent/manifest.json             (644)  - binabasa ng mga PC: version, sha256,
#                                                     release notes, at listahan ng server
#  TANDA   : Ang "update" sa mga PC = itaas ang Version sa KoppelPCMonitor.csproj at
#            app.manifest, isulat ang RELEASE_NOTES.txt, build, at i-release ang ITSM
#            (kasama ang agent/). Ang servers.json = server list na ibinibigay sa mga PC.
#
#  TANDA   : Kapag walang certificate, gagawa pa rin ng exe pero hindi signed.
#            Ang private key ay HINDI kailanman nilalagay sa repo o sa web folder.
# ============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC="$ROOT/scripts/agent_src"
OUT="$ROOT/agent/KoppelPCMonitor-Setup.exe"
CS="$HOME/.koppel-codesign"
JAVA="$HOME/.local/opt/jre/bin/java"
JSIGN="$HOME/.local/opt/jsign/jsign.jar"
TSA="http://timestamp.digicert.com"

export DOTNET_CLI_TELEMETRY_OPTOUT=1 DOTNET_NOLOGO=1
if [[ -x "$HOME/.dotnet/dotnet" ]]; then DOTNET="$HOME/.dotnet/dotnet"
elif command -v dotnet >/dev/null; then DOTNET="$(command -v dotnet)"
else
    echo "Walang .NET SDK. I-install muna (walang sudo):"
    echo "  curl -sSL https://dot.net/v1/dotnet-install.sh -o /tmp/dotnet-install.sh"
    echo "  bash /tmp/dotnet-install.sh --channel 8.0 --install-dir ~/.dotnet"
    exit 1
fi

write_manifest() {
    python3 -I - "$OUT" "$SRC/servers.json" "$SRC/RELEASE_NOTES.txt" "$ROOT/agent/manifest.json" "${MANDATORY:-0}" "$SRC/KoppelPCMonitor.csproj" <<'PY'
import hashlib, json, os, re, sys, datetime
exe, servers, notes, out, mandatory, csproj = sys.argv[1:7]
ver = re.search(r"<Version>([^<]+)</Version>", open(csproj).read()).group(1)
data = open(exe, "rb").read()
m = {
    "app": "Koppel PC Monitor", "version": ver, "file": os.path.basename(exe),
    "sha256": hashlib.sha256(data).hexdigest(), "size": len(data),
    "signed": b"IT Koppel Inc." in data[-20000:], "mandatory": mandatory == "1",
    "released": datetime.date.today().isoformat(),
    "notes": open(notes).read().strip() if os.path.exists(notes) else "",
    "servers": json.load(open(servers)) if os.path.exists(servers) else [],
}
tmp = out + ".tmp"
json.dump(m, open(tmp, "w"), indent=2)
os.chmod(tmp, 0o644); os.replace(tmp, out)
print(f"     manifest: v{ver}  sha256 {m['sha256'][:12]}…  mandatory={m['mandatory']}  servers={len(m['servers'])}")
PY
}

can_sign() { [[ -x "$JAVA" && -f "$JSIGN" && -f "$CS/codesign.pfx" && -f "$CS/storepass" ]]; }

# Default: kusang i-install sa lahat ng PC na may Koppel PC Monitor (cloud update).
# --ask = magtatanong muna sa user (Now / Later) ang tray.
MANDATORY=1
[[ "${1:-}" == "--ask" || "${2:-}" == "--ask" ]] && MANDATORY=0
if [[ "${1:-}" == "manifest" ]]; then
    [[ -f "$OUT" ]] || { echo "Wala pang $OUT - mag-build muna"; exit 1; }
    write_manifest; exit 0
fi

if [[ "${1:-}" == "check" ]]; then
    echo "dotnet : $DOTNET"; "$DOTNET" --list-sdks
    if can_sign; then echo "signing: handa (IT Koppel Inc.)"; else echo "signing: hindi pa - patakbuhin ang scripts/agent_src/codesign_setup.sh"; fi
    exit 0
fi

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
cp -r "$SRC/KoppelPCMonitor.csproj" "$SRC/app.manifest" "$SRC/src" "$SRC/assets" "$WORK/"

# 1) Public certificate sa loob ng exe (para ma-trust ito ng setup sa mga PC)
if [[ -f "$CS/codesign.cer" ]]; then
    cp "$CS/codesign.cer" "$WORK/assets/codesign.cer"
    echo "1/4  Certificate ng IT Koppel Inc. naka-embed"
else
    echo "1/4  Walang certificate (hindi signed ang build)"
fi

# 2) compile
echo "2/4  Kino-compile..."
# Malinis na environment: ang VS Code (C# Dev Kit) ay naglalagay ng sariling MSBuild
# settings sa terminal nito -> "WriteProjectDataSliceTask could not be loaded" (MSB4062)
env -i HOME="$HOME" USER="${USER:-}" PATH="$PATH" LANG="${LANG:-C.UTF-8}" TMPDIR="${TMPDIR:-/tmp}" \
    DOTNET_CLI_TELEMETRY_OPTOUT=1 DOTNET_NOLOGO=1 \
    "$DOTNET" build "$WORK/KoppelPCMonitor.csproj" -c Release -o "$WORK/out" --nologo -v quiet -clp:ErrorsOnly
EXE="$WORK/out/KoppelPCMonitor.exe"
[[ -f "$EXE" ]] || { echo "Walang lumabas na exe"; exit 1; }

# 3) sign
if can_sign; then
    echo "3/4  Sini-sign bilang IT Koppel Inc. ..."
    KOPPEL_STOREPASS="$(cat "$CS/storepass")" "$JAVA" -jar "$JSIGN" \
        --keystore "$CS/codesign.pfx" --storetype PKCS12 --storepass env:KOPPEL_STOREPASS --alias koppel \
        --name "Koppel PC Monitor" --url "https://115.88.1.63/Koppel-ITSM/" \
        --tsaurl "$TSA" --tsmode RFC3161 --replace "$EXE" \
      || { echo "     Hindi na-timestamp (walang internet?) - sign nang walang timestamp"; \
           KOPPEL_STOREPASS="$(cat "$CS/storepass")" "$JAVA" -jar "$JSIGN" \
             --keystore "$CS/codesign.pfx" --storetype PKCS12 --storepass env:KOPPEL_STOREPASS --alias koppel \
             --name "Koppel PC Monitor" --url "https://115.88.1.63/Koppel-ITSM/" --replace "$EXE"; }
else
    echo "3/4  Hindi signed (patakbuhin ang scripts/agent_src/codesign_setup.sh para ma-sign)"
fi

# 4) ilagay sa agent/ (iyon lang ang file doon)
install -D -m 644 "$EXE" "$OUT"
echo "4/4  $OUT  ($(du -h "$OUT" | cut -f1))"
write_manifest
