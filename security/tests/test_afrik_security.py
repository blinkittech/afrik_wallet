import json
import importlib.util
import unittest
import sys
from pathlib import Path

MODULE_PATH = Path(__file__).parents[1] / "afrik_security.py"
spec = importlib.util.spec_from_file_location("afrik_security", MODULE_PATH)
module = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = module
spec.loader.exec_module(module)

class SecurityPolicyTests(unittest.TestCase):
    def test_public_auth_allowlist_is_explicit(self):
        self.assertIn("api/auth/login", module.PUBLIC_AUTH_ROUTES)
        self.assertNotIn("api/auth/me", module.PUBLIC_AUTH_ROUTES)

    def test_admin_permission_exception_is_only_self_permissions(self):
        self.assertEqual(module.ADMIN_PERMISSION_EXCEPTIONS, {"api/admin/me/permissions"})

    def test_probe_paths_are_read_only_get_targets(self):
        self.assertTrue(all(path.startswith("/api/") for path in module.PROBE_PATHS))
        self.assertEqual(len(module.PROBE_PATHS), 4)

    def test_log_patterns_do_not_require_raw_log_output(self):
        self.assertTrue(any(label == "HIGH" for label, _, _ in module.LOG_PATTERNS))


class ReleaseHygieneTests(unittest.TestCase):
    def test_release_packager_excludes_runtime_data(self):
        packager_path = Path(__file__).parents[1] / "package_release.py"
        packager_spec = importlib.util.spec_from_file_location("afrik_packager", packager_path)
        packager = importlib.util.module_from_spec(packager_spec)
        sys.modules[packager_spec.name] = packager
        packager_spec.loader.exec_module(packager)
        self.assertTrue(packager.should_exclude(Path("storage/logs/laravel.log"), Path("storage/logs/laravel.log")))
        self.assertTrue(packager.should_exclude(Path("storage/app/private/backup/.env"), Path("storage/app/private/backup/.env")))
        self.assertTrue(packager.should_exclude(Path("storage/app/private/old-backup/.gitignore"), Path("storage/app/private/old-backup/.gitignore")))
        self.assertFalse(packager.should_exclude(Path("storage/app/private/.gitignore"), Path("storage/app/private/.gitignore")))
        self.assertTrue(packager.should_exclude(Path(".env"), Path(".env")))
        self.assertFalse(packager.should_exclude(Path(".env.example"), Path(".env.example")))
        self.assertFalse(packager.should_exclude(Path("routes/api.php"), Path("routes/api.php")))

    def test_route_baseline_matches_documented_snapshot(self):
        baseline = json.loads((Path(__file__).parents[1] / "route_baseline.json").read_text())
        self.assertEqual(baseline["route_count"], 183)
        self.assertEqual(len(baseline["routes"]), 183)
        self.assertEqual(sum(1 for route in baseline["routes"] if route["uri"].startswith("api/")), 180)
        provider_webhook = next(
            route for route in baseline["routes"]
            if route["uri"] == "api/webhooks/{providerIdentifier}/btc-mobile-money"
        )
        self.assertIn("throttle:300,1", provider_webhook["middleware"])

class ApplicationSecurityTests(unittest.TestCase):
    def test_current_source_has_targeted_authentication_rate_limits(self):
        project_root = Path(__file__).parents[2]
        audit = module.Audit(project_root)
        audit.check_security_invariants()
        codes = {finding.code for finding in audit.findings}
        self.assertNotIn("AUTH-001", codes)
        self.assertNotIn("AUTH-003", codes)


class HostAuditTests(unittest.TestCase):
    def test_sensitive_wildcard_listener_parser(self):
        host_path = Path(__file__).parents[1] / "host_audit.py"
        host_spec = importlib.util.spec_from_file_location("afrik_host_audit", host_path)
        host_module = importlib.util.module_from_spec(host_spec)
        sys.modules[host_spec.name] = host_module
        host_spec.loader.exec_module(host_module)
        parsed = host_module.parse_listeners("LISTEN 0 128 0.0.0.0:5432 0.0.0.0:*\nLISTEN 0 128 127.0.0.1:8332 0.0.0.0:*")
        self.assertEqual([x[0] for x in parsed], ["5432"])

if __name__ == "__main__":
    unittest.main()
