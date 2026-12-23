"""Tes pemeriksa pelemahan tes. Setiap kasus memakai repo git sementara berisi file fiktif.

Jalankan dari akar repo:
    python3 -m unittest discover -s scripts/tests -v
"""

import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

SKRIP = Path(__file__).resolve().parent.parent / "periksa_pelemahan_tes.py"
LINGKUNGAN = {
    **os.environ,
    "GIT_CONFIG_GLOBAL": os.devnull,
    "GIT_CONFIG_NOSYSTEM": "1",
    **{f"GIT_{peran}_{k}": v for peran in ("AUTHOR", "COMMITTER")
       for k, v in (("NAME", "Contoh"), ("EMAIL", "contoh@example.com"))},
}

UJI = "<?php\n\nit('menjumlah', function () {\n    expect(1 + 1)->toBe(2);\n});\n"
NEON = "parameters:\n    level: 6\n    paths:\n        - app\n"
ABAIKAN = NEON + "    ignoreErrors:\n        - '#lama#'\n"


def baseline(*entri):
    isi = "".join(
        f"\t\t-\n\t\t\tmessage: '#{pesan}#'\n\t\t\tcount: {jumlah}\n\t\t\tpath: app/A.php\n\n"
        for pesan, jumlah in entri
    )
    return f"parameters:\n\tignoreErrors:\n{isi}"


DASAR = {
    "app/A.php": "<?php\n",
    "tests/Unit/ATest.php": UJI,
    "tests/Unit/LamaTest.php": UJI.replace("2);", "2); // lama") + "\nit('lama')->skip('alasan lama');\n",
    "tests/Arch/BatasTest.php": UJI,
    "tests/Fixtures/payroll/kasus.json": '{"contoh": 1}\n',
    "scripts/tests/test_contoh.py": "import unittest\n",
    "phpstan.neon": ABAIKAN,
    "phpstan-baseline.neon": baseline(("a", 2), ("b", 1)),
}


