<?php
// Match the maximum PDF size accepted by the Python document processing service.
const EABLAGE_UPLOAD_MAX_BYTES = 50 * 1024 * 1024;

const EABLAGE_FOTO_TYPEN = [
    'jpg' => [IMAGETYPE_JPEG], 'jpeg' => [IMAGETYPE_JPEG], 'png' => [IMAGETYPE_PNG],
    'webp' => [IMAGETYPE_WEBP], 'tif' => [IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM],
    'tiff' => [IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM],
];

function eablage_upload_max_bytes(): int
{
    $phpLimit = ini_parse_quantity((string)ini_get('upload_max_filesize'));
    $limit = $phpLimit > 0 ? min(EABLAGE_UPLOAD_MAX_BYTES, $phpLimit) : EABLAGE_UPLOAD_MAX_BYTES;
    $postLimit = ini_parse_quantity((string)ini_get('post_max_size'));
    // Reserve multipart headers, filename and action token before accepting a PDF.
    return $postLimit > 0 ? min($limit, max(0, $postLimit - 64 * 1024)) : $limit;
}

function eablage_upload_limit_text(): string
{
    return rtrim(rtrim(number_format(eablage_upload_max_bytes() / (1024 * 1024), 2, ',', ''), '0'), ',') . ' MiB';
}

function eablage_upload_post_zu_gross(): bool
{
    $limit = ini_parse_quantity((string)ini_get('post_max_size'));
    return $limit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit;
}

function eablage_upload_fehler(int $code): string
{
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Die Datei überschreitet die erlaubte Uploadgröße von ' . eablage_upload_limit_text() . '.',
        UPLOAD_ERR_PARTIAL => 'Die Datei wurde nur teilweise übertragen. Bitte erneut hochladen.',
        UPLOAD_ERR_NO_FILE => 'Keine Datei ausgewählt. Bitte eine PDF oder ein Foto auswählen.',
        UPLOAD_ERR_NO_TMP_DIR => 'Das temporäre Uploadverzeichnis fehlt. Web-Container prüfen.',
        UPLOAD_ERR_CANT_WRITE => 'Die hochgeladene Datei konnte nicht zwischengespeichert werden. Speicherplatz und Schreibrechte prüfen.',
        UPLOAD_ERR_EXTENSION => 'Der Upload wurde durch eine PHP-Erweiterung abgebrochen. Web-Container-Protokoll prüfen.',
        default => 'Die Datei konnte nicht hochgeladen werden. Bitte erneut versuchen.',
    };
}

function eablage_upload_ziel_belegt(string $ordner, string $name): bool
{
    $basis = pathinfo(basename($name), PATHINFO_FILENAME);
    foreach (new DirectoryIterator($ordner) as $datei) {
        $ext = strtolower($datei->getExtension());
        if (($ext === 'pdf' || isset(EABLAGE_FOTO_TYPEN[$ext]))
            && pathinfo($datei->getFilename(), PATHINFO_FILENAME) === $basis) {
            return true;
        }
    }
    return false;
}

function eablage_upload_pruefen(array $file): void
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException(eablage_upload_fehler(is_int($error) ? $error : UPLOAD_ERR_NO_FILE));
    }
    $name = $file['name'] ?? null;
    if (!is_string($name) || strlen($name) > 255 || basename(str_replace('\\', '/', $name)) !== $name
        || preg_match('/[\x00-\x1f\x7f]/', $name) || pathinfo($name, PATHINFO_FILENAME) === '') {
        throw new RuntimeException('Ungültiger Dateiname.');
    }
    if (!is_string($file['tmp_name'] ?? null) || $file['tmp_name'] === '') {
        throw new RuntimeException('Die Upload-Datei fehlt.');
    }
    $groesse = $file['size'] ?? null;
    if (!is_int($groesse) || $groesse <= 0) throw new RuntimeException('Die Datei ist leer oder unvollständig.');
    if ($groesse > eablage_upload_max_bytes()) throw new RuntimeException(eablage_upload_fehler(UPLOAD_ERR_INI_SIZE));

    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'pdf') {
        if (@file_get_contents($file['tmp_name'], false, null, 0, 5) !== '%PDF-') {
            throw new RuntimeException('Die Datei hat keinen PDF-Dateikopf.');
        }
        return;
    }
    if (!isset(EABLAGE_FOTO_TYPEN[$ext])) {
        throw new RuntimeException('Bitte PDF, JPEG, PNG, WebP oder TIFF auswählen.');
    }
    $info = @getimagesize($file['tmp_name']);
    if (!in_array($info[2] ?? null, EABLAGE_FOTO_TYPEN[$ext], true)) {
        throw new RuntimeException('Das Bild ist nicht lesbar oder das Bildformat passt nicht zur Dateiendung.');
    }
}

function eablage_upload_speichern(string $ordner, array $file): void
{
    eablage_upload_pruefen($file);
    if (eablage_upload_ziel_belegt($ordner, $file['name'])) {
        throw new RuntimeException('Der PDF-Zielname ist bereits belegt. Bitte die Datei umbenennen oder den vorhandenen Eingang zuerst verarbeiten.');
    }
    $zielPfad = rtrim($ordner, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $file['name'];
    $fehler = 'Fehler beim Speichern der Datei im Eingang. Stimmen die Ordnerrechte?';
    $ziel = @fopen($zielPfad, 'xb');
    if ($ziel === false) {
        throw new RuntimeException(file_exists($zielPfad) ? 'Eine Datei mit diesem Namen liegt bereits im Eingang.' : $fehler);
    }
    $quelle = @fopen($file['tmp_name'], 'rb');
    $geschrieben = $quelle !== false && flock($ziel, LOCK_EX) ? @stream_copy_to_stream($quelle, $ziel) : false;
    if ($quelle !== false) fclose($quelle);
    $vollstaendig = $geschrieben === $file['size'] && @fflush($ziel);
    if (!fclose($ziel) || !$vollstaendig) {
        @unlink($zielPfad);
        throw new RuntimeException($fehler);
    }
}
