#!/usr/bin/env python3
"""Apply _tNN_vals.json to remaining-NN.ar.json using pending key list order (stable)."""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CHUNKS = ROOT / "storage" / "app" / "ar-chunks"


def has_arabic(s: str) -> bool:
    return bool(re.search(r"[\u0600-\u06FF]", s))


def main() -> int:
    indices = [int(x) for x in (sys.argv[1:] or [])]
    for index in indices:
        keys_path = CHUNKS / f"remaining-{index:02d}.json"
        ar_path = CHUNKS / f"remaining-{index:02d}.ar.json"
        pend_path = CHUNKS / f"remaining-{index:02d}.pending.json"
        if not pend_path.exists():
            pend_path = CHUNKS / f"_t{index:02d}_pending_keys.json"
        vals_path = CHUNKS / f"_t{index:02d}_vals.json"

        all_keys: list[str] = json.loads(keys_path.read_text(encoding="utf-8"))
        current: dict[str, str] = json.loads(ar_path.read_text(encoding="utf-8"))
        pending_keys: list[str] = json.loads(pend_path.read_text(encoding="utf-8"))
        vals: list[str] = json.loads(vals_path.read_text(encoding="utf-8"))

        if len(vals) != len(pending_keys):
            raise SystemExit(f"{vals_path.name}: {len(vals)} values != {len(pending_keys)} pending keys")

        extra = dict(zip(pending_keys, vals, strict=True))
        ordered: dict[str, str] = {}
        for k in all_keys:
            if has_arabic(current.get(k, "")) and k not in extra:
                ordered[k] = current[k]
            elif k in extra and has_arabic(extra[k]):
                ordered[k] = extra[k]
            elif has_arabic(current.get(k, "")):
                ordered[k] = current[k]
            else:
                ordered[k] = current.get(k, k)

        ar_path.write_text(json.dumps(ordered, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        ar = sum(1 for v in ordered.values() if has_arabic(v))
        print(f"remaining-{index:02d}.ar.json: {len(ordered)} entries, {ar} with Arabic")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())