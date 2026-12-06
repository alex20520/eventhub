#!/usr/bin/env python3
"""Проверка конкурирующих заявок на локальную демо-конференцию."""
import argparse
import collections
import concurrent.futures
import http.client
import json
import math
from pathlib import Path
import subprocess
import time
import uuid

ROOT = Path(__file__).resolve().parents[1]
COMPOSE = ["docker", "compose", "-f", "docker-compose.yml", "-f", "docker-compose.app.yml"]
OCCUPIED = "(status = 'confirmed' OR (status = 'pending_payment' AND hold_expires_at > now()))"


def sql(query):
    return subprocess.check_output(
        COMPOSE + ["exec", "-T", "postgres", "psql", "-XAt", "-F", "\t",
                   "-v", "ON_ERROR_STOP=1", "-U", "eventhub", "-d", "eventhub"],
        input=query, text=True, cwd=ROOT,
    ).splitlines()


def snapshot(event):
    rows = sql(f"""
        SELECT capacity, count(r.id), count(DISTINCT r.normalized_email)
        FROM event_content e LEFT JOIN registration r
          ON r.event_id = e.source_id AND {OCCUPIED}
        WHERE e.source_id = '{event}' GROUP BY capacity
    """)
    if not rows:
        raise SystemExit("Мероприятие не найдено.")
    return tuple(map(int, rows[0].split()))


def register(port, event, identity):
    email, owner, token = identity[:3]
    host = f"eventhub.127.0.0.1.nip.io:{port}"
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=30)
    body = {"eventId": event, "participants": [{"name": "Load Test", "email": email}]}
    started = time.monotonic()
    try:
        conn.request("POST", "/api/participant/registrations", json.dumps(body), {
            "Host": host, "Origin": f"http://{host}", "Content-Type": "application/json",
            "X-Participant-Owner-Id": owner, "Idempotency-Key": str(uuid.uuid4()),
            "Cookie": f"eventhub-participant-session={token}",
        })
        response = conn.getresponse()
        raw = response.read()
        label = str(response.status)
        try:
            data = json.loads(raw)
            if response.status == 201 and data["eventId"] == event and len(data["seats"]) == 1:
                label = "created"
            else:
                label += ":" + str(data["error"]["code"])
        except (ValueError, KeyError, TypeError):
            pass
    except (OSError, http.client.HTTPException) as exc:
        label = type(exc).__name__
    finally:
        conn.close()
    return label, time.monotonic() - started


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("event_id", type=int, help="числовой ID из make demo-seed")
    parser.add_argument("--users", type=int, default=5000)
    parser.add_argument("--workers", type=int, default=32)
    parser.add_argument("--last-seat", action="store_true", help="требовать одно свободное место перед стартом")
    args = parser.parse_args()
    if not 1 <= args.workers <= args.users <= 5000 or args.event_id < 1:
        parser.error("Нужны положительный ID и 1 <= workers <= users <= 5000.")
    event = str(args.event_id)
    port = int(subprocess.check_output(COMPOSE + ["port", "proxy", "80"], cwd=ROOT,
                                       text=True).splitlines()[0].rsplit(":", 1)[1])
    capacity, before, distinct = snapshot(event)
    free = capacity - before
    if args.last_seat and free != 1:
        raise SystemExit(f"Проверьте исходное состояние: вместимость {capacity}, занято {before}, свободно {free}.")

    # Короткоживущие сессии отделяют проверку записи от доставки кодов входа.
    rows = sql(f"""
        WITH candidates AS MATERIALIZED (
            SELECT u.id, normalized_email, gen_random_uuid() AS sid,
                   replace(gen_random_uuid()::text || gen_random_uuid()::text, '-', '') AS token,
                   EXISTS (SELECT FROM registration r WHERE event_id = '{event}'
                       AND r.normalized_email = u.normalized_email AND {OCCUPIED}) AS already_holds
            FROM identity_user u
            WHERE normalized_email ~ '^demo-load-[0-9]+@example[.]test$'
            ORDER BY already_holds, normalized_email LIMIT {args.users}
        ), sessions AS (
            INSERT INTO identity_session (id, user_id, token_hash, expires_at)
            SELECT sid, id, encode(sha256(convert_to(token, 'UTF8')), 'hex'), now() + interval '30 minutes'
            FROM candidates RETURNING id
        )
        SELECT normalized_email, candidates.id, token, sid, already_holds
        FROM candidates JOIN sessions ON sessions.id = sid ORDER BY already_holds, normalized_email
    """)
    identities = [row.split("\t") for row in rows]
    try:
        if len(identities) != args.users:
            raise SystemExit(f"Доступно тестовых участников: {len(identities)}, запрошено: {args.users}.")
        started = time.monotonic()
        with concurrent.futures.ThreadPoolExecutor(args.workers) as pool:
            results = list(pool.map(lambda identity: register(port, event, identity), identities))
        elapsed = time.monotonic() - started
        capacity_after, after, unique = snapshot(event)
        counts = collections.Counter(label for label, _ in results)
        latencies = sorted(duration for _, duration in results)
        new_users = sum(identity[4] == "f" for identity in identities)
        expected = min(free, new_users)
        valid_rejections = sum(
            label == "409:no_seats" or (identity[4] == "t" and label == "409:already_registered")
            for identity, (label, _) in zip(identities, results)
        )
        passed = (counts["created"] == expected and valid_rejections == args.users - expected
                  and before == distinct and before + expected == after == unique and capacity_after == capacity >= after)
        print(json.dumps({
            "passed": passed, "requests": len(results), "seconds": round(elapsed, 2),
            "responses": counts, "capacity": capacity_after, "occupied_before": before,
            "occupied_after": after, "distinct_emails_after": unique,
            "latency_ms": {f"p{p}": round(1000 * latencies[math.ceil(p * len(results) / 100) - 1])
                           for p in (50, 95, 99)},
        }, indent=2))
        return 0 if passed else 1
    finally:
        if identities:
            ids = ",".join(f"'{uuid.UUID(identity[3])}'" for identity in identities)
            sql(f"DELETE FROM identity_session WHERE id IN ({ids})")


if __name__ == "__main__":
    raise SystemExit(main())
