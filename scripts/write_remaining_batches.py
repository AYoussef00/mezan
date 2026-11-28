#!/usr/bin/env python3
"""Write _tNN_bM.json batch files from an ordered translation list or dict."""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CHUNKS = ROOT / "storage" / "app" / "ar-chunks"
BATCH = 53


def has_arabic(s: str) -> bool:
    return bool(re.search(r"[\u0600-\u06FF]", s))


def pending_keys(index: int) -> list[str]:
    keys: list[str] = json.loads((CHUNKS / f"remaining-{index:02d}.json").read_text(encoding="utf-8"))
    ar_path = CHUNKS / f"remaining-{index:02d}.ar.json"
    current: dict[str, str] = json.loads(ar_path.read_text(encoding="utf-8")) if ar_path.exists() else {}
    return [k for k in keys if not has_arabic(current.get(k, ""))]


def write_batches(index: int, translations: list[str]) -> None:
    keys = pending_keys(index)
    if len(translations) != len(keys):
        raise SystemExit(f"remaining-{index:02d}: expected {len(keys)} translations, got {len(translations)}")
    for bi, start in enumerate(range(0, len(translations), BATCH), start=1):
        part = translations[start : start + BATCH]
        out = CHUNKS / f"_t{index:02d}_b{bi}.json"
        out.write_text(json.dumps(part, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        print(f"wrote {out.name} ({len(part)})")


def main() -> int:
    if len(sys.argv) < 3:
        print("usage: write_remaining_batches.py INDEX translations.json", file=sys.stderr)
        return 1
    index = int(sys.argv[1])
    data = json.loads(Path(sys.argv[2]).read_text(encoding="utf-8"))
    if isinstance(data, dict):
        keys = pending_keys(index)
        translations = [data[k] for k in keys]
    else:
        translations = data
    write_batches(index, translations)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())