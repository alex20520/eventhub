import importlib.util
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import sys
import tempfile
import textwrap
import unittest


REPO_ROOT = Path(__file__).resolve().parents[2]
REAL_BASH = shutil.which("bash") or "/bin/bash"
YAML_AVAILABLE = importlib.util.find_spec("yaml") is not None
COMPOSE_ACTIONS = {"up", "down", "exec", "stop", "start", "kill"}


class DeliveryLifecycleTests(unittest.TestCase):
    def setUp(self):
        self.temporary_directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary_directory.cleanup)
        self.root = Path(self.temporary_directory.name)
        self.sandbox = self.root / "repo"
        scripts = self.sandbox / "scripts"
        scripts.mkdir(parents=True)
        for name in ("check-event-delivery.sh", "run-change-tests.sh"):
            shutil.copy2(REPO_ROOT / "scripts" / name, scripts / name)
        shutil.copy2(REPO_ROOT / "docker-compose.test.yml", self.sandbox / "docker-compose.test.yml")
        self.bin = self.root / "bin"
        self.bin.mkdir()
        self.fake_tmp = self.root / "tmp"
        self.fake_tmp.mkdir()
        self._write_fake_executables()

    def _write_executable(self, name, source):
        path = self.bin / name
        path.write_text(
            f"#!{sys.executable}\n" + textwrap.dedent(source).lstrip(),
            encoding="ascii",
        )
        path.chmod(0o755)

    def _write_fake_executables(self):
        self._write_executable(
            "docker",
            r'''
import base64
import json
import os
from pathlib import Path
import signal
import sys


args = sys.argv[1:]
log_path = Path(os.environ["FAKE_DOCKER_LOG"])
records = []
if log_path.exists():
    records = [json.loads(line) for line in log_path.read_text(encoding="utf-8").splitlines()]
record = {
    "argv": args,
    "project": os.environ.get("EVENTHUB_TEST_PROJECT"),
    "network": os.environ.get("EVENTHUB_TEST_NETWORK"),
}
with log_path.open("a", encoding="utf-8") as stream:
    stream.write(json.dumps(record, ensure_ascii=True) + "\n")

actions = {"up", "down", "exec", "stop", "start", "kill"}
action = next((argument for argument in args if argument in actions), "")
up_number = sum(
    1 for item in records + [record]
    if next((argument for argument in item["argv"] if argument in actions), "") == "up"
)
mode = os.environ.get("FAKE_DOCKER_MODE", "success")

if action == "down" and mode in {"up-and-cleanup-failure", "cleanup-failure"}:
    sys.exit(17)
if action == "up" and up_number == 1 and mode in {"up-failure", "up-and-cleanup-failure"}:
    sys.exit(23)
if action == "up" and up_number == 2 and mode == "bootstrap-up-failure":
    sys.exit(29)
if action == "exec" and mode == "exec-failure":
    sys.exit(41)
if action == "exec" and mode in {"sigterm", "sigint"}:
    os.kill(os.getppid(), signal.SIGTERM if mode == "sigterm" else signal.SIGINT)
    sys.exit(0)

state_path = Path(os.environ["FAKE_DOCKER_STATE"])
if state_path.exists():
    state = json.loads(state_path.read_text(encoding="utf-8"))
else:
    state = {"last_id": 10, "speaker": "", "venue": ""}


def save_state():
    state_path.write_text(json.dumps(state, ensure_ascii=True), encoding="utf-8")


if action == "exec":
    command = args[args.index("exec") + 1:]
    joined = " ".join(command)
    if "ui-admin-check.php show" in joined:
        print("capacity=100 version=1")
    elif "ui-admin-check.php save-capacity" in joined:
        print("element=42 version=2")
    elif "delivery-probe.php get speaker" in joined:
        print(json.dumps({"value": "c3BlYWtlcg==", "sourceIds": ["11", "12"]}))
    elif "delivery-probe.php get venue" in joined:
        print(json.dumps({"value": "dmVudWU=", "sourceIds": ["21"]}))
    elif "delivery-probe.php last-id" in joined:
        print(state["last_id"])
    elif "delivery-probe.php set speaker" in joined:
        state["speaker"] = base64.b64decode(command[-1]).decode("utf-8")
        state["last_id"] += 1
        save_state()
    elif "delivery-probe.php set venue" in joined:
        state["venue"] = base64.b64decode(command[-1]).decode("utf-8")
        save_state()
    elif "curl" in command:
        if "--write-out" in command:
            print("404", end="")
        elif any("http://api:" in argument for argument in command):
            print(json.dumps({"event": {"capacity": 57}}))
        elif any("http://proxy/" in argument for argument in command):
            print(state["speaker"] + " " + state["venue"])
    elif "psql" in command:
        if "SELECT source_id FROM bitrix_import_job" in joined:
            print("42")
        elif "SELECT COUNT(*)" in joined:
            print("1")

sys.exit(0)
''',
        )
        self._write_executable(
            "bash",
            r'''
import json
import os
from pathlib import Path
import sys


record = {
    "argv": sys.argv[1:],
    "project": os.environ.get("EVENTHUB_TEST_PROJECT"),
    "network": os.environ.get("EVENTHUB_TEST_NETWORK"),
    "external_cleanup": os.environ.get("EVENTHUB_TEST_EXTERNAL_CLEANUP"),
}
with Path(os.environ["FAKE_BASH_LOG"]).open("a", encoding="utf-8") as stream:
    stream.write(json.dumps(record, ensure_ascii=True) + "\n")

if (
    os.environ.get("FAKE_BASH_MODE") == "bootstrap-success"
    and sys.argv[1:]
    and Path(sys.argv[1]).name == "run-change-tests.sh"
):
    sys.exit(0)

real_bash = os.environ["REAL_BASH"]
os.execv(real_bash, [real_bash] + sys.argv[1:])
''',
        )
        self._write_executable(
            "jq",
            r'''
import json
import sys


args = sys.argv[1:]
filter_expression = args[-1]
document = json.load(sys.stdin)
if filter_expression == ".event.capacity == $capacity":
    expected = json.loads(args[args.index("--argjson") + 2])
    sys.exit(0 if document["event"]["capacity"] == expected else 1)
if filter_expression == ".value":
    value = document["value"]
    print(value)
    sys.exit(0 if value is not None else 1)
if filter_expression == ".sourceIds[]":
    for source_id in document["sourceIds"]:
        print(source_id)
    sys.exit(0)
sys.exit(1)
''',
        )
        self._write_executable(
            "mktemp",
            r'''
import os
import tempfile


descriptor, path = tempfile.mkstemp(prefix="eventhub-delivery-lock.", dir=os.environ["FAKE_TMP_DIR"])
os.close(descriptor)
print(path)
''',
        )

    def run_delivery(self, name, docker_mode, bash_mode="exec", extra_env=None,
                     script="scripts/check-event-delivery.sh"):
        environment = os.environ.copy()
        environment.pop("EVENTHUB_TEST_PROJECT", None)
        environment.pop("EVENTHUB_TEST_NETWORK", None)
        environment.pop("EVENTHUB_TEST_EXTERNAL_CLEANUP", None)
        environment.update(
            {
                "PATH": str(self.bin) + os.pathsep + environment.get("PATH", ""),
                "REAL_BASH": REAL_BASH,
                "FAKE_DOCKER_LOG": str(self.root / f"{name}-docker.jsonl"),
                "FAKE_BASH_LOG": str(self.root / f"{name}-bash.jsonl"),
                "FAKE_DOCKER_STATE": str(self.root / f"{name}-state.json"),
                "FAKE_DOCKER_MODE": docker_mode,
                "FAKE_BASH_MODE": bash_mode,
                "FAKE_TMP_DIR": str(self.fake_tmp),
                "DELIVERY_CHECK_TIMEOUT_SECONDS": "2",
                "DELIVERY_CRASH_TIMEOUT_SECONDS": "2",
            }
        )
        if extra_env:
            environment.update(extra_env)
        return subprocess.run(
            [REAL_BASH, script],
            cwd=self.sandbox,
            env=environment,
            text=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            timeout=20,
            check=False,
        )

    def read_log(self, name, kind="docker"):
        path = self.root / f"{name}-{kind}.jsonl"
        if not path.exists():
            return []
        return [json.loads(line) for line in path.read_text(encoding="utf-8").splitlines()]

    @staticmethod
    def action(record):
        return next((argument for argument in record["argv"] if argument in COMPOSE_ACTIONS), "")

    @staticmethod
    def compose_project(record):
        arguments = record["argv"]
        return arguments[arguments.index("-p") + 1]

    def records_for(self, records, action):
        return [record for record in records if self.action(record) == action]

    def assert_cleanup(self, records, project, network):
        downs = self.records_for(records, "down")
        self.assertEqual(1, len(downs), downs)
        down = downs[0]
        self.assertEqual(project, self.compose_project(down))
        self.assertEqual(project, down["project"])
        self.assertEqual(network, down["network"])
        self.assertIn("--volumes", down["argv"])
        self.assertIn("--remove-orphans", down["argv"])
        profiles = [
            down["argv"][index + 1]
            for index, argument in enumerate(down["argv"][:-1])
            if argument == "--profile"
        ]
        self.assertIn("reconcile", profiles)
        self.assertEqual(down, records[-1])
        return down

    def assert_identity(self, record):
        project = self.compose_project(record)
        network = record["network"]
        self.assertTrue(project)
        self.assertTrue(network)
        self.assertEqual(project, record["project"])
        return project, network

    def assert_no_worker_start(self, records):
        self.assertEqual([], self.records_for(records, "start"))

    def test_initial_up_failure_cleans_up_same_project_and_network(self):
        result = self.run_delivery("initial-up", "up-failure")

        self.assertEqual(23, result.returncode, result.stderr)
        records = self.read_log("initial-up")
        initial_up = self.records_for(records, "up")[0]
        project, network = self.assert_identity(initial_up)
        self.assert_cleanup(records, project, network)
        self.assert_no_worker_start(records)

    def test_invocations_own_distinct_project_and_network(self):
        caller_identity = {
            "EVENTHUB_TEST_PROJECT": "caller-project",
            "EVENTHUB_TEST_NETWORK": "caller-network",
        }
        first_result = self.run_delivery("first", "exec-failure", extra_env=caller_identity)
        second_result = self.run_delivery("second", "exec-failure", extra_env=caller_identity)

        self.assertNotEqual(0, first_result.returncode)
        self.assertNotEqual(0, second_result.returncode)
        identities = []
        for name in ("first", "second"):
            records = self.read_log(name)
            project, network = self.assert_identity(self.records_for(records, "up")[0])
            self.assertNotEqual("caller-project", project)
            self.assertNotEqual("caller-network", network)
            self.assert_cleanup(records, project, network)
            self.assert_no_worker_start(records)
            identities.append((project, network))
        self.assertNotEqual(identities[0][0], identities[1][0])
        self.assertNotEqual(identities[0][1], identities[1][1])

    def test_sigterm_during_early_exec_cleans_up_and_returns_143(self):
        result = self.run_delivery("sigterm", "sigterm")

        self.assertEqual(128 + signal.SIGTERM, result.returncode, result.stderr)
        records = self.read_log("sigterm")
        project, network = self.assert_identity(self.records_for(records, "up")[0])
        self.assert_cleanup(records, project, network)
        self.assert_no_worker_start(records)

    def test_cleanup_failure_does_not_mask_initial_up_failure(self):
        result = self.run_delivery("both-fail", "up-and-cleanup-failure")

        self.assertEqual(23, result.returncode, result.stderr)
        records = self.read_log("both-fail")
        project, network = self.assert_identity(self.records_for(records, "up")[0])
        self.assert_cleanup(records, project, network)
        self.assert_no_worker_start(records)

    def test_bootstrap_uses_exported_identity_and_failure_cleans_up(self):
        result = self.run_delivery("bootstrap", "bootstrap-up-failure")

        self.assertNotEqual(0, result.returncode)
        records = self.read_log("bootstrap")
        ups = self.records_for(records, "up")
        self.assertGreaterEqual(len(ups), 2, records)
        project, network = self.assert_identity(ups[0])
        self.assertEqual(project, self.compose_project(ups[1]))
        self.assertEqual(project, ups[1]["project"])
        self.assertEqual(network, ups[1]["network"])
        bootstrap_calls = [
            record for record in self.read_log("bootstrap", "bash")
            if record["argv"] == ["scripts/run-change-tests.sh"]
        ]
        self.assertEqual(1, len(bootstrap_calls), bootstrap_calls)
        self.assertEqual(project, bootstrap_calls[0]["project"])
        self.assertEqual(network, bootstrap_calls[0]["network"])
        self.assertEqual("1", bootstrap_calls[0]["external_cleanup"])
        self.assert_cleanup(records, project, network)
        self.assert_no_worker_start(records)

    def test_cleanup_failure_is_exposed_after_successful_scenario(self):
        result = self.run_delivery(
            "successful-scenario",
            "cleanup-failure",
            bash_mode="bootstrap-success",
        )

        self.assertEqual(17, result.returncode, result.stderr)
        records = self.read_log("successful-scenario")
        project, network = self.assert_identity(self.records_for(records, "up")[0])
        self.assertTrue(any("unpublish" in record["argv"] for record in records))
        self.assertTrue(
            any(self.action(record) == "kill" and "event-import-worker" in record["argv"] for record in records)
        )
        self.assertTrue(
            any(self.action(record) == "up" and "event-reconcile" in record["argv"] for record in records)
        )
        final_reconcile_stop = max(
            index for index, record in enumerate(records)
            if self.action(record) == "stop" and "event-reconcile" in record["argv"]
        )
        self.assertFalse(
            any(self.action(record) == "start" for record in records[final_reconcile_stop + 1:])
        )
        self.assert_cleanup(records, project, network)

    @unittest.skipUnless(YAML_AVAILABLE, "A structured YAML parser is not available")
    def test_delivery_workers_retry_only_three_failures(self):
        import yaml

        for filename, services in (
            ("docker-compose.test.yml", ("email-worker", "bitrix-delivery", "event-import-worker")),
            ("docker-compose.app.yml", ("email-worker", "bitrix-delivery", "event-import-worker", "event-reconcile")),
        ):
            document = yaml.safe_load((REPO_ROOT / filename).read_text(encoding="utf-8"))
            for service in services:
                with self.subTest(filename=filename, service=service):
                    self.assertEqual("on-failure:3", document["services"][service]["restart"])

    def test_standalone_up_failure_cleans_up_without_deleting_volumes(self):
        result = self.run_delivery("standalone-up", "up-failure", script="scripts/run-change-tests.sh")

        self.assertEqual(23, result.returncode, result.stderr)
        records = self.read_log("standalone-up")
        self.assertEqual(["up", "down"], [self.action(record) for record in records])
        down = records[-1]
        self.assertEqual("eventhub-ecr-test", self.compose_project(down))
        self.assertEqual("eventhub-ecr-test", down["network"])
        self.assertIn("--remove-orphans", down["argv"])
        self.assertIn("*", down["argv"])
        self.assertNotIn("--volumes", down["argv"])
        self.assertNotIn("-v", down["argv"])

    def test_standalone_cleanup_failure_preserves_initial_error(self):
        result = self.run_delivery("standalone-both", "up-and-cleanup-failure", script="scripts/run-change-tests.sh")

        self.assertEqual(23, result.returncode, result.stderr)
        self.assertIn("FAIL: cleanup of eventhub-ecr-test (exit 17)", result.stdout + result.stderr)
        self.assertEqual(["up", "down"], [self.action(record) for record in self.read_log("standalone-both")])

    def test_standalone_signals_clean_up_and_preserve_signal_status(self):
        for mode, status in (("sigterm", 143), ("sigint", 130)):
            with self.subTest(mode=mode):
                result = self.run_delivery(mode, mode, script="scripts/run-change-tests.sh")

                self.assertEqual(status, result.returncode, result.stderr)
                records = self.read_log(mode)
                self.assertEqual("down", self.action(records[-1]))
                self.assertEqual(1, len(self.records_for(records, "down")))

    def test_standalone_preparation_failure_cleans_up_custom_project(self):
        result = self.run_delivery(
            "standalone-exec", "exec-failure", script="scripts/run-change-tests.sh",
            extra_env={"EVENTHUB_TEST_PROJECT": "custom-project", "EVENTHUB_TEST_NETWORK": "custom-network"},
        )

        self.assertEqual(1, result.returncode, result.stderr)
        records = self.read_log("standalone-exec")
        downs = self.records_for(records, "down")
        self.assertEqual(1, len(downs))
        self.assertEqual("custom-project", self.compose_project(downs[0]))
        self.assertEqual("custom-network", downs[0]["network"])
        self.assertEqual(downs[0], records[-1])

    def test_standalone_preparation_reuses_cached_pinned_archive(self):
        archive = self.sandbox / ".cache" / "bitrix-standard.tar.gz"
        archive.parent.mkdir()
        archive.write_bytes(b"fixture archive; the real prepare script checks its hash")

        result = self.run_delivery(
            "cached-archive", "exec-failure", script="scripts/run-change-tests.sh",
        )

        self.assertEqual(1, result.returncode, result.stderr)
        records = self.read_log("cached-archive")
        copies = [record for record in records if "cp" in record["argv"]]
        self.assertEqual(1, len(copies), records)
        self.assertEqual(
            ["cp", ".cache/bitrix-standard.tar.gz", "bitrix:/tmp/eventhub-bitrix-standard.tar.gz"],
            copies[0]["argv"][-3:],
        )
        preparations = [
            record for record in records if "/opt/eventhub/prepare.sh" in record["argv"]
        ]
        self.assertEqual(1, len(preparations))
        self.assertLess(records.index(copies[0]), records.index(preparations[0]))
        self.assertEqual("down", self.action(records[-1]))

    @unittest.skipUnless(YAML_AVAILABLE, "A structured YAML parser is not available")
    def test_compose_networks_allow_docker_to_allocate_addresses(self):
        import yaml

        base = yaml.safe_load((REPO_ROOT / "docker-compose.yml").read_text(encoding="utf-8"))
        app = yaml.safe_load((REPO_ROOT / "docker-compose.app.yml").read_text(encoding="utf-8"))
        self.assertNotIn("ipam", base["networks"]["default"])
        self.assertNotIn("ipam", app["networks"]["default"])
        self.assertNotIn("networks", app["services"]["proxy"])
        self.assertEqual("proxy,frontend", app["services"]["api"]["environment"]["TRUSTED_PROXY_HOST"])


if __name__ == "__main__":
    unittest.main()
