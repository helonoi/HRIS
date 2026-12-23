#!/usr/bin/env python3
"""Tandai pull request yang melemahkan tes (aturan nomor 5 di CLAUDE.md).

Branch dibandingkan dengan titik pisahnya dari branch tujuan. Setiap temuan hanya lolos bila PR
punya label persetujuan yang sesuai. Temuan yang sudah disetujui tetap dicetak.

Pakai:
    python3 scripts/periksa_pelemahan_tes.py                   # HEAD dibanding origin/main
    python3 scripts/periksa_pelemahan_tes.py --label-json '["approved:test-change"]'

Kode keluar: 0 lolos, 1 ada pelemahan yang belum disetujui, 2 pemeriksaan gagal dijalankan.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
from collections import Counter
from collections.abc import Iterator
from typing import NamedTuple

LABEL_TES = "approved:test-change"
LABEL_AKUNTAN = "approved:accountant"

FOLDER_TES = ("tests/", "scripts/tests/")
KASUS_PAYROLL = "tests/Fixtures/payroll/"
NAMA_TES = re.compile(r"Test\.php$|/test_[^/]*\.py$")

# Tes Python hanya diperiksa di awal baris, karena tes skrip ini memuat contoh kode PHP sebagai teks.
TES_DILEWATI = {
    ".php": re.compile(r"\b(?:skip\w*|todo)\s*\(|\bmarkTest(?:Skipped|Incomplete)\b|->only\s*\("),
    ".py": re.compile(r"^\s*(?:@(?:unittest\.)?skip|self\.skipTest\b|raise (?:unittest\.)?SkipTest\b)"),
}


class Perubahan(NamedTuple):
    status: str  # huruf dari `git diff --name-status`: A, M, D, R, T
    lama: str
    baru: str

    def menyentuh(self, folder: str) -> bool:
        return self.lama.startswith(folder) or self.baru.startswith(folder)


class Temuan(NamedTuple):
    lokasi: str
    pesan: str
    label: str = LABEL_TES


def git(*argumen: str) -> str:
    hasil = subprocess.run(["git", "--literal-pathspecs", *argumen], capture_output=True)
    if hasil.returncode != 0:
        raise RuntimeError(f"git {argumen[0]}: {hasil.stderr.decode(errors='replace').strip()}")
    return hasil.stdout.decode(errors="surrogateescape")


def daftar_perubahan(dasar: str, ujung: str) -> Iterator[Perubahan]:
    bagian = iter(git("diff", "--name-status", "-z", "-M", dasar, ujung).split("\0")[:-1])
    for status in bagian:
        lama = next(bagian)
        yield Perubahan(status[0], lama, next(bagian) if status[0] in "RC" else lama)


def isi_file(revisi: str, jalur: str) -> str | None:
    ada = git("ls-tree", "-z", "--name-only", "--full-tree", revisi, "--", jalur)
    return git("show", f"{revisi}:{jalur}") if ada else None


def baris_baru(dasar: str, ujung: str, p: Perubahan) -> Iterator[tuple[int, str]]:
    # --text: file yang ditandai biner di .gitattributes tetap dibaca.
    diff = git("diff", "-U0", "-M", "--text", "--no-color", "--no-ext-diff", "--no-textconv",
               dasar, ujung, "--", p.lama, p.baru)
    nomor = None
    for baris in diff.split("\n"):
        if kepala := re.match(r"@@ -\S+ \+(\d+)", baris):
            nomor = int(kepala[1])
        elif nomor is not None and baris.startswith("+"):
            yield nomor, baris[1:]
            nomor += 1


def tingkat_phpstan(neon: str | None) -> int:
    cocok = re.search(r"^\s*level:\s*['\"]?(\w+)", neon or "", re.MULTILINE)
    if cocok and cocok[1] == "max":
        return 100
    return int(cocok[1]) if cocok and cocok[1].isdigit() else -1


def galat_diabaikan(neon: str | None) -> Counter:
    """Entri di bawah ignoreErrors, dengan jumlah galat (`count`) yang diabaikan tiap entri."""
    hasil: Counter = Counter()
    kunci = None  # jorokan `ignoreErrors:`, atau None di luar bagian itu
    entri: list[str] = []

    def simpan() -> None:
        jumlah = [int(b.split(":")[1]) for b in entri if re.fullmatch(r"count:\s*\d+", b)]
        if entri:
            hasil[tuple(b for b in entri if not b.startswith("count:"))] += sum(jumlah) or 1
        entri.clear()

    for baris in (neon or "").splitlines():
        inti = baris.strip()
        if not inti or inti.startswith("#"):
            continue
        jorokan = len(baris) - len(baris.lstrip())
        if kunci is None or jorokan < kunci or (jorokan == kunci and not inti.startswith("-")):
            simpan()
            cocok = re.match(r"ignoreErrors!?\s*:\s*(.*)", inti)
            kunci = jorokan if cocok else None
            if cocok and cocok[1] not in ("", "[]"):
                entri.append(cocok[1])
            continue
        if inti.startswith("-"):
            simpan()
            inti = inti[1:].strip() or "-"
        entri.append(inti)
    simpan()
    return hasil


def periksa(dasar: str, ujung: str) -> list[Temuan]:
    temuan: list[Temuan] = []
    semua = list(daftar_perubahan(dasar, ujung))
    ubah_app = any(p.menyentuh("app/") for p in semua)

    for p in semua:
        if p.menyentuh(KASUS_PAYROLL):
            temuan.append(Temuan(p.baru, "kasus uji payroll berubah", LABEL_AKUNTAN))
        elif p.lama.startswith(FOLDER_TES):
            if p.status == "D":
                temuan.append(Temuan(p.lama, "file tes dihapus"))
            elif not p.baru.startswith(FOLDER_TES) or (
                NAMA_TES.search(p.lama) and not NAMA_TES.search(p.baru)
            ):
                temuan.append(Temuan(p.lama, f"file tes dipindah ke {p.baru!r} sehingga tidak dijalankan"))

        if ubah_app and p.menyentuh("tests/Arch/"):
            temuan.append(Temuan(p.baru, "tes arsitektur berubah di PR yang juga mengubah app/"))

        pola = next((v for k, v in TES_DILEWATI.items() if p.baru.endswith(k)), None)
        if pola and p.status != "D" and p.baru.startswith(FOLDER_TES):
            for nomor, baris in baris_baru(dasar, ujung, p):
                if cocok := pola.search(baris):
                    temuan.append(Temuan(f"{p.baru}:{nomor}", f"tes dilewati atau dibatasi: {cocok[0].strip()}"))

        if p.baru.endswith("phpstan-baseline.neon") and p.status != "D":
            lama = isi_file(dasar, p.lama)
            if lama is None:
                temuan.append(Temuan(p.baru, "baseline PHPStan baru"))
            elif galat_diabaikan(isi_file(ujung, p.baru)) - galat_diabaikan(lama):
                temuan.append(Temuan(p.baru, "baseline PHPStan bertambah"))

        if p.lama == "phpstan.neon" or p.baru == "phpstan.neon":
            lama, baru = isi_file(dasar, "phpstan.neon"), isi_file(ujung, "phpstan.neon")
            if tingkat_phpstan(baru) < tingkat_phpstan(lama):
                temuan.append(Temuan("phpstan.neon", "level PHPStan turun atau hilang"))
            if galat_diabaikan(baru) - galat_diabaikan(lama):
                temuan.append(Temuan("phpstan.neon", "ignoreErrors bertambah"))
    return temuan


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--dasar", default="origin/main", help="branch tujuan PR")
    parser.add_argument("--ujung", default="HEAD", help="commit terakhir PR")
    parser.add_argument("--label-json", default="[]", help="nama label PR, berupa daftar JSON")
    args = parser.parse_args(argv)

    try:
        label = set(json.loads(args.label_json))
        os.chdir(git("rev-parse", "--show-toplevel").strip())
        dasar, ujung = (
            git("rev-parse", "--verify", "--end-of-options", f"{r}^{{commit}}").strip()
            for r in (args.dasar, args.ujung)
        )
        temuan = periksa(git("merge-base", dasar, ujung).strip(), ujung)
    except (RuntimeError, TypeError, ValueError) as galat:
        print(f"Pemeriksaan gagal dijalankan: {galat}", file=sys.stderr)
        return 2

    # Jalur dicetak dengan repr, supaya nama file tidak bisa menyisipkan perintah ke log Actions.
    for t in temuan:
        status = "DISETUJUI" if t.label in label else "DITOLAK"
        print(f"{status} {t.lokasi!r}: {t.pesan} ({t.label})")

    if any(t.label not in label for t in temuan):
        print(
            "\nPR ini melemahkan tes. Kembalikan perubahannya, atau jelaskan alasannya di PR dan minta "
            "lead developer\nmemasang label yang tertulis di atas. Agent tidak memasang label itu sendiri."
        )
        return 1
    print(f"Lolos. {len(temuan)} temuan, semuanya sudah disetujui." if temuan else "Lolos. Tidak ada pelemahan tes.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
