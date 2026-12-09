#!/usr/bin/env bash
# ============================================================================
#  CODE SIGNING SETUP  (isang beses lang, patakbuhin mo mismo)
# ============================================================================
#  ANO ITO : Inihahanda ang pang-sign ng Koppel PC Monitor bilang
#            "IT Koppel Inc.":
#              1) Java runtime (Temurin 21 JRE)  -> ~/.local/opt/jre
#              2) jsign (Authenticode signer)    -> ~/.local/opt/jsign/jsign.jar
#              3) IT Koppel Inc. code-signing certificate (10 taon)
#                 -> ~/.koppel-codesign/  (700; mga file 600)
#                    codesign.pfx  private key (may password) - HUWAG IBIGAY
#                    storepass     password ng pfx
#                    codesign.cer  public certificate - ito ang ilalagay sa GPO
#
#  GAMIT   : bash scripts/agent_src/codesign_setup.sh
#            bash scripts/build_agent_exe.sh      # build + sign
#
#  TANDA   : Self-signed ito (hindi galing sa bayad na CA). Ang mga PC ay
#            magtitiwala dito kapag:
#              - AD-joined : GPO (Trusted Root + Trusted Publishers), o
#              - hindi AD  : ang setup mismo ang nagdadagdag (Trust option).
#            Hindi na gagawa ulit ng certificate kung meron na.
# ============================================================================
set -euo pipefail
umask 022

OPT="$HOME/.local/opt"
CS="$HOME/.koppel-codesign"
mkdir -p "$OPT"

# ---------------------------------------------------------------- 1) JRE
if [[ ! -x "$OPT/jre/bin/java" ]]; then
    echo "1/3  Dina-download ang Temurin 21 JRE..."
    T="$(mktemp -d)"
    META="$(curl -fsSL 'https://api.adoptium.net/v3/assets/latest/21/hotspot?architecture=x64&image_type=jre&os=linux&vendor=eclipse')"
    LINK="$(python3 -I -c 'import json,sys; d=json.load(sys.stdin); print(d[0]["binary"]["package"]["link"])' <<<"$META")"
    SUM="$(python3 -I -c 'import json,sys; d=json.load(sys.stdin); print(d[0]["binary"]["package"]["checksum"])' <<<"$META")"
    curl -fsSL "$LINK" -o "$T/jre.tar.gz"
    echo "$SUM  $T/jre.tar.gz" | sha256sum -c --quiet
    mkdir -p "$T/x" && tar -xzf "$T/jre.tar.gz" -C "$T/x"
    rm -rf "$OPT/jre" && mv "$T"/x/* "$OPT/jre"
    rm -rf "$T"
fi
echo "     java: $("$OPT/jre/bin/java" -version 2>&1 | head -1)"

# ---------------------------------------------------------------- 2) jsign
if [[ ! -f "$OPT/jsign/jsign.jar" ]]; then
    echo "2/3  Dina-download ang jsign..."
    BASE="https://repo1.maven.org/maven2/net/jsign/jsign"
    VER="$(curl -fsSL "$BASE/maven-metadata.xml" | sed -n 's:.*<release>\(.*\)</release>.*:\1:p')"
    [[ -n "$VER" ]] || { echo "Hindi makuha ang version ng jsign"; exit 1; }
    T="$(mktemp -d)"
    curl -fsSL "$BASE/$VER/jsign-$VER.jar" -o "$T/jsign.jar"
    echo "$(curl -fsSL "$BASE/$VER/jsign-$VER.jar.sha1")  $T/jsign.jar" | sha1sum -c --quiet
    mkdir -p "$OPT/jsign" && mv "$T/jsign.jar" "$OPT/jsign/jsign.jar"
    rm -rf "$T"
    echo "     jsign $VER"
fi

# ---------------------------------------------------------------- 3) certificate
if [[ -f "$CS/codesign.pfx" ]]; then
    echo "3/3  May certificate na - hindi na gagawa ulit."
else
    echo "3/3  Gumagawa ng IT Koppel Inc. code-signing certificate..."
    mkdir -p "$CS" && chmod 700 "$CS"
    (
        umask 077
        cd "$CS"
        head -c 32 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 32 > storepass
        openssl req -x509 -newkey rsa:3072 -sha256 -days 3650 -nodes \
            -keyout key.pem -out cert.pem \
            -subj "/CN=IT Koppel Inc./O=IT Koppel Inc./OU=IT Department" \
            -addext "basicConstraints=critical,CA:FALSE" \
            -addext "keyUsage=critical,digitalSignature" \
            -addext "extendedKeyUsage=codeSigning" \
            -addext "subjectKeyIdentifier=hash" 2>/dev/null
        KP="$(cat storepass)" openssl pkcs12 -export -inkey key.pem -in cert.pem -name koppel \
            -out codesign.pfx -passout env:KP -keypbe AES-256-CBC -certpbe AES-256-CBC -macalg sha256
        openssl x509 -in cert.pem -outform DER -out codesign.cer
        shred -u key.pem 2>/dev/null || rm -f key.pem
        rm -f cert.pem
    )
    chmod 600 "$CS"/*
    chmod 644 "$CS/codesign.cer"
fi

echo
echo "Thumbprint (SHA1): $(openssl x509 -inform DER -in "$CS/codesign.cer" -noout -fingerprint -sha1 | cut -d= -f2 | tr -d :)"
echo "Valid until      : $(openssl x509 -inform DER -in "$CS/codesign.cer" -noout -enddate | cut -d= -f2)"
echo "Public cert (GPO): $CS/codesign.cer"
echo
echo "Susunod: bash scripts/build_agent_exe.sh"
