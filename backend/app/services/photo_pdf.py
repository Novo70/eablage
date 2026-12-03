"""Convert one locked image from stdin to PDF on stdout (Debian's Python)."""
from io import BytesIO
import os
import re
import sys

import img2pdf
from PIL import Image, ImageOps

MAX_EDGE = 3500
JPEG_THRESHOLD = 3 * 1024 * 1024
MAX_BYTES = 50 * 1024 * 1024
FORMATS = {"jpg": "JPEG", "jpeg": "JPEG", "png": "PNG", "webp": "WEBP",
           "tif": "TIFF", "tiff": "TIFF"}


def encode(frame, fmt):
    buffer = BytesIO()
    frame.save(buffer, format=fmt, **({"quality": 90, "optimize": True} if fmt == "JPEG" else {}))
    return buffer.getvalue()


def clean_jpeg(raw, orientation):
    """Copy JPEG scans without camera metadata, previews or trailing data.

    Baseline and progressive scans are copied unchanged; JFIF/Adobe/ICC colour
    information is kept. For an unexpected layout return None so the caller
    uses the normal decoder and encoder instead of copying uninspected data.
    """
    output = bytearray(b'\xff\xd8')
    if orientation != 1:
        exif = Image.Exif()
        exif[274] = orientation
        payload = exif.tobytes()
        output.extend(b'\xff\xe1' + (len(payload) + 2).to_bytes(2, 'big') + payload)
    offset = 2
    while offset + 4 <= len(raw) and raw[offset] == 255:
        marker = raw[offset + 1]
        length = int.from_bytes(raw[offset + 2:offset + 4], 'big')
        end = offset + 2 + length
        if length < 2 or end > len(raw):
            return None
        if marker == 0xda:
            boundary = re.search(rb'\xff(?![\x00\xd0-\xd7])', memoryview(raw)[end:])
            if boundary is None:
                return None
            stop = end + boundary.start()
            output.extend(raw[offset:stop])
            if raw[stop:stop + 2] == b'\xff\xd9':
                output.extend(b'\xff\xd9')
                return bytes(output)
            # Progressive JPEGs continue with further tables and scans.
            offset = stop
            continue
        payload = raw[offset + 4:end]
        if marker == 0xe0 and payload.startswith(b'JFIF\x00') and len(payload) >= 14:
            output.extend(b'\xff\xe0\x00\x10' + payload[:12] + b'\x00\x00')
        elif marker == 0xee and payload.startswith(b'Adobe') and len(payload) == 12:
            output.extend(raw[offset:end])
        elif marker == 0xe2 and payload.startswith(b'ICC_PROFILE\x00'):
            output.extend(raw[offset:end])
        elif not (0xe0 <= marker <= 0xef or marker == 0xfe):
            output.extend(raw[offset:end])
        offset = end
    return None


def lossy_webp(source, size):
    """Read RIFF chunk headers to distinguish VP8 photographs from lossless VP8L."""
    offset = 12
    while offset + 8 <= size:
        source.seek(offset)
        header = source.read(8)
        if header[:4] in (b'VP8 ', b'VP8L'):
            return header[:4] == b'VP8 '
        length = int.from_bytes(header[4:], 'little')
        offset += 8 + length + (length % 2)
    return False


def convert(source, output, extension):
    size = os.fstat(source.fileno()).st_size
    if not 0 < size <= MAX_BYTES:
        raise ValueError("Bild überschreitet 50 MiB oder ist leer.")
    pages = []
    resized = compressed = False
    pixels = encoded_bytes = 0
    with Image.open(source, formats=[FORMATS[extension]]) as picture:
        count = 1 if picture.format == "MPO" else getattr(picture, "n_frames", 1)
        if count > 20 or (count > 1 and picture.format != "TIFF"):
            raise ValueError("Mehrere Seiten sind nur bei TIFF bis 20 Seiten zulässig.")
        for index in range(count):
            picture.seek(index)
            area = picture.width * picture.height
            pixels += area
            if area > 50_000_000 or pixels > 100_000_000:
                raise ValueError("Bildauflösung überschreitet die Verarbeitungsgrenze.")
            orientation = picture.getexif().get(274, 1)
            picture.load()
            scale = max(picture.size) > MAX_EDGE
            jpeg = picture.format in ("JPEG", "MPO")
            passthrough = jpeg and not scale and orientation in (1, 3, 6, 8)
            if passthrough:
                source.seek(0)
                data = clean_jpeg(source.read(MAX_BYTES + 1), orientation)
                passthrough = data is not None
            if not passthrough or size > JPEG_THRESHOLD:
                frame = ImageOps.exif_transpose(picture)
                if scale:
                    frame.thumbnail((MAX_EDGE, MAX_EDGE), Image.Resampling.LANCZOS)
                    resized = True
                if jpeg:
                    candidate = encode(frame, "JPEG")
                    if not passthrough or len(candidate) < len(data):
                        data = candidate
                        compressed = True
                else:
                    if frame.mode not in ("1", "L", "RGB", "I;16") or "transparency" in frame.info:
                        rgba = frame.convert("RGBA")
                        frame = Image.new("RGB", rgba.size, "white")
                        frame.paste(rgba, mask=rgba.getchannel("A"))
                    frame.info.clear()
                    data = encode(frame, "PNG")
                    if picture.format == "WEBP" and len(data) > JPEG_THRESHOLD and lossy_webp(source, size):
                        candidate = encode(frame.convert("RGB"), "JPEG")
                        if len(candidate) <= len(data) * 0.8:
                            data = candidate
                            compressed = True
            pages.append(data)
            encoded_bytes += len(data)
            if encoded_bytes > MAX_BYTES:
                raise ValueError("Konvertierte Bilddaten überschreiten 50 MiB.")
    subject = f"eAblage Fotoimport; skaliert={int(resized)}; JPEG-Neukodierung={int(compressed)}"
    img2pdf.convert(*pages, outputstream=output, subject=subject, nodate=True,
                    rotation=img2pdf.Rotation.ifvalid, engine=img2pdf.Engine.internal,
                    layout_fun=img2pdf.get_fixed_dpi_layout_fun((300, 300)))


if __name__ == "__main__":
    try:
        convert(sys.stdin.buffer, sys.stdout.buffer, sys.argv[1])
    except Exception as exc:
        sys.exit(f"Fotokonvertierung fehlgeschlagen: {exc}")
