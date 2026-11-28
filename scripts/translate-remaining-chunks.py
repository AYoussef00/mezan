#!/usr/bin/env python3
"""Translate storage/app/ar-chunks/remaining-NN.json -> remaining-NN.ar.json."""

from __future__ import annotations

import argparse
import json
import re
import sys
import time
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CHUNKS = ROOT / "storage" / "app" / "ar-chunks"

PLACEHOLDER = re.compile(r":[A-Za-z][A-Za-z0-9_]*")
PUNCT_ONLY = re.compile(r"^[\d\s$%#.,;:/\\+\-—–•·°×÷=<>()]+$")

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
    "Stripe",
    "English",
    "Français",
    "العربية",
    "T4",
    "T4A",
    "T2125",
    "RL-1",
    "PD7A",
    "ITC",
    "ITCs",
    "VAT",
    "GST",
    "HST",
    "PST",
    "QST",
    "NIC",
    "CIS",
    "FPS",
    "EPS",
    "OBR",
    "MTD",
    "API",
    "URL",
    "EDI",
    "EORI",
    "UTR",
    "FPS",
    "PAYE",
    "SaaS",
    "FIFO",
    "SKU",
    "COGS",
    "AR",
    "AP",
    "GL",
    "NI",
    "NHS",
    "EE",
    "ER",
}

BRAND_PATTERN = re.compile(
    r"\b("
    + "|".join(re.escape(b) for b in sorted(KEEP_ENGLISH, key=len, reverse=True))
    + r")\b"
)


def protect(text: str) -> tuple[str, dict[str, str]]:
    mapping: dict[str, str] = {}
    idx = 0

    def repl(m: re.Match[str]) -> str:
        nonlocal idx
        token = f"BR{idx}X"
        mapping[token] = m.group(0)
        idx += 1
        return token

    out = BRAND_PATTERN.sub(repl, text)

    def ph(match: re.Match[str]) -> str:
        nonlocal idx
        token = f"PH{idx}X"
        mapping[token] = match.group(0)
        idx += 1
        return token

    out = PLACEHOLDER.sub(ph, out)
    return out, mapping


def restore(text: str, mapping: dict[str, str]) -> str:
    for token, original in mapping.items():
        text = text.replace(token, original)
    return text


def mymemory_translate(text: str) -> str | None:
    q = urllib.parse.urlencode({"q": text, "langpair": "en-GB|ar"})
    url = f"https://api.mymemory.translated.net/get?{q}"
    req = urllib.request.Request(url, headers={"User-Agent": "LineLedger-ar-chunks/1.0"})
    with urllib.request.urlopen(req, timeout=60) as resp:
        data = json.loads(resp.read().decode())
    if data.get("responseStatus") != 200:
        return None
    return data.get("responseData", {}).get("translatedText")


def google_translate(text: str) -> str | None:
    q = urllib.parse.urlencode({"client": "gtx", "sl": "en", "tl": "ar", "dt": "t", "q": text})
    url = f"https://translate.googleapis.com/translate_a/single?{q}"
    req = urllib.request.Request(url, headers={"User-Agent": "LineLedger-ar-chunks/1.0"})
    with urllib.request.urlopen(req, timeout=60) as resp:
        payload = json.loads(resp.read().decode())
    parts = payload[0] if payload else []
    if not parts:
        return None
    return "".join(segment[0] for segment in parts if segment and segment[0])


def translate_one(text: str) -> str:
    protected, mapping = protect(text)
    errors: list[str] = []
    for factory in (mymemory_translate, google_translate):
        for attempt in range(3):
            try:
                raw = factory(protected)
                if raw and raw.strip() != protected.strip():
                    out = restore(raw, mapping)
                    for ph in PLACEHOLDER.findall(text):
                        if ph not in out:
                            out = f"{out} {ph}".strip()
                    if re.search(r"[\u0600-\u06FF]", out):
                        return out
            except Exception as exc:  # noqa: BLE001
                errors.append(str(exc)[:120])
                pause = 2.0 * (attempt + 1)
                if "429" in str(exc):
                    pause = min(45.0, pause * 5)
                time.sleep(pause)
    print(f"  failed: {text[:70]!r} ({'; '.join(errors)[:120]})", file=sys.stderr)
    return text


def load_json_array(path: Path) -> list[str]:
    return json.loads(path.read_text(encoding="utf-8"))


def save_json_object(path: Path, data: dict[str, str]) -> None:
    path.write_text(
        json.dumps(data, ensure_ascii=False, indent=2, sort_keys=False) + "\n",
        encoding="utf-8",
    )


def translate_file(index: int, delay: float) -> int:
    src = CHUNKS / f"remaining-{index:02d}.json"
    dst = CHUNKS / f"remaining-{index:02d}.ar.json"
    if not src.exists():
        print(f"skip missing {src.name}")
        return 0

    keys = load_json_array(src)
    partial: dict[str, str] = {}
    if dst.exists():
        partial = json.loads(dst.read_text(encoding="utf-8"))

    for i, key in enumerate(keys, start=1):
        if key in KEEP_ENGLISH or key == "" or PUNCT_ONLY.match(key):
            partial[key] = key
            continue
        existing = partial.get(key)
        if existing and existing != key and re.search(r"[\u0600-\u06FF]", existing):
            continue
        value = translate_one(key)
        partial[key] = value
        if i % 5 == 0 or i == len(keys):
            ordered = {k: partial.get(k, k) for k in keys}
            save_json_object(dst, ordered)
            print(f"[{src.name}] {i}/{len(keys)}")
        time.sleep(delay)

    ordered = {k: partial.get(k, k) for k in keys}
    save_json_object(dst, ordered)
    return len(ordered)


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("indices", nargs="*", type=int, default=[0, 1, 2])
    parser.add_argument("--delay", type=float, default=0.35)
    args = parser.parse_args()

    for index in args.indices:
        count = translate_file(index, args.delay)
        if count:
            print(f"wrote remaining-{index:02d}.ar.json ({count} entries)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())