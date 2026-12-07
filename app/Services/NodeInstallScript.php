<?php

namespace App\Services;

use App\Models\Node;
use App\NodeApi\BootstrapConfig;

/**
 * Builds the per-node install script an administrator downloads and runs on
 * the VPS. The panel never receives the control secret or executes SSH.
 */
class NodeInstallScript
{
    public function make(Node $node, string $url): string
    {
        $config = app(BootstrapConfig::class)->make($node, $url);
        $config['control'] = ['listen' => '__CONTROL_LISTEN__', 'secret' => '__CONTROL_SECRET__'];
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $script = <<<'SH'
#!/bin/sh
set -eu

NODE_ID=__NODE_ID__
NODE_PORT=__NODE_PORT__
BINARY=/opt/nanmonee-node/current/bin/nanmonee-node
CONFIG_DIR=/etc/nanmonee-node/nodes
CONFIG=$CONFIG_DIR/$NODE_ID.json
STATE=/var/lib/nanmonee-node/$NODE_ID
UNIT=/etc/systemd/system/nanmonee-node@.service
SERVICE=nanmonee-node@$NODE_ID.service

[ "$(id -u)" -eq 0 ] || { echo "请以 root 运行此脚本。" >&2; exit 1; }
[ -x "$BINARY" ] || {
    echo "缺少 $BINARY。请先把固定版本的 nanmonee-node 安装到 /opt/nanmonee-node/current。" >&2
    exit 1
}
command -v python3 >/dev/null 2>&1 || { echo "缺少 python3，无法安全读写节点 JSON 配置。" >&2; exit 1; }

exec 9>/run/lock/nanmonee-node-install.lock
flock 9
if ! getent passwd nanmonee-node >/dev/null 2>&1; then
    useradd --system --no-create-home --shell /usr/sbin/nologin nanmonee-node
fi

install -d -m 0750 -o root -g nanmonee-node "$CONFIG_DIR"
install -d -m 0700 -o nanmonee-node -g nanmonee-node "$STATE"

# Re-running the script must keep this instance's control identity; rotating it
# would break a running nodectl session and any local automation.
listen=$(python3 - "$CONFIG" <<'PY'
import json
from pathlib import Path
import sys

path = Path(sys.argv[1])
print(json.loads(path.read_text())["control"]["listen"] if path.exists() else "")
PY
)
if [ -z "$listen" ]; then
    port=39480
    while [ "$port" -le 39579 ]; do
        if [ "$port" -ne "$NODE_PORT" ] && ! ss -Hltn "sport = :$port" | grep -q . \
            && ! grep -Eq '"listen"[[:space:]]*:[[:space:]]*"127\.0\.0\.1:'"$port"'"' "$CONFIG_DIR"/*.json 2>/dev/null; then
            listen="127.0.0.1:$port"
            break
        fi
        port=$((port + 1))
    done
fi
[ -n "$listen" ] || { echo "回环端口 39480-39579 已被占用，无法创建控制入口。" >&2; exit 1; }

tmp=$(mktemp "$CONFIG.XXXXXX")
trap 'rm -f "$tmp"' EXIT
cat > "$tmp" <<'JSON'
__CONFIG_JSON__
JSON
python3 - "$CONFIG" "$tmp" "$listen" <<'PY'
import json
from pathlib import Path
import secrets
import sys

existing, target = map(Path, sys.argv[1:3])
config = json.loads(target.read_text())
control = json.loads(existing.read_text())["control"] if existing.exists() else {}
config["control"] = {"listen": sys.argv[3], "secret": control.get("secret") or secrets.token_hex(32)}
target.write_text(json.dumps(config, indent=2) + "\n")
PY
install -m 0400 -o nanmonee-node -g nanmonee-node "$tmp" "$CONFIG"

cat > "$UNIT" <<'UNIT'
__SYSTEMD_UNIT__
UNIT

systemctl daemon-reload
systemctl enable "$SERVICE"
systemctl restart "$SERVICE"
sleep 1
systemctl --no-pager --full status "$SERVICE" || {
    journalctl -u "$SERVICE" -n 30 --no-pager
    exit 1
}
echo "节点 $NODE_ID 已安装为 $SERVICE；控制入口 $listen。"
SH;

        return str_replace(
            ['__NODE_ID__', '__NODE_PORT__', '__CONFIG_JSON__', '__SYSTEMD_UNIT__'],
            [(string) $node->id, (string) $node->port, $json, rtrim(file_get_contents(resource_path('deploy/nanmonee-node@.service')))],
            $script,
        );
    }
}
