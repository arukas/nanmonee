#!/usr/bin/env python3
"""Execute the installer JSON/port block without modifying the host system.

The installer stays in the panel (app/Services/NodeInstallScript.php) even
though the agent moved to arukas/nanmonee-node, so this test guards the panel
side of that contract. Run it with:

    python3 -m unittest discover -s tests/Node -p 'test_*.py'
"""

import json
from pathlib import Path
import shlex
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
SOURCE = (ROOT / "app/Services/NodeInstallScript.php").read_text()
SCRIPT = SOURCE.split("$script = <<<'SH'\n", 1)[1].split("\nSH;", 1)[0]
CONFIG = {
    "control": {"listen": "__CONTROL_LISTEN__", "secret": "__CONTROL_SECRET__"},
    "panel": {"node_id": 31, "protocol": "vless", "url": "https://panel.test", "token": "test-token"},
    "traffic": {"data_dir": "/var/lib/nanmonee-node/31"},
}
BLOCK = SCRIPT[SCRIPT.index("# Re-running the script"):SCRIPT.index("install -m 0400")]
BLOCK = BLOCK.replace("__CONFIG_JSON__", json.dumps(CONFIG))


class InstallScriptTests(unittest.TestCase):
    def install(self, root):
        command = f"CONFIG_DIR={shlex.quote(str(root))}; CONFIG=$CONFIG_DIR/31.json; NODE_PORT=443; ss() {{ :; }};\n"
        return subprocess.run(["sh", "-eu", "-c", command + BLOCK + '\ncp "$tmp" "$CONFIG"'], capture_output=True, text=True)

    def check_control(self, secret):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            path = root / "31.json"
            (root / "stopped.json").write_text('{"control":{"listen":"127.0.0.1:39480"}}')
            if secret is not None:
                path.write_text(json.dumps({"control": {"listen": "127.0.0.1:39500", "secret": secret}}))
            control = None
            for _ in range(2):
                result = self.install(root)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout, "")
                config = json.loads(path.read_text())
                self.assertEqual(config["panel"], CONFIG["panel"])
                self.assertEqual(config["control"]["listen"], "127.0.0.1:39481" if secret is None else "127.0.0.1:39500")
                if control is not None:
                    self.assertEqual(config["control"], control)
                if secret is None:
                    self.assertRegex(config["control"]["secret"], r"^[0-9a-f]{64}$")
                else:
                    self.assertEqual(config["control"]["secret"], secret)
                control = config["control"]

    def test_first_install_generates_and_then_preserves_the_identity(self):
        self.check_control(None)

    def test_reinstall_preserves_hex_secrets(self):
        self.check_control("a" * 64)

    def test_reinstall_preserves_ampersands(self):
        self.check_control("a" * 32 + "&")

    def test_reinstall_preserves_slashes(self):
        self.check_control("a" * 32 + "/")

    def test_reinstall_preserves_json_escapes_and_shell_characters(self):
        self.check_control("a" * 32 + '\\"$`&/')

    def test_invalid_existing_json_is_not_overwritten(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            path = root / "31.json"
            path.write_text("invalid JSON")
            self.assertNotEqual(self.install(root).returncode, 0)
            self.assertEqual(path.read_text(), "invalid JSON")


if __name__ == "__main__":
    unittest.main()
