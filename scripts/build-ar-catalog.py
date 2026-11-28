#!/usr/bin/env python3
"""Build / merge lang/ar.json using MyMemory (+ Google fallback).

Resumable via storage/app/ar-translate-cache.json.
"""

from __future__ import annotations

import json
import re
import sys
import time
from pathlib import Path

from deep_translator import GoogleTranslator, MyMemoryTranslator

ROOT = Path(__file__).resolve().parents[1]
FR_PATH = ROOT / "lang" / "fr.json"
AR_PATH = ROOT / "lang" / "ar.json"
CACHE_PATH = ROOT / "storage" / "app" / "ar-translate-cache.json"

PLACEHOLDER = re.compile(r":[A-Za-z][A-Za-z0-9_]*")
PUNCT_ONLY = re.compile(r"^[\d\s$%#.,;:/\\+\-—–•·°×÷=<>]+$")

KEEP_ENGLISH = {
    "LineLedger",
    "QuickBooks",
    "CRA",
    "HMRC",
    "GIFI",
    "PDF",
    "CSV",
    "XLSX",
    "OFX",
    "QFX",
    "QBO",
    "English",
    "Français",
    "العربية",
}


def protect(text: str) -> tuple[str, dict[str, str]]:
    mapping: dict[str, str] = {}

    def repl(match: re.Match[str]) -> str:
        token = f"PH{len(mapping)}X"
        mapping[token] = match.group(0)
        return token

    return PLACEHOLDER.sub(repl, text), mapping


def restore(text: str, mapping: dict[str, str]) -> str:
    for token, original in mapping.items():
        text = text.replace(token, original)
    return text


def load_json(path: Path) -> dict:
    if not path.exists():
        return {}
    return json.loads(path.read_text(encoding="utf-8"))


def save_json(path: Path, data: dict) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(
        json.dumps(data, ensure_ascii=False, indent=2, sort_keys=False) + "\n",
        encoding="utf-8",
    )


def looks_translated(en: str, ar: str) -> bool:
    if not ar:
        return False
    if ar == en and re.search(r"[A-Za-z]{3,}", en):
        # Still English prose — not done.
        return False
    return True


def translate_one(text: str) -> str:
    protected, mapping = protect(text)
    # Prefer MyMemory; fall back to Google.
    errors: list[str] = []
    for factory in (
        lambda: MyMemoryTranslator(source="en-GB", target="ar-SA"),
        lambda: GoogleTranslator(source="en", target="ar"),
    ):
        for attempt in range(3):
            try:
                raw = factory().translate(protected)
                if raw:
                    return restore(raw, mapping)
            except Exception as exc:  # noqa: BLE001
                errors.append(str(exc)[:120])
                time.sleep(1.5 * (attempt + 1))
    print(f"  failed: {text[:60]!r} ({'; '.join(errors)[:160]})", file=sys.stderr)
    return text


def main() -> int:
    fr = load_json(FR_PATH)
    keys = list(fr.keys())
    for extra in (
        "System language",
        "Update your name, email address, and system language",
        "The language of the staff app. Arabic also switches the layout to right-to-left. Invoices sent to customers use each customer's document language.",
        "Choose English, Français, or العربية under System language. Default follows the server’s default language, which is English unless the person running your LineLedger site has changed it. Arabic also switches the layout to right-to-left.",
    ):
        if extra not in keys:
            keys.append(extra)

    cache = load_json(CACHE_PATH)
    ar = load_json(AR_PATH)

    pending: list[str] = []
    for key in keys:
        if key in KEEP_ENGLISH or key == "" or PUNCT_ONLY.match(key):
            ar[key] = key
            continue
        existing = cache.get(key) or ar.get(key)
        if existing and looks_translated(key, existing):
            ar[key] = existing
            cache[key] = existing
            continue
        pending.append(key)

    # Prefer shorter UI strings first.
    pending.sort(key=lambda s: (len(s), s))
    print(f"pending {len(pending)} / {len(keys)}")

    for i, key in enumerate(pending, start=1):
        value = translate_one(key)
        for ph in PLACEHOLDER.findall(key):
            if ph not in value:
                value = f"{value} {ph}".strip()
        ar[key] = value
        cache[key] = value
        if i % 10 == 0 or i == len(pending):
            save_json(CACHE_PATH, cache)
            ordered = {k: ar.get(k, k) for k in keys}
            save_json(AR_PATH, ordered)
            print(f"[{i}/{len(pending)}] {key[:50]!r} → {value[:50]!r}")
        time.sleep(0.55)

    ordered = {k: ar.get(k, k) for k in keys}
    save_json(AR_PATH, ordered)
    save_json(CACHE_PATH, cache)
    print(f"Wrote {len(ordered)} entries")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
