#!/bin/bash
# ============================================================================
#  AI CONTROL SETUP - para ma-restart at ma-limit ang Ollama mula sa AI settings
# ============================================================================
#  ANO ITO : ISANG BESES lang patakbuhin. Nag-i-install ng maliit na root helper
#            na naghihintay ng request galing sa Help Center > AI settings.
#            Tatlong bagay lang ang tinatanggap (device, mem_limit, threads) at
#            mahigpit na sinusuri ang bawat isa; walang ibang command na puwede.
#            Pinapalitan nito ang dating ollama_limits.sh.
#  GAMIT   : sudo bash scripts/ai_control_setup.sh
#            Tanggalin: sudo bash scripts/ai_control_setup.sh --remove
#  OUTPUT  : /usr/local/sbin/itsm-ai-apply, itsm-ai.path, itsm-ai.service,
#            /var/lib/itsm-ai/ , /etc/systemd/system/ollama.service.d/itsm.conf
# ============================================================================
set -e
[ "$(id -u)" = 0 ] || { echo "Run as root: sudo bash $0"; exit 1; }
if [ "$1" = "--remove" ]; then
    systemctl disable --now itsm-ai.path 2>/dev/null || true
    rm -f /etc/systemd/system/itsm-ai.path /etc/systemd/system/itsm-ai.service /usr/local/sbin/itsm-ai-apply /etc/systemd/system/ollama.service.d/itsm.conf
    rm -f /var/lib/itsm-ai/in/request /var/lib/itsm-ai/applied
    rmdir /var/lib/itsm-ai/in /var/lib/itsm-ai 2>/dev/null || true
    systemctl daemon-reload; systemctl restart ollama
    echo "Removed. Ollama is back to its default settings."; exit 0
fi

cat > /usr/local/sbin/itsm-ai-apply <<'APPLY'
#!/bin/bash
# Root helper ng ITSM AI settings (galing sa scripts/ai_control_setup.sh)
set -u
BASE=/var/lib/itsm-ai
REQ=$BASE/in/request
CONF=/etc/systemd/system/ollama.service.d/itsm.conf
[ -f "$REQ" ] && [ ! -L "$REQ" ] || exit 0
TXT=$(head -c 1024 "$REQ")
val() { printf '%s\n' "$TXT" | sed -n "s/^$1=//p" | head -n 1; }
ID=$(val id); DEV=$(val device); MEM=$(val mem_limit); THR=$(val threads)
[[ $ID  =~ ^[0-9a-f]{16}$ ]] || exit 0
[[ $DEV =~ ^(cpu|nvidia:GPU-[0-9a-fA-F-]{36}|amd:GPU-[0-9a-f]{8,16})$ ]] || exit 0
[[ $MEM =~ ^(0|[1-9][0-9]{3,5})$ ]] || exit 0
[[ $THR =~ ^[1-9][0-9]{0,2}$ ]] || exit 0

NEW=$(mktemp)
{
    echo "[Service]"
    echo 'Environment="OLLAMA_HOST=127.0.0.1:11434"'
    echo 'Environment="OLLAMA_MAX_LOADED_MODELS=1"'
    echo 'Environment="OLLAMA_NUM_PARALLEL=1"'
    echo 'Environment="OLLAMA_KEEP_ALIVE=2m"'
    case $DEV in
        nvidia:*) echo "Environment=\"CUDA_VISIBLE_DEVICES=${DEV#nvidia:}\""; echo 'Environment="ROCR_VISIBLE_DEVICES=-1"'; echo 'Environment="GGML_VK_VISIBLE_DEVICES=-1"' ;;
        amd:*)    echo "Environment=\"ROCR_VISIBLE_DEVICES=${DEV#amd:}\""; echo 'Environment="CUDA_VISIBLE_DEVICES=-1"'; echo 'Environment="GGML_VK_VISIBLE_DEVICES=-1"' ;;
    esac
    if [ "$MEM" != 0 ]; then echo "MemoryHigh=$((MEM * 88 / 100))M"; echo "MemoryMax=${MEM}M"; fi
    echo "CPUQuota=$((THR * 100))%"
    echo "Nice=10"
    echo "OOMScoreAdjust=800"
} > "$NEW"

up() { for _ in $(seq 20); do curl -s -o /dev/null -m 2 http://127.0.0.1:11434/api/version && return 0; sleep 1; done; return 1; }
OLD=$(mktemp); HAD=0
[ -f "$CONF" ] && { cp "$CONF" "$OLD"; HAD=1; }
mkdir -p "$(dirname "$CONF")"
install -m 0644 "$NEW" "$CONF"
command -v restorecon >/dev/null && restorecon "$CONF" 2>/dev/null
systemctl daemon-reload
OK=1
if ! { systemctl restart ollama && up; }; then
    OK=0                                        # ibalik ang dating settings
    if [ $HAD = 1 ]; then install -m 0644 "$OLD" "$CONF"; else rm -f "$CONF"; fi
    systemctl daemon-reload; systemctl restart ollama
fi
TMP=$(mktemp "$BASE/.applied.XXXXXX")
if [ $OK = 1 ]; then
    printf 'id=%s\nok=1\nat=%s\ndevice=%s\nmem_limit=%s\nthreads=%s\n' "$ID" "$(date +%s)" "$DEV" "$MEM" "$THR" > "$TMP"
else
    { printf 'id=%s\nok=0\n' "$ID"; [ -f "$BASE/applied" ] && grep -E '^(at|device|mem_limit|threads)=' "$BASE/applied"; } > "$TMP"
fi
chmod 0644 "$TMP"; mv -f "$TMP" "$BASE/applied"
command -v restorecon >/dev/null && restorecon "$BASE/applied" 2>/dev/null
rm -f "$NEW" "$OLD"
exit 0
APPLY
chmod 0755 /usr/local/sbin/itsm-ai-apply

cat > /etc/systemd/system/itsm-ai.service <<'UNIT'
[Unit]
Description=Apply ITSM AI settings and restart Ollama
[Service]
Type=oneshot
ExecStart=/usr/local/sbin/itsm-ai-apply
UNIT
cat > /etc/systemd/system/itsm-ai.path <<'UNIT'
[Unit]
Description=Watch for ITSM AI restart requests
[Path]
PathChanged=/var/lib/itsm-ai/in/request
[Install]
WantedBy=multi-user.target
UNIT

install -d -m 0755 -o root -g root /var/lib/itsm-ai
install -d -m 0770 -o root -g apache /var/lib/itsm-ai/in
if command -v semanage >/dev/null; then
    semanage fcontext -a -t httpd_sys_content_t '/var/lib/itsm-ai(/.*)?' 2>/dev/null || semanage fcontext -m -t httpd_sys_content_t '/var/lib/itsm-ai(/.*)?'
    semanage fcontext -a -t httpd_sys_rw_content_t '/var/lib/itsm-ai/in(/.*)?' 2>/dev/null || semanage fcontext -m -t httpd_sys_rw_content_t '/var/lib/itsm-ai/in(/.*)?'
fi
command -v restorecon >/dev/null && restorecon -R /var/lib/itsm-ai /usr/local/sbin/itsm-ai-apply /etc/systemd/system/itsm-ai.path /etc/systemd/system/itsm-ai.service
systemctl daemon-reload
systemctl enable itsm-ai.path
systemctl restart itsm-ai.path
echo "Done. Open Help Center > AI settings and click Restart AI now to apply the settings."
