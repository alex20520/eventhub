#!/usr/bin/env python3
"""Статическая проверка Compose без обращения к Docker daemon и вывода секретов."""

import json
import os
from pathlib import Path
import subprocess
import sys


ROOT = Path(__file__).resolve().parents[1]
CONFIGURATIONS = {
    "app": ["docker-compose.yml", "docker-compose.app.yml"],
    "registration": ["docker-compose.test.yml", "docker-compose.registration.yml"],
    "ingress": ["docker-compose.ingress-test.yml"],
}


def main():
    environment = {
        **os.environ,
        "EVENTHUB_INGRESS_SECRET": "0" * 64,
        "EVENTHUB_FRONTEND_ENV_FILE": "./frontend/.env.example",
    }
    for label, files in CONFIGURATIONS.items():
        command = ["docker", "compose", "--env-file", ".env.example"]
        for file in files:
            command.extend(["-f", file])
        command.extend(["--profile", "*", "config", "--format", "json"])
        result = subprocess.run(
            command, cwd=ROOT, env=environment, capture_output=True, text=True, timeout=30
        )
        if result.returncode:
            # stderr Compose может содержать значения окружения; не выводим его.
            raise ValueError(f"{label}: Compose config failed (exit {result.returncode})")
        services = json.loads(result.stdout)["services"]
        for name in ("frontend", "api"):
            if services[name].get("ports"):
                raise ValueError(f"{label}: {name} must not publish host ports")
        recipients = {
            name for name, service in services.items()
            if "EVENTHUB_INGRESS_SECRET" in service.get("environment", {})
        }
        if recipients != {"frontend", "proxy"}:
            raise ValueError(f"{label}: only frontend and proxy must receive the ingress secret")
        for name in ("frontend", "proxy"):
            if services[name].get("environment", {}).get("EVENTHUB_INGRESS_SECRET") != "0" * 64:
                raise ValueError(f"{label}: {name} must receive the server ingress secret")
        if not services["proxy"].get("ports"):
            raise ValueError(f"{label}: proxy must publish the ingress port")
        print(f"PASS: {label} Compose config; private frontend/API; shared ingress secret")
    print("Static configuration only; live Nginx/Next.js/registration integration NOT RUN.")
    print("Docker lifecycle requires --isolated-docker on a dedicated host or CI.")


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, KeyError, subprocess.TimeoutExpired) as error:
        # Не включаем текст исключения, кроме наших фиксированных сообщений.
        if type(error) is ValueError and not isinstance(error, json.JSONDecodeError):
            print(f"FAIL: {error}", file=sys.stderr)
        else:
            print("FAIL: cannot validate Compose configuration; details suppressed", file=sys.stderr)
        sys.exit(1)
