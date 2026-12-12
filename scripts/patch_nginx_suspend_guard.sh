#!/bin/bash
set -euo pipefail

if [ "$EUID" -ne 0 ]; then
    echo "Harap jalankan script ini dengan sudo: sudo bash $0"
    exit 1
fi

CONF_DIR="/opt/1panel/apps/openresty/openresty/conf/conf.d"
CONTAINER_NGINX="1Panel-openresty-iLJL"
BACKUP_DIR="/tmp/nginx_suspend_patch_backup_$(date +%Y%m%d_%H%M%S)"

mkdir -p "$BACKUP_DIR"

PATCHED=()

for CONF_FILE in "$CONF_DIR"/*.conf; do
    [ -f "$CONF_FILE" ] || continue
    BASE="$(basename "$CONF_FILE")"

    # Lewati hosting_clients.conf (sudah punya guard) dan non-client configs
    if [ "$BASE" = "hosting_clients.conf" ]; then
        continue
    fi
    if ! grep -q '/www/sites/hosting_clients/' "$CONF_FILE"; then
        continue
    fi
    if grep -q '\.suspended' "$CONF_FILE"; then
        echo "OK (sudah ada .suspended): $BASE"
        continue
    fi

    SUBDOMAIN="${BASE%%.*}"
    cp -a "$CONF_FILE" "$BACKUP_DIR/$BASE"

    python3 - "$CONF_FILE" "$SUBDOMAIN" <<'PYEOF'
import re, sys

path, sub = sys.argv[1], sys.argv[2]
with open(path, 'r', encoding='utf-8', errors='replace') as f:
    content = f.read()

guard = (
    f"\n    error_page 503 @custom_503;\n"
    f"    if (-f /www/sites/hosting_clients/{sub}/.suspended) {{\n"
    f"        return 503;\n"
    f"    }}\n"
    f"    if (-f /www/sites/hosting_clients/{sub}/.maintenance) {{\n"
    f"        return 503;\n"
    f"    }}\n"
    f"    location @custom_503 {{\n"
    f"        root /www/sites/default_error_pages;\n"
    f"        if (-f /www/sites/hosting_clients/{sub}/.suspended) {{\n"
    f"            rewrite ^(.*)$ /suspended.html break;\n"
    f"        }}\n"
    f"        rewrite ^(.*)$ /maintenance.html break;\n"
    f"    }}\n"
)

updated = re.sub(r'(?m)(^|[ \t;])server\s*\{', lambda m: m.group(0) + guard, content)
with open(path, 'w', encoding='utf-8') as f:
    f.write(updated)
PYEOF

    PATCHED+=("$BASE")
    echo "Patched: $BASE (subdomain=$SUBDOMAIN)"
done

if [ "${#PATCHED[@]}" -eq 0 ]; then
    echo "Tidak ada file .conf yang perlu dipatch."
    exit 0
fi

echo "Menguji konfigurasi Nginx (nginx -t)..."
if docker exec "$CONTAINER_NGINX" nginx -t; then
    docker exec "$CONTAINER_NGINX" nginx -s reload
    echo "Berhasil! ${#PATCHED[@]} file dipatch dan OpenResty sudah di-reload."
    echo "Backup tersimpan di: $BACKUP_DIR"
else
    echo "ERROR: nginx -t gagal! Mengembalikan semua file dari backup..."
    for BASE in "${PATCHED[@]}"; do
        cp -a "$BACKUP_DIR/$BASE" "$CONF_DIR/$BASE"
    done
    exit 1
fi