class PeriksaPelemahan(unittest.TestCase):
    def setUp(self):
        sementara = tempfile.TemporaryDirectory()
        self.addCleanup(sementara.cleanup)
        self.repo = Path(sementara.name)
        self.git("init", "-q", "-b", "main")
        self.commit(DASAR)
        self.git("switch", "-q", "-c", "fitur")

    def git(self, *argumen):
        subprocess.run(["git", *argumen], cwd=self.repo, env=LINGKUNGAN, check=True, capture_output=True)

    def commit(self, perubahan):
        """Tulis file, atau hapus bila isinya None, lalu commit."""
        for jalur, isi in perubahan.items():
            file = self.repo / jalur
            if isi is None:
                file.unlink()
            else:
                file.parent.mkdir(parents=True, exist_ok=True)
                file.write_text(isi, encoding="utf-8")
        self.git("add", "-A")
        self.git("commit", "-q", "-m", "contoh")

    def jalankan(self, *label, dasar="main", folder="."):
        return subprocess.run(
            [sys.executable, SKRIP, "--dasar", dasar, "--label-json", json.dumps(label)],
            cwd=self.repo / folder, env=LINGKUNGAN, capture_output=True, text=True,
        )

    def assertDitolak(self, perubahan, *pesan, label="approved:test-change"):
        self.commit(perubahan)
        hasil = self.jalankan("pii")
        self.assertEqual(hasil.returncode, 1, hasil.stdout + hasil.stderr)
        for p in pesan:
            self.assertIn(p, hasil.stdout)
        self.assertEqual(hasil.stdout.count("DITOLAK"), len(pesan), hasil.stdout)
        # Label yang tepat meloloskan commit yang sama, tetapi temuannya tetap dicetak.
        disetujui = self.jalankan("pii", label)
        self.assertEqual(disetujui.returncode, 0, disetujui.stdout + disetujui.stderr)
        self.assertEqual(disetujui.stdout.count("DISETUJUI"), len(pesan))

    def assertLolos(self, perubahan):
        self.commit(perubahan)
        hasil = self.jalankan()
        self.assertEqual((hasil.returncode, hasil.stdout), (0, "Lolos. Tidak ada pelemahan tes.\n"), hasil.stderr)

    # --- File tes ---

    def test_file_tes_dihapus(self):
        self.assertDitolak({"tests/Unit/ATest.php": None}, "'tests/Unit/ATest.php': file tes dihapus")

    def test_tes_skrip_dihapus(self):
        self.assertDitolak({"scripts/tests/test_contoh.py": None}, "file tes dihapus")

    def test_file_tes_dipindah_sehingga_tidak_dijalankan(self):
        self.assertDitolak(
            {"tests/Unit/ATest.php": None, "tests/Unit/A.php": UJI}, "dipindah ke 'tests/Unit/A.php'",
        )

    def test_file_tes_diganti_nama_lolos(self):
        self.assertLolos({"tests/Unit/ATest.php": None, "tests/Feature/BTest.php": UJI})

    # --- Tes dilewati ---

    def test_tes_dilewati_atau_dibatasi(self):
        baru = "\n".join([
            "it('a')->skip();", "it('b')->skipOnCI();", "it('c')->todo();", "todo('d');",
            "$this->markTestSkipped('e');", "$this->markTestIncomplete();", "it('g')->only();",
        ])
        self.assertDitolak({"tests/Unit/ATest.php": UJI + baru + "\n"}, *(
            f"'tests/Unit/ATest.php:{nomor}': tes dilewati atau dibatasi" for nomor in range(6, 13)
        ))

    def test_tes_dilewati_di_file_yang_ditandai_biner(self):
        self.assertDitolak(
            {".gitattributes": "*.php binary\n", "tests/Unit/ATest.php": UJI + "it('a')->skip();\n"}, "ATest.php:6",
        )

    def test_tes_python_dilewati(self):
        self.assertDitolak(
            {"scripts/tests/test_contoh.py": "import unittest\n\n@unittest.skip('x')\ndef test_a(): ...\n"},
            "test_contoh.py:3",
        )

    def test_skip_lama_dan_kata_yang_mirip_lolos(self):
        lama = DASAR["tests/Unit/LamaTest.php"]
        self.assertLolos({
            "tests/Unit/LamaTest.php": lama + "\nit('baru', fn () => expect(mytodo(1))->toBe(1));\n",
            "app/A.php": "<?php\n$a->skip(1)->only('b');\n",
        })

    # --- PHPStan ---

    def test_baseline_baru(self):
        self.assertDitolak({"mobile/phpstan-baseline.neon": baseline(("a", 1))}, "baseline PHPStan baru")

    def test_baseline_bertambah(self):
        for nama, isi in {
            "jumlah naik": baseline(("a", 3), ("b", 1)),
            "entri baru": baseline(("a", 2), ("b", 1), ("c", 1)),
            "entri ditukar, total tetap": baseline(("a", 2), ("c", 1)),
        }.items():
            with self.subTest(nama):
                self.assertDitolak({"phpstan-baseline.neon": isi}, "baseline PHPStan bertambah")

    def test_baseline_berkurang_lolos(self):
        self.assertLolos({"phpstan-baseline.neon": baseline(("a", 1))})

    def test_level_phpstan_turun(self):
        for isi in (ABAIKAN.replace("6", "5"), ABAIKAN.replace("    level: 6\n", ""), None):
            with self.subTest(isi):
                self.assertDitolak({"phpstan.neon": isi}, "level PHPStan turun atau hilang")

    def test_ignore_errors_bertambah(self):
        for isi in (
            ABAIKAN + "        - '#baru#'\n",
            ABAIKAN.replace("#lama#", "#baru#"),
            NEON + "    ignoreErrors: ['#baru#']\n",
            NEON + "    ignoreErrors:\n    - '#baru#'\n",
            NEON + "    ignoreErrors:\n        -\n            message: '#baru#'\n            paths:\n                - app\n",
        ):
            with self.subTest(isi):
                self.assertDitolak({"phpstan.neon": isi}, "ignoreErrors bertambah")

    def test_phpstan_diperketat_lolos(self):
        for level in ("7", "max"):
            with self.subTest(level):
                self.assertLolos({"phpstan.neon": NEON.replace("6", level) + "        - routes\n"})

    # --- Kasus payroll dan tes arsitektur ---

    def test_kasus_payroll_butuh_label_akuntan(self):
        self.commit({"tests/Fixtures/payroll/kasus.json": '{"contoh": 2}\n'})
        self.assertEqual(self.jalankan("approved:test-change").returncode, 1)
        self.assertDitolak(
            {"tests/Fixtures/payroll/kasus.json": None}, "kasus uji payroll berubah", label="approved:accountant",
        )

    def test_tes_arsitektur_berubah_bersama_app(self):
        self.assertLolos({"tests/Arch/BatasTest.php": UJI + "// catatan\n"})
        self.assertDitolak({"app/A.php": "<?php\n// ubah\n"}, "tes arsitektur berubah")

    # --- Cara menjalankan ---

    def test_perubahan_di_branch_tujuan_tidak_ikut_dihitung(self):
        self.commit({"app/A.php": "<?php\n// fitur\n"})
        self.git("switch", "-q", "main")
        self.commit({"tests/Unit/BaruTest.php": UJI, "tests/Unit/LamaTest.php": None})
        self.git("switch", "-q", "fitur")
        self.assertEqual(self.jalankan().returncode, 0)

    def test_dijalankan_dari_subfolder(self):
        self.commit({"tests/Unit/ATest.php": UJI + "it('a')->skip();\n"})
        self.assertEqual(self.jalankan(folder="app").returncode, 1)

    def test_nama_file_tidak_bisa_menyisipkan_perintah_ke_log(self):
        self.commit({"tests/Unit/X\n::warning::Test.php": UJI + "it('a')->skip();\n"})
        self.assertNotIn("\n::", self.jalankan().stdout)

    def test_gagal_dijalankan_bukan_berarti_lolos(self):
        self.assertEqual(self.jalankan(dasar="tidak-ada").returncode, 2)
        self.assertEqual(self.jalankan(dasar="--all").returncode, 2)


if __name__ == "__main__":
    unittest.main()
