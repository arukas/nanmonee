#!/usr/bin/env python3
"""Measure fixed IPv4 targets on the VPS and submit a bounded snapshot."""

import argparse
import base64
from concurrent.futures import ThreadPoolExecutor
import ipaddress
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time
from urllib.error import HTTPError
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

CONFIG = "__NANMONEE_PROBE_CONFIG__"
HOPS = 24
ENV = {"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C"}


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


HTTP = build_opener(ProxyHandler({}), NoRedirect())


def run(*args, timeout):
    try:
        return subprocess.run(args, capture_output=True, text=True, timeout=timeout, env=ENV).stdout
    except (OSError, subprocess.TimeoutExpired):
        return ""


def public_ipv4(value):
    try:
        ip = ipaddress.IPv4Address(value)
    except ipaddress.AddressValueError:
        return False
    return ip.is_global and not ip.is_multicast


def ping_result(output):
    loss = re.search(r"(\d+(?:\.\d+)?)% packet loss", output)
    avg = re.search(r"= [\d.]+/([\d.]+)/[\d.]+/[\d.]+ ms", output)
    return {
        "rtt_ms": float(avg[1]) if avg else None,
        "loss": float(loss[1]) if loss else None,
    }


def trace_hops(output):
    hops = []
    for line in output.splitlines():
        match = re.match(r"^\s*(\d+)\s+(\d+(?:\.\d+){3})\s+([\d.]+) ms", line)
        if match and 1 <= int(match[1]) <= HOPS and public_ipv4(match[2]):
            hops.append({"ttl": int(match[1]), "ip": match[2], "rtt_ms": float(match[3])})
    return hops


def origin_asns(ip):
    reverse = ".".join(reversed(ip.split(".")))
    output = run("dig", "+short", "+time=1", "+tries=1", reverse + ".origin.asn.cymru.com.", "TXT", timeout=2)
    asns = []
    for line in output.splitlines():
        if "|" in line:
            asns.extend(int(n) for n in line.split("|", 1)[0].strip(' "').split()
                        if n.isascii() and n.isdecimal() and len(n) <= 10 and 0 < int(n) < 4294967295)
    return list(dict.fromkeys(asns))[:4]


def egress_ip():
    try:
        with HTTP.open("https://api.ipify.org/", timeout=5) as response:
            ip = response.read(32).decode("ascii").strip()
            return ip if public_ipv4(ip) else None
    except (OSError, UnicodeError):
        return None


def measure(target):
    ping = run("ping", "-4", "-n", "-c", "3", "-W", "2", "-w", "6", target, timeout=8)
    trace = run("traceroute", "-4", "-I", "-n", "-q", "1", "-m", str(HOPS), "-w", "1",
                target, timeout=28)
    return {"target": target, **ping_result(ping), "hops": trace_hops(trace)}


def report(config):
    sampled_at = int(time.time())
    with ThreadPoolExecutor(max_workers=8) as pool:
        egress = pool.submit(egress_ip)
        routes = dict(zip(config["targets"], pool.map(measure, config["targets"].values())))
        ips = sorted({hop["ip"] for route in routes.values() for hop in route["hops"]})
        asns = dict(zip(ips, pool.map(origin_asns, ips)))
    for route in routes.values():
        for hop in route["hops"]:
            hop["asns"] = asns[hop["ip"]]

    request = Request(config["url"], data=json.dumps({
        "sampled_at": sampled_at, "egress_ip": egress.result(), "carriers": routes,
    }).encode(), headers={
        "Authorization": "Bearer " + config["token"],
        "Content-Type": "application/json", "Accept": "application/json",
    }, method="POST")
    with HTTP.open(request, timeout=8) as response:
        if response.status != 204:
            raise OSError("Unexpected report response")
    print("VPS network snapshot uploaded.")


def write(path, content, mode):
    with tempfile.NamedTemporaryFile(dir=path.parent, delete=False) as file:
        try:
            os.fchmod(file.fileno(), mode)
            file.write(content)
            file.flush()
            os.replace(file.name, path)
        finally:
            Path(file.name).unlink(missing_ok=True)


def install(config):
    if os.geteuid() != 0:
        raise OSError("Installation requires root")
    name = f"nanmonee-network-{int(config['vps_id'])}"
    directory = Path("/etc/nanmonee-network")
    directory.mkdir(mode=0o700, exist_ok=True)
    source = directory / f"{name}.py"
    write(source, Path(__file__).read_bytes(), 0o600)
    units = Path("/etc/systemd/system")
    write(units / f"{name}.service", f"""[Unit]
Description=nanmonee VPS network probe
After=network-online.target
Wants=network-online.target

[Service]
Type=oneshot
DynamicUser=yes
LoadCredential=probe.py:{source}
ExecStart=/usr/bin/python3 -I %d/probe.py
TimeoutStartSec=75
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
CapabilityBoundingSet=CAP_NET_RAW
AmbientCapabilities=CAP_NET_RAW
""".encode(), 0o644)
    write(units / f"{name}.timer", f"""[Unit]
Description=Hourly nanmonee VPS network probe

[Timer]
OnCalendar=hourly
Persistent=true
RandomizedDelaySec=120

[Install]
WantedBy=timers.target
""".encode(), 0o644)
    for args in [("daemon-reload",), ("enable", "--now", f"{name}.timer"), ("start", "--no-block", f"{name}.service")]:
        subprocess.run(["systemctl", *args], check=True, env=ENV)
    print(f"Installed {name}.timer and started the first sample.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--install", action="store_true")
    args = parser.parse_args()
    try:
        config = json.loads(base64.b64decode(CONFIG, validate=True))
    except ValueError:
        parser.error("Download a configured probe from the VPS page.")
    missing = [name for name in ["ping", "traceroute", "dig"] if not shutil.which(name, path=ENV["PATH"])]
    if missing:
        parser.error("Missing commands: " + ", ".join(missing))
    try:
        install(config) if args.install else report(config)
    except HTTPError as error:
        print(f"VPS network report rejected (HTTP {error.code}).", file=sys.stderr)
        return 1
    except (OSError, subprocess.CalledProcessError):
        print("VPS network probe could not complete. Check network and systemd status.", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
