#!/usr/bin/env python3
"""Exercise the updater installer script without touching the host.

The script lives in resources/deploy/vps-updater-install.sh and is served by the
panel with its placeholders already substituted, so this test guards the shell
contract the panel relies on. Every host path is redirected into a temporary
tree and the two privileged commands (systemctl, root ownership) are neutralized;
everything else runs unchanged under sh -eu.

    python3 -m unittest discover -s tests/Node -p 'test_*.py'
"""

import json
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
TEMPLATE = (ROOT / "resources/deploy/vps-updater-install.sh").read_text()
TOKEN = "a" * 64


class UpdaterInstallScriptTests(unittest.TestCase):
    def render(self, root, units=("nanmonee-node-updater.service", "nanmonee-node-updater.timer"), binary=True):
        """Return the script with every host path and privilege check rewritten."""
        systemd = root / "systemd"
        systemd.mkdir(exist_ok=True)
        for unit in units:
            (systemd / unit).write_text("[Unit]\n")

        bin_dir = root / "opt/current/bin"
        if binary:
            bin_dir.mkdir(parents=True, exist_ok=True)
            updater = bin_dir / "nanmonee-node-updater"
            updater.write_text("#!/bin/sh\n")
            updater.chmod(0o755)

        (root / "etc").mkdir(parents=True, exist_ok=True)
        (root / "state").mkdir(parents=True, exist_ok=True)
        (root / "lock").touch()

        script = (
            TEMPLATE.replace("__VPS_ID__", "7")
            .replace("__TOKEN__", TOKEN)
            .replace("__PANEL_URL__", "https://panel.test")
            .replace("/opt/nanmonee-node", str(root / "opt"))
            .replace("/etc/nanmonee-node", str(root / "etc"))
            .replace("/var/lib/nanmonee-node-updater", str(root / "state"))
            .replace("/run/lock/nanmonee-node-updater-install.lock", str(root / "lock"))
            .replace(
                'for unit in nanmonee-node-updater.service nanmonee-node-updater.timer; do\n'
                '    [ -f "/etc/systemd/system/$unit" ] || {',
                "for unit in nanmonee-node-updater.service nanmonee-node-updater.timer; do\n"
                f'    [ -f "{systemd}/$unit" ] || {{',
            )
            # The production script insists on root and then hands ownership to
            # root; the test runs as an ordinary user and cannot satisfy either.
            .replace('[ "$(id -u)" -eq 0 ] || { echo "请以 root 运行此脚本。" >&2; exit 1; }', ":")
            .replace("-o root -g root", "")
            # flock is Linux-only; the lock is not what this test exercises.
            .replace("flock 9", ":")
            # systemd is the one thing this test must not drive.
            .replace("systemctl daemon-reload", ":")
            .replace("systemctl enable nanmonee-node-updater.timer >/dev/null", ":")
            .replace("systemctl restart nanmonee-node-updater.timer", ":")
        )
        path = root / "install.sh"
        path.write_text(script)

        return path

    def install(self, root, **kwargs):
        return subprocess.run(["sh", "-eu", str(self.render(root, **kwargs))], capture_output=True, text=True)

    def test_install_writes_an_owner_only_config(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            result = self.install(root)
            self.assertEqual(result.returncode, 0, result.stderr)

            config = root / "etc/updater.json"
            document = json.loads(config.read_text())
            self.assertEqual(document["vps_id"], 7)
            self.assertEqual(document["token"], TOKEN)
            self.assertEqual(document["panel_url"], "https://panel.test")
            self.assertEqual(document["release_dir"], str(root / "opt"))
            self.assertEqual(document["state_dir"], str(root / "state"))
            self.assertEqual(document["timeout_seconds"], 120)
            self.assertEqual(config.stat().st_mode & 0o777, 0o400)
            self.assertEqual((root / "opt/releases").is_dir(), True)

    def test_install_is_idempotent_and_keeps_the_same_token(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            self.assertEqual(self.install(root).returncode, 0)
            first = json.loads((root / "etc/updater.json").read_text())

            self.assertEqual(self.install(root).returncode, 0)
            second = json.loads((root / "etc/updater.json").read_text())

            self.assertEqual(first, second)

    def test_install_refuses_to_run_without_the_units(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            result = self.install(root, units=("nanmonee-node-updater.service",))

            self.assertNotEqual(result.returncode, 0)
            self.assertIn("缺少", result.stderr)
            self.assertFalse((root / "etc/updater.json").exists())

    def test_install_refuses_to_run_without_the_binary(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            result = self.install(root, binary=False)

            self.assertNotEqual(result.returncode, 0)
            self.assertIn("缺少", result.stderr)
            self.assertFalse((root / "etc/updater.json").exists())

    def test_the_rendered_script_carries_the_identity_placeholders(self):
        # A placeholder left unsubstituted would hand the shell a literal
        # "__TOKEN__" and produce a config the panel can never match.
        for placeholder in ("__VPS_ID__", "__TOKEN__", "__PANEL_URL__"):
            self.assertIn(placeholder, TEMPLATE)
        rendered = TEMPLATE.replace("__VPS_ID__", "7").replace("__TOKEN__", TOKEN).replace("__PANEL_URL__", "https://panel.test")
        for placeholder in ("__VPS_ID__", "__TOKEN__", "__PANEL_URL__"):
            self.assertNotIn(placeholder, rendered)


if __name__ == "__main__":
    unittest.main()
