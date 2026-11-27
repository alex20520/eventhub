#!/usr/bin/env python3
"""Real CMS forms -> delivery workers -> PostgreSQL -> public API and SSR."""

import copy
import json
import subprocess
import sys
import time
from urllib.parse import urlencode


class Acceptance:
    def __init__(self, project, token, limit):
        self.compose = [
            "docker", "compose", "-p", project, "-f", "docker-compose.test.yml",
            "--profile", "delivery",
        ]
        self.token = token
        self.limit = int(limit)
        self.state = self.probe("begin")
        self.originals = self.state["snapshots"]
        self.event_id = str(self.state["contexts"]["event"]["id"])
        self.speaker_id = str(self.state["contexts"]["speaker"]["id"])
        self.venue_id = str(self.state["contexts"]["venue"]["id"])
        self.published = [e["sourceId"] for e in self.originals if e["published"]]
        self.control = next(e for e in self.originals if e["sourceId"] == self.event_id)

    def command(self, args, payload=None):
        result = subprocess.run(
            self.compose + args, input=None if payload is None else json.dumps(payload),
            text=True, capture_output=True, check=True, timeout=180,
        )
        return json.loads(result.stdout)

    def probe(self, command, payload=None):
        return self.command([
            "exec", "-T", "bitrix", "php",
            "/opt/eventhub/acceptance/programme-delivery-probe.php",
            command, self.token,
        ], payload)

    def edit(self, kind="event", **changes):
        return self.probe("edit", {"kind": kind, **changes})

    def requests(self):
        requests = {}
        for locale in ("ru", "en"):
            prefix = "/en" if locale == "en" else ""
            for source_id in self.published:
                requests[f"api:{locale}:{source_id}"] = {
                    "url": f"http://api:8000/api/v1/events/{source_id}?locale={locale}",
                }
                requests[f"html:{locale}:{source_id}"] = {
                    "url": f"http://frontend:3000{prefix}/events/{source_id}", "html": True,
                }
            requests[f"catalog:{locale}"] = {
                "url": f"http://api:8000/api/v1/events?locale={locale}&page_size=100",
            }
            requests[f"affiche:{locale}"] = {
                "url": f"http://frontend:3000{prefix}/affiche", "html": True,
            }
            for event in self.originals:
                if event["published"]:
                    continue
                source_id = event["sourceId"]
                requests[f"hidden-api:{locale}:{source_id}"] = {
                    "url": f"http://api:8000/api/v1/events/{source_id}?locale={locale}",
                }
                requests[f"hidden-html:{locale}:{source_id}"] = {
                    "url": f"http://frontend:3000{prefix}/events/{source_id}", "html": True,
                }
        return requests

    def read(self, requests=None, timeout=15):
        return self.probe("read", {"requests": requests or self.requests(), "timeout": timeout})

    def wait(self, label, started, assertion):
        last_error = None
        while time.monotonic() - started < self.limit:
            try:
                data = self.read()
                assertion(data)
                elapsed = time.monotonic() - started
                assert elapsed <= self.limit, f"{elapsed:.2f}s exceeds {self.limit}s"
                print(f"PASS: {label} ({elapsed:.2f}s)", flush=True)
                return data
            except (AssertionError, KeyError, IndexError) as error:
                last_error = error
                time.sleep(0.5)
        raise AssertionError(f"{label}: not delivered within {self.limit}s: {last_error}")

    def event(self, data, locale, source_id=None):
        response = data[f"api:{locale}:{source_id or self.event_id}"]
        assert response["status"] == 200, response
        return response["data"]["event"]

    def html(self, data, locale, source_id=None):
        response = data[f"html:{locale}:{source_id or self.event_id}"]
        assert response["status"] == 200, response
        return response["data"]

    def card(self, data, locale):
        return data[f"affiche:{locale}"]["data"]["cards"][self.event_id]

    def raw(self):
        sql = """
            SELECT json_build_object(
                'speakers', (SELECT json_agg(s ORDER BY source_id) FROM speaker s),
                'venues', (SELECT json_agg(v ORDER BY source_id) FROM venue v),
                'translations', (SELECT json_agg(t ORDER BY event_id, locale) FROM event_translation t),
                'events', (SELECT json_agg(e ORDER BY source_id) FROM event_content e)
            )
        """
        return self.command([
            "exec", "-T", "postgres", "psql", "-U", "eventhub", "-d", "eventhub",
            "-At", "-c", sql,
        ])

    def assert_same_schema(self, data):
        def shape(value):
            if isinstance(value, dict):
                return {key: shape(child) for key, child in value.items()}
            if isinstance(value, list):
                return [shape(child) for child in value]
            return None

        for source_id in self.published:
            ru = self.event(data, "ru", source_id)
            en = self.event(data, "en", source_id)
            assert shape(ru) == shape(en), "RU/EN keys differ"
            forbidden = {"titleEn", "descriptionEn", "bioRu", "bioEn", "nameEn", "addressEn", "translations", "programme"}

            def no_duplicates(value):
                if isinstance(value, dict):
                    assert not forbidden.intersection(value), value.keys()
                    for child in value.values():
                        no_duplicates(child)
                elif isinstance(value, list):
                    for child in value:
                        no_duplicates(child)

            no_duplicates(ru)
            no_duplicates(en)

    def programme(self):
        items = copy.deepcopy(self.control["programmeItems"])
        assert len(items) >= 3, "Fresh seed must provide ordered programme examples"
        original_title = items[0]["translations"]["ru"]["title"]
        items[0]["translations"]["ru"]["description"] = f"RU description {self.token}"
        items[0]["translations"].setdefault("en", {})["description"] = f"EN description {self.token}"

        def matches(expected):
            def check(data):
                for locale in ("ru", "en"):
                    event = self.event(data, locale)
                    assert [i["id"] for i in event["programmeItems"]] == [i["id"] for i in expected]
                    html = self.html(data, locale)
                    descriptions = []
                    for source, public in zip(expected, event["programmeItems"]):
                        for field in ("title", "description"):
                            value = source["translations"].get(locale, {}).get(field)
                            if value is None:
                                value = source["translations"]["ru"][field]
                            assert public[field] == value, (field, public, value)
                        if public["description"]:
                            descriptions.append(public["description"])
                    assert html["programmeDescriptions"] == descriptions, html
                    for index, public in enumerate(event["programmeItems"]):
                        assert public["title"] in html["programme"][index], html
                self.assert_same_schema(data)
            return check

        started = time.monotonic()
        exported = self.edit(programmeItems=items)
        assert next(e for e in exported if e["sourceId"] == self.event_id)["programmeItems"][0]["translations"]["ru"]["title"] == original_title
        self.wait("description-only programme edit, independent RU/EN API and SSR", started, matches(items))
        items = [items[2], items[0], items[1]]
        started = time.monotonic()
        self.edit(programmeItems=items)
        self.wait("editorial reorder keeps IDs and order in RU/EN API and SSR", started, matches(items))
        items.pop(1)
        started = time.monotonic()
        self.edit(programmeItems=items)
        self.wait("programme deletion on the same source reaches RU/EN API and SSR", started, matches(items))

    def classification(self):
        previous = self.control
        started = time.monotonic()
        self.edit(properties={"CITY_CODE": "online", "TOPIC_CODE": "design"})

        def check(data):
            for locale, city, topic in (("ru", "Онлайн", "Дизайн"), ("en", "Online", "Design")):
                event = self.event(data, locale)
                assert event["city"] == {"code": "online", "name": city}, event["city"]
                assert event["topic"] == {"code": "design", "name": topic}, event["topic"]
                assert self.html(data, locale)["classification"] == [topic, city]
                assert self.card(data, locale)["classification"] == [f"{city} · {topic}"]
                catalog = data[f"catalog:{locale}"]["data"]
                assert {"code": "online", "name": city} in catalog["filters"]["cities"]
                assert {"code": "design", "name": topic} in catalog["filters"]["topics"]
                options = data[f"affiche:{locale}"]["data"]["options"]
                assert options["city"]["online"] == city
                assert options["topic"]["design"] == topic
            for key, value in (("city", "online"), ("topic", "design")):
                requests = {
                    "new": {"url": "http://api:8000/api/v1/events?" + urlencode({key: value})},
                    "old": {"url": "http://api:8000/api/v1/events?" + urlencode({key: previous[f"{key}Code"]})},
                }
                filtered = self.read(requests)
                assert self.event_id in [e["sourceId"] for e in filtered["new"]["data"]["items"]]
                assert self.event_id not in [e["sourceId"] for e in filtered["old"]["data"]["items"]]

        self.wait("city/topic codes, labels, cards, headers, options and actual filtering", started, check)

    def texts(self):
        for field, control, public in (("summary", "PREVIEW_TEXT", "description"), ("body", "DETAIL_TEXT", "body")):
            markers = {locale: f"{locale} independent {field} {self.token}" for locale in ("ru", "en")}
            before = self.read()
            started = time.monotonic()
            self.edit(fields={control: markers["ru"]})
            prop = "PREVIEW_TEXT_EN" if field == "summary" else "DESCRIPTION_EN"
            self.edit(properties={prop: markers["en"], f"{prop}_INHERIT": "N"})

            def check(data):
                for locale in ("ru", "en"):
                    event = self.event(data, locale)
                    assert event[public] == markers[locale], (public, event[public])
                    untouched = "body" if public == "description" else "description"
                    assert event[untouched] == self.event(before, locale)[untouched]
                    html = self.html(data, locale)
                    assert html["lead"] == ([event["description"]] if event["description"] else [])
                    assert html["body"] == ([event["body"]] if event["body"] else [])
                    card = self.card(data, locale)
                    assert card["description"] == [event["description"]]
                    catalog_event = next(e for e in data[f"catalog:{locale}"]["data"]["items"] if e["sourceId"] == self.event_id)
                    assert catalog_event["description"] == event["description"]
                    assert "body" not in catalog_event
                    assert markers[locale] not in card["description"] if public == "body" else True
                self.assert_same_schema(data)

            self.wait(f"independent {field}, placement and identical RU/EN keys", started, check)

    def timing(self):
        before = self.read()
        expected = {
            "ru": {"range": "18:00–22:00", "duration": "4 ч"},
            "en": {"range": "18:00–22:00", "duration": "4 h"},
        }
        for value in ("2026-12-15T22:00:00+03:00", ""):
            started = time.monotonic()
            self.edit(properties={"ENDS_AT": value})

            def check(data):
                for locale in ("ru", "en"):
                    event = self.event(data, locale)
                    assert event["endsAt"] == (value or None), event["endsAt"]
                    for field in ("startsAt", "programmeItems"):
                        assert event[field] == self.event(before, locale)[field], field
                    html = self.html(data, locale)
                    assert html["interval"] == [expected[locale]["range"] if value else "18:00"], html["interval"]
                    assert html["duration"] == ([expected[locale]["duration"]] if value else []), html["duration"]
                    catalog_event = next(e for e in data[f"catalog:{locale}"]["data"]["items"] if e["sourceId"] == self.event_id)
                    assert catalog_event["endsAt"] == (value or None)

            self.wait("end-only edit with derived duration" if value else "clear end without inferred duration", started, check)

    def related(self):
        other_id = next(i for i in self.published if i != self.event_id)
        started = time.monotonic()
        self.edit(kind=f"event:{other_id}", properties={"VENUE": self.venue_id})
        self.wait("two published events share the control venue", started, lambda data: self.assert_venue_link(data, other_id))
        before = self.read()
        event_properties = {
            e["sourceId"]: {k: v for k, v in e.items() if k not in ("sourceVersion", "speakers", "venue")}
            for e in before["snapshots"]
        }
        own = {
            "nameEn": f"Speaker EN {self.token}", "bioEn": f"Bio EN {self.token}",
            "venueNameEn": f"Venue EN {self.token}", "addressEn": f"Address EN {self.token}",
        }
        for mode in ("own", "mixed", "absent"):
            started = time.monotonic()
            name = own["nameEn"] if mode == "own" else None
            bio = own["bioEn"] if mode == "own" else ""
            venue_name = own["venueNameEn"] if mode != "absent" else None
            address = own["addressEn"] if mode == "own" else ("" if mode == "mixed" else None)
            self.edit(kind="speaker", properties={
                "NAME_EN": name or "", "NAME_EN_INHERIT": "Y" if name is None else "N",
                "BIO_EN": bio, "BIO_EN_INHERIT": "N",
            })
            self.edit(kind="venue", properties={
                "NAME_EN": venue_name or "", "NAME_EN_INHERIT": "Y" if venue_name is None else "N",
                "ADDRESS_EN": address or "", "ADDRESS_EN_INHERIT": "Y" if address is None else "N",
            })

            def check(data):
                for source in data["snapshots"]:
                    assert {k: v for k, v in source.items() if k not in ("sourceVersion", "speakers", "venue")} == event_properties[source["sourceId"]]
                    for speaker in source["speakers"]:
                        if speaker["sourceId"] == self.speaker_id:
                            assert speaker["nameEn"] == name
                            assert speaker["bioEn"] == bio
                    if source["venue"] and source["venue"]["sourceId"] == self.venue_id:
                        assert source["venue"]["nameEn"] == venue_name
                        assert source["venue"]["addressEn"] == address
                    if not source["published"]:
                        for locale in ("ru", "en"):
                            hidden = data[f"hidden-api:{locale}:{source['sourceId']}"]
                            assert hidden["status"] == 404, hidden
                            assert hidden["data"] == {"error": "event_not_found"}, hidden
                            html = data[f"hidden-html:{locale}:{source['sourceId']}"]["data"]
                            assert html["programme"] == html["speakers"] == html["venue"] == [], html
                for source_id in self.published:
                    for locale in ("ru", "en"):
                        event = self.event(data, locale, source_id)
                        html = self.html(data, locale, source_id)
                        source = next(e for e in data["snapshots"] if e["sourceId"] == source_id)
                        for speaker in source["speakers"]:
                            public = next(s for s in event["speakers"] if s["sourceId"] == speaker["sourceId"])
                            expected_name = speaker["name"] if locale == "ru" or speaker["nameEn"] is None else speaker["nameEn"]
                            expected_bio = speaker["bioRu"] if locale == "ru" or speaker["bioEn"] is None else speaker["bioEn"]
                            assert public["name"] == expected_name, public
                            assert public["bio"] == expected_bio, public
                            assert expected_name in html["speakers"], html
                            if expected_bio:
                                assert expected_bio in html["bios"], html
                        venue = source["venue"]
                        expected_name = venue["name"] if locale == "ru" or venue["nameEn"] is None else venue["nameEn"]
                        expected_address = venue["address"] if locale == "ru" or venue["addressEn"] is None else venue["addressEn"]
                        assert event["venue"]["name"] == expected_name
                        assert event["venue"]["address"] == expected_address
                        assert html["venue"] == [expected_name]
                        assert html["address"] == ([expected_address] if expected_address else [])
                raw = self.raw()
                speaker = next(s for s in raw["speakers"] if s["source_id"] == self.speaker_id)
                venue = next(v for v in raw["venues"] if v["source_id"] == self.venue_id)
                assert (speaker["name_en"], speaker["bio_en"]) == (name, bio)
                assert (venue["name_en"], venue["address_en"]) == (venue_name, address)
                self.read()
                assert self.raw() == raw, "Public GET must not materialize fallback or mutate projection"
                self.assert_same_schema(data)

            self.wait(f"shared EN mode={mode}, all linked pages and raw DB without fallback", started, check)
        started = time.monotonic()
        self.edit(kind="speaker", fields={"NAME": f"RU speaker {self.token}"})
        self.edit(kind="venue", fields={"NAME": f"RU venue {self.token}"}, properties={"ADDRESS": f"RU address {self.token}"})
        self.wait("RU edits with absent EN are visible via read-only fallback", started, check)

    def assert_venue_link(self, data, source_id):
        assert self.event(data, "en", source_id)["venue"]["name"] == self.control["venue"]["nameEn"]

    def run(self):
        restored = False
        try:
            print("Warming actual localized detail and catalog routes before delivery measurements", flush=True)
            self.read(timeout=120)
            self.programme()
            self.edit(programmeItems=[])
            assert self.probe("seed-check") == {"unchanged": True}
            print("PASS: repeated seed preserves an explicitly empty programme", flush=True)
            self.edit(programmeItems=self.control["programmeItems"])
            self.classification()
            self.texts()
            self.timing()
            self.related()
            assert self.probe("seed-check") == {"unchanged": True}
            print("PASS: repeated seed preserves IDs, versions and editorial content", flush=True)
            self.probe("restore")
            restored = True
            print("PASS: original CMS content and independent EN modes restored exactly", flush=True)
        finally:
            if not restored:
                self.probe("restore")


if __name__ == "__main__":
    Acceptance(*sys.argv[1:]).run()
