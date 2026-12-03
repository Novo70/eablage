"""Publish a verified PDF without exposing partial files or replacing another PDF."""
import fcntl
import hashlib
import logging
import os
from pathlib import Path
import re
import stat
import subprocess
from tempfile import NamedTemporaryFile

from .pdf_text import MAX_PDF

PHOTO_EXTENSIONS = {'.jpg', '.jpeg', '.png', '.tif', '.tiff', '.webp'}
CONVERTER = Path(__file__).with_name('photo_pdf.py')


def signature(info):
    return (info.st_dev, info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def import_photo(path, expected, publish):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as source:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode) or signature(info) != expected:
            return
        target = path.with_suffix('.pdf')
        if os.path.lexists(target):
            raise FileExistsError(f'PDF-Ziel bereits belegt: {target.name}')
        with NamedTemporaryFile(dir=path.parent, prefix='.foto-', suffix='.tmp') as tmp:
            result = subprocess.run(['/usr/bin/python3', '-I', str(CONVERTER), path.suffix[1:].lower()],
                                    stdin=source, stdout=tmp, stderr=subprocess.PIPE, timeout=90)
            if result.returncode:
                raise ValueError(result.stderr.decode(errors='replace').strip())
            if not 0 < os.fstat(tmp.fileno()).st_size <= MAX_PDF:
                raise ValueError('Erzeugte PDF ist leer oder überschreitet 50 MiB.')
            report = subprocess.check_output(['/usr/bin/pdfinfo', tmp.name], text=True,
                                             env={**os.environ, 'LC_ALL': 'C'}, timeout=15)
            if not re.search(r'^Pages:\s+[1-9]\d*$', report, re.M):
                raise ValueError('PDF-Seitenprüfung fehlgeschlagen.')
            if signature(path.stat(follow_symlinks=False)) != expected:
                return
            os.fchmod(tmp.fileno(), 0o600 | (info.st_mode & 0o044))
            os.fsync(tmp.fileno())
            tmp.seek(0)
            digest = hashlib.file_digest(tmp, 'sha256').hexdigest()
            if not publish(tmp.name, target, path.name, digest):
                return
            directory = os.open(path.parent, os.O_DIRECTORY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)
            if signature(path.stat(follow_symlinks=False)) == expected:
                path.unlink()
            logging.getLogger(__name__).info('%s → %s (%s)', path.name, target.name,
                                              next((line for line in report.splitlines() if line.startswith('Subject:')), ''))
            return target
