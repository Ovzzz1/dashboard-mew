#!/usr/bin/env python3
"""Génère l'audio des flashcards : mot KR, traduction FR, phrase KR, phrase FR.

Sortie : content/audio/{clé}.mp3, un fichier par texte unique, tous livres confondus
(vocab + decks weekly). Clé = sha1(préfixe + texte brut du CSV)[:16] ; index.html
recalcule la même clé (fcAudioKey) pour retrouver le fichier :

    mot coréen     (col. 한글)                 préfixe ""     voix Hyunsu
    traduction FR  (col. French)              préfixe "fr|"  voix Yvette (Ava si glose anglaise)
    phrase KR      (col. Example Sentence)    préfixe "ks|"  voix Hyunsu
    phrase FR      (col. Translated Sentence) préfixe "fs|"  voix Yvette (Ava si anglais)

Voix Microsoft via edge-tts : gratuit, sans token. Idempotent : les fichiers présents
sont sautés, donc relancer après ajout/modif de vocab ne génère que ce qui manque.

    python3 -m venv /tmp/tts && /tmp/tts/bin/pip install -U edge-tts
    /tmp/tts/bin/python tools/gen_audio.py               # tout
    /tmp/tts/bin/python tools/gen_audio.py --dry-run     # liste ce qui manque
    /tmp/tts/bin/python tools/gen_audio.py --first 4A:5  # le 과 en cours d'abord

Si edge-tts renvoie 403 : mettre à jour le paquet (pip install -U edge-tts).
"""
import argparse
import asyncio
import csv
import hashlib
import re
import sys
from pathlib import Path

import edge_tts

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / "content" / "audio"
VOICE_KR = "ko-KR-HyunsuMultilingualNeural"
VOICE_FR = "fr-FR-YvetteNeural"
VOICE_EN = "en-US-AvaMultilingualNeural"  # ~430 gloses du CSV sont en anglais (accepté par Matéo)
EN_HINT = re.compile(r"\b(the|to|of|is|are|be|you|i|it|in|on|with|and|for|this|that|my|your|have|has|do|does|get|go|someone|something|thing|what|how|when|very)\b", re.I)
FR_HINT = re.compile(r"[éèêàùçôîâûœ]|\b(le|la|les|un|une|des|de|du|et|être|avoir|faire|qqn|qqch|à)\b", re.I)


def fr_or_en_voice(text: str) -> str:
    return VOICE_EN if EN_HINT.search(text) and not FR_HINT.search(text) else VOICE_FR
PER_ITEM_TIMEOUT = 30   # watchdog par fichier (pas de `timeout` sur cette machine)
RETRIES = 3
CONCURRENCY = 10
CHAPTER_MARK = re.compile(r"^\d+과$")

# (index de colonne CSV, préfixe de clé, voix, nettoyage du texte prononcé)
KINDS = [
    (0, "", VOICE_KR, "kr_word"),
    (1, "fr|", VOICE_FR, None),
    (2, "ks|", VOICE_KR, None),
    (3, "fs|", VOICE_FR, None),
]


def audio_key(prefix: str, text: str) -> str:
    return hashlib.sha1((prefix + text).encode("utf-8")).hexdigest()[:16]


def speech_kr_word(hangul: str) -> str:
    """Mot KR prononcé : retire les annotations de grammaire du CSV.

    (-이/가) 지나다 → 지나다 · ~이/가 정해지다 → 정해지다 · 과장(님) → 과장님
    -에 참석하다 → 참석하다 · 손/발이 꽁꽁 얼다 → 손, 발이 꽁꽁 얼다
    """
    t = hangul
    t = re.sub(r"\S*\d\S*\s*\(([가-힣]+)\)", r"\1", t)  # 1등 (일등) → 일등
    t = re.sub(r"\(\s*[-~=][^)]*\)", " ", t)          # (-이/가), (=어이구)
    t = re.sub(r"\(\s*[가-힣]{1,2}\s*\)\s*(?=\S)", " ", t)  # (에) 적응하다 → 적응하다
    t = re.sub(r"(^|\s)[~-]?(이/가|가/이|은/는|을/를|와/과|과/와|으로/로|로/으로|아/어)(?=\s)", " ", t)  # particules alternées
    t = re.sub(r"(^|\s)[~-][가-힣]{1,4}(?=\s)", " ", t)  # ~으로, -에, -이라고 (particule seule)
    t = re.sub(r"[()]", "", t)                        # (행사를) → 행사를
    t = t.replace("~", "").replace("/", ", ")
    t = re.sub(r"^\s*-", "", t)
    t = re.sub(r"\s+", " ", t).strip(" ,")
    return t or hangul


