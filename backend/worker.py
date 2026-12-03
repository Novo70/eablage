"""Run with python worker.py. One bounded job at a time, interruptible between jobs."""
from functools import partial
import logging
import os
import signal
import subprocess
import threading
import time
from app.db.database import get_connection
from app.services.inbox import settings, file_path, process, reconcile_missing, list_jobs, publish_photo
from app.services.archive_service import _root
from app.services.ollama_background import run_one
from app.services.inbox_photos import PHOTO_EXTENSIONS, import_photo, signature as file_signature
from app.services.ki_status import WorkerMonitor

LOG = logging.getLogger('eablage.worker')
stop = threading.Event()


def scan(previous, completed=None):
    completed = completed if completed is not None else {}
    database = os.environ['DB_NAME']
    connection = get_connection()
    try:
        values = settings(connection, database)
    finally:
        connection.close()
    root = _root(values.get('pfadAblageNeu_linux'), 'pfadAblageNeu_linux')
    reconcile_missing(database, root)
    jobs = {row['dateiname']: row for row in list_jobs(database)['jobs']}
    observed = {}
    for path in sorted(root.iterdir()):
        if stop.is_set():
            break
        is_photo = path.suffix.lower() in PHOTO_EXTENSIONS
        if (not is_photo and path.suffix.lower() != '.pdf') or path.is_symlink() or not path.is_file():
            continue
        try:
            file_path(values, path.with_suffix('.pdf').name if is_photo else path.name)
            info = path.stat()
            signature = file_signature(info)
            observed[path.name] = signature
            # External SMB copies must be unchanged over two scans and at least 15s old.
            if previous.get(path.name) != signature or time.time() - info.st_mtime < 15:
                continue
            if is_photo:
                cached = completed.get(path.name)
                if cached == (signature, 'invalid'):
                    continue
                if cached == (signature, 'collision') and os.path.lexists(path.with_suffix('.pdf')):
                    continue
                try:
                    target = import_photo(path, signature, partial(publish_photo, database))
                except (FileExistsError, ValueError, subprocess.SubprocessError) as exc:
                    # Timeouts and failed PDF checks repeat for the same file state; report them once.
                    completed[path.name] = (signature, 'collision' if isinstance(exc, FileExistsError) else 'invalid')
                    LOG.warning('%s: %s', path.name, exc)
                    continue
                if target is None:
                    continue
                path = target
                signature = file_signature(path.stat())
                observed[path.name] = signature
            row = jobs.get(path.name)
            cached = completed.get(path.name)
            if row and cached == (signature, row['id'], row['sha256'], row['status']):
                continue
            completed.pop(path.name, None)
            result = process(database, path.name)
            if result['status'] in ('bereit', 'fehler', 'archiviert') and result.get('sha256'):
                after = path.stat()
                current = file_signature(after)
                if current == signature:
                    completed[path.name] = (signature, result['id'], result['sha256'], result['status'])
            if result['status'] == 'fehler':
                LOG.warning('%s: %s', path.name, result.get('error'))
        except Exception:
            LOG.exception('Datei konnte nicht verarbeitet werden: %s', path.name)
    for name in list(completed):
        if name not in observed:
            del completed[name]
    return observed


def ai_loop(database, interval):
    # Separate thread and DB connections: inference never occupies the OCR lane.
    monitor=WorkerMonitor(database)
    monitor.start()
    try:
        while not stop.is_set():
            outcome = 'idle'
            if os.getenv('EABLAGE_INBOX_ENABLED', 'true').lower() not in ('0', 'false', 'off', 'no'):
                monitor.update('pruefen')
                try:
                    outcome = run_one(database, on_start=monitor.processing)
                except Exception as exc:
                    LOG.error('Hintergrund-KI nicht verfügbar (%s, Fehlernummer=%s, SQLSTATE=%s); SQL-Update und Einstellungen prüfen.',
                              type(exc).__name__, getattr(exc, 'errno', None), getattr(exc, 'sqlstate', None))
                    outcome = 'failed'
                if outcome=='failed':
                    monitor.update('pausiert',delay=300,error='Ein KI-Auftrag ist fehlgeschlagen; Details am Dokument oder im Worker-Protokoll prüfen.')
                else:
                    monitor.update('pruefen')
            else:
                monitor.update('deaktiviert')
            stop.wait(300 if outcome == 'failed' else 1 if outcome in ('done', 'stopped') else interval)
    finally:
        monitor.close()


def main():
    logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
    for sig in (signal.SIGINT, signal.SIGTERM):
        signal.signal(sig, lambda *_: stop.set())
    interval = max(5, min(3600, int(os.getenv('EABLAGE_INBOX_INTERVAL', '60'))))
    ai = threading.Thread(target=ai_loop, args=(os.environ['DB_NAME'], interval), name='ollama-worker', daemon=True)
    ai.start()
    previous, completed = {}, {}
    LOG.info('Inbox-Worker gestartet; Prüfintervall %ss.', interval)
    while not stop.is_set():
        if os.getenv('EABLAGE_INBOX_ENABLED', 'true').lower() not in ('0', 'false', 'off', 'no'):
            try:
                previous = scan(previous, completed)
            except Exception:
                LOG.exception('Inbox-Prüfung fehlgeschlagen; nächster Versuch im nächsten Intervall.')
        stop.wait(interval)
    ai.join(timeout=1)

if __name__ == '__main__':
    main()
