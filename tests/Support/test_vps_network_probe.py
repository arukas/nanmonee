import importlib.util
from pathlib import Path
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location(
    "probe", Path(__file__).resolve().parents[2] / "resources/deploy/vps-network-probe.py")
probe = importlib.util.module_from_spec(spec)
spec.loader.exec_module(probe)


class ProbeParsingTest(unittest.TestCase):
    def test_ping_does_not_use_hop_time_as_target_rtt(self):
        self.assertEqual(probe.ping_result("3 packets transmitted, 0 received, 100% packet loss"),
                         {"rtt_ms": None, "loss": 100})
        self.assertEqual(probe.ping_result("3 packets transmitted, 2 received, 33.3333% packet loss\n"
                                          "rtt min/avg/max/mdev = 3.0/4.0/5.0/1.0 ms"),
                         {"rtt_ms": 4, "loss": 33.3333})

    def test_hops_keep_ttl_gaps_and_exclude_non_public_addresses(self):
        hops = probe.trace_hops("traceroute to target\n"
                                " 1  10.0.0.1  0.1 ms\n"
                                " 2  *\n"
                                " 3  154.54.28.197  18.1 ms\n"
                                " 4  224.0.0.1  19.0 ms")
        self.assertEqual(hops, [{"ttl": 3, "ip": "154.54.28.197", "rtt_ms": 18.1}])

    def test_asn_lookup_keeps_multi_origin_answers(self):
        with patch.object(probe, "run", return_value='"174 3356 | 8.8.8.0/24 | US"\n"3356 | other"\n'):
            self.assertEqual(probe.origin_asns("8.8.8.8"), [174, 3356])