def collect_clips(first: str | None = None) -> list[tuple[str, str, str]]:
    """Liste ordonnée et dédoublonnée de (clé, texte prononcé, voix).

    `first` = "4A:5" → les clips de ce 과 passent en tête (le 과 en cours d'étude).
    Dans chaque groupe, ordre : tous les mots KR, puis traductions, puis phrases.
    """
    head, rest = [], []
    files = sorted((ROOT / "content" / "vocab").glob("*.csv")) + sorted((ROOT / "content" / "weekly").glob("*.csv"))
    for f in files:
        with open(f, encoding="utf-8-sig", newline="") as fh:
            rows = list(csv.reader(fh))[1:]
        chapter = None
        for r in rows:
            r = [c.strip() for c in r] + [""] * 5
            if not r[0] and not r[1]:
                continue
            if CHAPTER_MARK.match(r[0]) and not r[1]:
                chapter = r[0][:-1]
                continue
            tag = f"{f.stem.replace('Vocab ', '')}:{chapter}"
            (head if first and tag == first else rest).append(r)

    clips = []
    for group in (head, rest):
        for col, prefix, voice, clean in KINDS:
            for r in group:
                text = r[col]
                if not text:
                    continue
                spoken = speech_kr_word(text) if clean == "kr_word" else text
                v = fr_or_en_voice(text) if voice == VOICE_FR else voice
                clips.append((audio_key(prefix, text), spoken, v))
    return list({c[0]: c for c in clips}.values())  # dédoublonné par clé, ordre conservé


async def synth(key: str, text: str, voice: str, sem: asyncio.Semaphore) -> tuple[str, str | None]:
    dest = OUT / f"{key}.mp3"
    err = None
    async with sem:
        for attempt in range(1, RETRIES + 1):
            tmp = dest.with_suffix(".part")
            try:
                comm = edge_tts.Communicate(text, voice)
                await asyncio.wait_for(comm.save(str(tmp)), PER_ITEM_TIMEOUT)
                if tmp.stat().st_size < 1000:
                    raise RuntimeError("fichier vide")
                tmp.rename(dest)
                return text, None
            except Exception as e:  # noqa: BLE001
                tmp.unlink(missing_ok=True)
                err = f"{type(e).__name__}: {e}"
                await asyncio.sleep(2 * attempt)
    return text, err


async def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--first", help='générer ce 과 en premier, ex. "4A:5"')
    args = ap.parse_args()

    OUT.mkdir(parents=True, exist_ok=True)
    clips = collect_clips(args.first)
    todo = [c for c in clips if not (OUT / f"{c[0]}.mp3").exists()]
    print(f"{len(clips)} clips uniques · {len(clips) - len(todo)} déjà générés · {len(todo)} à faire", flush=True)
    if args.dry_run:
        for key, text, voice in todo:
            print(f"  {key}  {voice.split('-')[2]}  {text}")
        return 0

    sem = asyncio.Semaphore(CONCURRENCY)
    failed = []
    done = 0
    tasks = [asyncio.create_task(synth(k, t, v, sem)) for k, t, v in todo]  # créées dans l'ordre : --first respecté
    for coro in asyncio.as_completed(tasks):
        text, err = await coro
        done += 1
        if err:
            failed.append((text, err))
        if done % 100 == 0 or done == len(todo):
            print(f"  {done}/{len(todo)} ({len(failed)} échecs)", flush=True)

    for t, e in failed:
        print(f"ÉCHEC {t} : {e}", file=sys.stderr)
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(asyncio.run(main()))
