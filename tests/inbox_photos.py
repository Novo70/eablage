"""Run with /usr/bin/python3 tests/inbox_photos.py (python3-img2pdf, poppler-utils)."""
from pathlib import Path
import hashlib
import os
import subprocess
import sys
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import patch

from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "backend"))
from app.services.inbox_photos import CONVERTER, import_photo, signature
from app.services.pdf_text import MAX_PDF, extract
from app.services.photo_pdf import MAX_BYTES


class PhotoImportTest(unittest.TestCase):
    def setUp(self):
        folder = TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)

    def register(self, temporary, target, name, digest):
        self.assertTrue((self.root / name).exists())
        self.assertEqual(digest, hashlib.sha256(Path(temporary).read_bytes()).hexdigest())
        self.origin = (target.name, digest, name)
        os.link(temporary, target)
        return True

    def publish(self, name):
        path = self.root / name
        import_photo(path, signature(path.stat()), self.register)
        self.assertFalse(path.exists())
        return path.with_suffix(".pdf")

    def test_converter_limit_matches_pdf_limit(self):
        self.assertEqual(MAX_BYTES, MAX_PDF)

    def test_small_rotated_jpeg_preserves_original_stream(self):
        path = self.root / "Handy.JPG"
        image = Image.new("RGB", (120, 80), "blue")
        exif = Image.Exif()
        exif[274] = 6
        exif[34853] = {1: "N", 2: (51, 18, 0)}
        image.save(path, exif=exif)
        original = path.read_bytes()
        pdf = self.publish(path.name)
        prefix = self.root / "embedded"
        subprocess.run(["pdfimages", "-j", pdf, prefix], check=True)
        jpg = prefix.with_name("embedded-000.jpg")
        with Image.open(jpg) as embedded:
            self.assertNotIn(34853, embedded.getexif())
        self.assertEqual(original[original.index(b"\xff\xda"):],
                         jpg.read_bytes()[jpg.read_bytes().index(b"\xff\xda"):])
        info = subprocess.check_output(["pdfinfo", pdf], text=True)
        self.assertRegex(info, r"Page rot:\s+90")
        with patch.dict(os.environ, EABLAGE_OCR_ENABLED="false"):
            self.assertEqual(extract(pdf.read_bytes())["fotoimport"],
                             {"Skaliert": False, "JPEG-Neukodierung": False})

    def test_progressive_jpeg_keeps_scans_without_reencoding(self):
        path = self.root / "Messenger.jpg"
        noise = Image.effect_noise((400, 300), 40)
        image = Image.merge("RGB", (noise, noise.transpose(Image.Transpose.FLIP_LEFT_RIGHT),
                                    noise.transpose(Image.Transpose.FLIP_TOP_BOTTOM)))
        exif = Image.Exif()
        exif[34853] = {1: "N", 2: (51, 18, 0)}
        image.save(path, progressive=True, quality=85, exif=exif)
        with Image.open(path) as source:
            pixels = source.tobytes()
        pdf = self.publish(path.name)
        info = subprocess.check_output(["pdfinfo", pdf], text=True)
        self.assertIn("JPEG-Neukodierung=0", info)
        prefix = self.root / "progressive"
        subprocess.run(["pdfimages", "-j", pdf, prefix], check=True)
        with Image.open(prefix.with_name("progressive-000.jpg")) as embedded:
            self.assertTrue(embedded.info.get("progressive"))
            self.assertNotIn(34853, embedded.getexif())
            self.assertEqual(embedded.tobytes(), pixels)

    def test_original_image_name_is_kept_outside_pdf(self):
        name = "Rechnung Müller; Größe €.png"
        path = self.root / name
        Image.new("RGB", (40, 30), "white").save(path)
        image = path.read_bytes()
        first = self.publish(name)
        self.assertEqual(self.origin, (first.name, hashlib.sha256(first.read_bytes()).hexdigest(), name))
        other = self.root / "Anderer Name.png"
        other.write_bytes(image)
        second = self.publish(other.name)
        self.assertEqual(first.read_bytes(), second.read_bytes())
        self.assertEqual(self.origin[2], other.name)
        with patch.dict(os.environ, EABLAGE_OCR_ENABLED="false"):
            self.assertNotIn("Originalbild", extract(first.read_bytes())["fotoimport"])

    def test_registration_failure_leaves_image_in_inbox(self):
        path = self.root / "Warten.png"
        Image.new("RGB", (40, 30)).save(path)
        with self.assertRaises(ConnectionError):
            import_photo(path, signature(path.stat()), unittest.mock.Mock(side_effect=ConnectionError))
        self.assertTrue(path.exists())
        self.assertFalse(path.with_suffix(".pdf").exists())

    def test_pdf_without_original_name_is_still_recognised(self):
        # PDFs from the first Fotoimport version carry no image name.
        Image.new("RGB", (40, 30), "white").save(self.root / "Alt.png")
        pdf = self.root / "Alt.pdf"
        with open(self.root / "Alt.png", "rb") as source, open(pdf, "wb") as output:
            subprocess.run([sys.executable, "-I", str(CONVERTER), "png"], stdin=source, stdout=output, check=True)
        with patch.dict(os.environ, EABLAGE_OCR_ENABLED="false"):
            self.assertEqual(extract(pdf.read_bytes())["fotoimport"],
                             {"Skaliert": False, "JPEG-Neukodierung": False})

    def test_mpo_only_publishes_primary_image(self):
        path = self.root / "Handy.jpg"
        path.write_bytes((Path(__file__).parent / "fixtures" / "two-frame.mpo").read_bytes())
        with Image.open(path) as mpo:
            self.assertEqual(mpo.n_frames, 2)
        pdf = self.publish(path.name)
        info = subprocess.check_output(["pdfinfo", pdf], text=True)
        self.assertRegex(info, r"Pages:\s+1\b")
        self.assertNotIn(b"MPF\x00", pdf.read_bytes())
        prefix = self.root / "primary"
        subprocess.run(["pdfimages", "-png", pdf, prefix], check=True)
        with Image.open(self.root / "primary-000.png") as page:
            self.assertEqual(page.size, (20, 10))
            self.assertGreater(page.getpixel((0, 0))[0], 245)

    def test_large_image_scaled_proportionally(self):
        path = self.root / "Scan.jpg"
        Image.new("RGB", (4200, 2100)).save(path)
        pdf = self.publish(path.name)
        listing = subprocess.check_output(["pdfimages", "-list", pdf], text=True)
        self.assertRegex(listing, r"image\s+3500\s+1750")
        self.assertIn("skaliert=1", subprocess.check_output(["pdfinfo", pdf], text=True))

    def test_large_jpeg_recompressed_only_when_smaller(self):
        path = self.root / "Foto.jpg"
        Image.effect_noise((2400, 1800), 90).save(path, quality=100)
        size = path.stat().st_size
        self.assertGreater(size, 3 * 1024 * 1024)
        pdf = self.publish(path.name)
        self.assertLess(pdf.stat().st_size, size)
        info = subprocess.check_output(["pdfinfo", pdf], text=True)
        self.assertIn("skaliert=0; JPEG-Neukodierung=1", info)

    def test_tiff_pages_and_other_formats(self):
        picture = Image.new("RGB", (90, 80), "white")
        for ext in ("png", "webp", "tiff"):
            with self.subTest(ext=ext):
                path = self.root / ("Test." + ext)
                kwargs = dict(save_all=True, append_images=[Image.new("RGB", (80, 90), "black")]) if ext == "tiff" else {}
                picture.save(path, **kwargs)
                pdf = self.publish(path.name)
                info = subprocess.check_output(["pdfinfo", pdf], text=True)
                self.assertRegex(info, r"Pages:\s+" + ("2" if ext == "tiff" else "1"))
                if ext == "tiff":
                    prefix = self.root / "page"
                    subprocess.run(["pdfimages", "-png", pdf, prefix], check=True)
                    for index, color in enumerate(("white", "black")):
                        with Image.open(self.root / f"page-{index:03}.png") as page:
                            self.assertEqual(page.convert("RGB").getpixel((10, 10)),
                                             Image.new("RGB", (1, 1), color).getpixel((0, 0)))
                pdf.unlink()

    def test_large_lossy_webp_uses_smaller_jpeg(self):
        path = self.root / "Foto.webp"
        noise = Image.effect_noise((1500, 1300), 60)
        image = Image.merge("RGB", (noise, noise.transpose(Image.Transpose.FLIP_LEFT_RIGHT),
                                    noise.transpose(Image.Transpose.FLIP_TOP_BOTTOM)))
        image.save(path, quality=90)
        pdf = self.publish(path.name)
        info = subprocess.check_output(["pdfinfo", pdf], text=True)
        self.assertIn("JPEG-Neukodierung=1", info)

    def test_bad_changed_and_colliding_inputs_survive(self):
        path = self.root / "Beleg.png"
        path.write_bytes(b"broken")
        with self.assertRaises(ValueError):
            import_photo(path, signature(path.stat()), self.register)
        old = signature(path.stat())
        Image.new("RGB", (10, 10)).save(path)
        import_photo(path, old, self.register)
        target = path.with_suffix(".pdf")
        self.assertFalse(target.exists())
        target.write_bytes(b"existing file")
        with self.assertRaises(FileExistsError):
            import_photo(path, signature(path.stat()), self.register)
        self.assertTrue(path.exists())
        self.assertEqual(target.read_bytes(), b"existing file")
        self.assertFalse(list(self.root.glob(".foto-*")))


if __name__ == "__main__":
    unittest.main()
