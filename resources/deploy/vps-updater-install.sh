#!/bin/sh
# Install the panel-driven node agent updater on a VPS.
#
# Run as root. It never downloads anything: the operator places the pinned
# nanmonee-node, nanmonee-node-updater and nanmonee-nodectl binaries in the
# release directory first. This script only writes the owner-only config and
# enables the timer.
#
# Regenerating this script rotates the token: the old one stops authenticating
# as soon as the panel stores the new hash, so run the newest script once.
set -eu

VPS_ID=__VPS_ID__
TOKEN=__TOKEN__
PANEL_URL=__PANEL_URL__
RELEASE_DIR=/opt/nanmonee-node
CONFIG=/etc/nanmonee-node/updater.json
STATE=/var/lib/nanmonee-node-updater

[ "$(id -u)" -eq 0 ] || { echo "请以 root 运行此脚本。" >&2; exit 1; }
for unit in nanmonee-node-updater.service nanmonee-node-updater.timer; do
    [ -f "/etc/systemd/system/$unit" ] || {
        echo "缺少 /etc/systemd/system/${unit}；请先安装随发布附带的 systemd 单元。" >&2
        exit 1
    }
done
command -v python3 >/dev/null 2>&1 || { echo "缺少 python3，无法安全写入升级配置。" >&2; exit 1; }
[ -x "$RELEASE_DIR/current/bin/nanmonee-node-updater" ] || {
    echo "缺少 ${RELEASE_DIR}/current/bin/nanmonee-node-updater；请先把固定版本解压到 ${RELEASE_DIR}/releases/ 并切换 current。" >&2
    exit 1
}

exec 9>/run/lock/nanmonee-node-updater-install.lock
flock 9

install -d -m 0755 "$RELEASE_DIR/releases"
install -d -m 0700 -o root -g root "$STATE"

tmp=$(mktemp "$CONFIG.XXXXXX")
trap 'rm -f "$tmp"' EXIT
python3 - "$tmp" "$VPS_ID" "$PANEL_URL" "$TOKEN" "$RELEASE_DIR" "$STATE" <<'PY'
import json
from pathlib import Path
import sys

target, vps_id, panel_url, token, release_dir, state_dir = sys.argv[1:7]
document = {
    "panel_url": panel_url,
    "vps_id": int(vps_id),
    "token": token,
    "release_dir": release_dir,
    "state_dir": state_dir,
    "timeout_seconds": 120,
}
Path(target).write_text(json.dumps(document, indent=2) + "\n")
PY
install -m 0400 -o root -g root "$tmp" "$CONFIG"

systemctl daemon-reload
systemctl enable nanmonee-node-updater.timer >/dev/null
# The binary may have been replaced since the last install; a fresh timer start
# makes the first run happen within the boot delay instead of waiting a full
# interval.
systemctl restart nanmonee-node-updater.timer

echo "已将 VPS ${VPS_ID} 的升级配置写入 ${CONFIG}（仅 root 可读），并启用 nanmonee-node-updater.timer。"
echo "查看最近一次运行：systemctl status nanmonee-node-updater.service；journalctl -u nanmonee-node-updater -n 50"
