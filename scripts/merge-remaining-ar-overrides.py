#!/usr/bin/env python3
"""Merge override JSON dicts into remaining-NN.ar.json files."""

from __future__ import annotations

import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CHUNKS = ROOT / "storage" / "app" / "ar-chunks"
OVERRIDES = CHUNKS / "overrides"


def load_json(path: Path):
    return json.loads(path.read_text(encoding="utf-8"))


def main() -> None:
    for i in range(3):
        src_path = CHUNKS / f"remaining-{i:02d}.json"
        dst_path = CHUNKS / f"remaining-{i:02d}.ar.json"
        keys: list[str] = load_json(src_path)
        data: dict[str, str] = load_json(dst_path) if dst_path.exists() else {}

        for override_path in sorted(OVERRIDES.glob(f"remaining-{i:02d}-*.json")):
            data.update(load_json(override_path))

        # Ensure every key is present; keep existing Arabic, else use override/English.
        ordered = {k: data.get(k, k) for k in keys}
        dst_path.write_text(
            json.dumps(ordered, ensure_ascii=False, indent=2, sort_keys=False) + "\n",
            encoding="utf-8",
        )
        arabic = sum(1 for k, v in ordered.items() if re.search(r"[\u0600-\u06FF]", v))
        print(f"remaining-{i:02d}.ar.json: {len(ordered)} entries, {arabic} with Arabic")


if __name__ == "__main__":
    main()