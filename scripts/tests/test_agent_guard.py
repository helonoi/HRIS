"""Tes hook agent-guard.sh. Tidak menyentuh file yang diperiksa.

Jalankan dari akar repo:
    python3 -m unittest discover -s scripts/tests -v
"""

import json
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

SKRIP = Path(__file__).resolve().parent.parent / "agent-guard.sh"

DITOLAK = [
    "/repo/.env",
    "/repo/.env.example",
    "/repo/.env.local",
    "/repo/.env.production",
    "/repo/.env.production.bak",
    "/repo/.env.staging",
    "/repo/.env.testing",
    "/repo/mobile/.env",
    ".env",
    ".env.example",
    "/repo/database/data/regulasi/pph21.csv",
    "/repo/tests/Fixtures/payroll/kasus-1.json",
]

DIIZINKAN = [
    "/repo/app/Modules/Core/ValueObjects/Rupiah.php",
    "/repo/config/env.php",
    "/repo/docs/contoh.env",
    "/repo/database/data/lain/berkas.csv",
    "/repo/tests/Fixtures/lain/berkas.json",
]


def jalankan(masukan, path_env=None):
    lingkungan = dict(os.environ)
    if path_env is not None:
        lingkungan["PATH"] = path_env
    return subprocess.run(
        [shutil.which("bash"), str(SKRIP)],
        input=json.dumps(masukan),
        capture_output=True,
        text=True,
        env=lingkungan,
    )


class AgentGuard(unittest.TestCase):
    def periksa_semua(self, path_env=None):
        for kunci in ("file_path", "notebook_path"):
            for jalur in DITOLAK + DIIZINKAN:
                with self.subTest(kunci=kunci, jalur=jalur):
                    hasil = jalankan({"tool_input": {kunci: jalur}}, path_env)
                    self.assertEqual(hasil.returncode, 2 if jalur in DITOLAK else 0, hasil.stderr)
                    # Pesannya dibaca Claude, jadi harus menyebut file yang ditolak.
                    self.assertEqual(jalur in hasil.stderr, jalur in DITOLAK)

    def test_menolak_file_khusus_manusia(self):
        self.periksa_semua()

    def test_sama_saat_jq_tidak_ada(self):
        with tempfile.TemporaryDirectory() as folder:
            for nama in ("cat", "python3"):
                os.symlink(shutil.which(nama), Path(folder) / nama)
            self.periksa_semua(folder)

    def test_menolak_semua_saat_tidak_bisa_memeriksa(self):
        with tempfile.TemporaryDirectory() as folder:
            os.symlink(shutil.which("cat"), Path(folder) / "cat")
            hasil = jalankan({"tool_input": {"file_path": DIIZINKAN[0]}}, folder)
        self.assertEqual(hasil.returncode, 2)

    def test_tool_tanpa_path_diizinkan(self):
        self.assertEqual(jalankan({"tool_input": {}}).returncode, 0)


if __name__ == "__main__":
    unittest.main()
