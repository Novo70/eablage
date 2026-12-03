<?php
require_once __DIR__ . '/seitenkopf.php';
require_once 'konfiguration.php';
require_once 'csrf.php';
require_once 'funktionen.php';
require_once 'upload_funktionen.php';

const EABLAGE_TEILEN_TTL = 900;
const EABLAGE_TEILEN_MAX = 10;
header('Cache-Control: no-store');
header("Content-Security-Policy: frame-ancestors 'none'; form-action 'self'");

$meldungen = [];
$offen = [];
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: eingang.php', true, 303);
    exit;
}

session_start();
$token = eablage_aktion_token();
$batch = $_SESSION['eablage_teilen'] ?? null;
$aktion = $_GET['aktion'] ?? 'empfangen';

if ($aktion === 'empfangen' && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
    http_response_code(403);
    $meldungen[] = 'Bitte Dateien direkt über das Android-Teilen-Menü übergeben.';
} elseif ($aktion === 'empfangen') {
    // Keep unconfirmed data outside the web root and inbox. Sweep it on new shares.
    $tmp = sys_get_temp_dir();
    foreach (glob($tmp . '/eablage-share-*') ?: [] as $alt) {
        $zeit = @filemtime($alt);
        if ($zeit !== false && $zeit < time() - EABLAGE_TEILEN_TTL) @unlink($alt);
    }
    if (eablage_upload_post_zu_gross()) {
        $meldungen[] = 'Die geteilten Dateien überschreiten zusammen die Uploadgrenze.';
    } else {
        $files = $_FILES['dateien'] ?? [];
        $namen = $files['name'] ?? [];
        $anzahl = is_array($namen) ? count($namen) : 0;
        if ($anzahl === 0) {
            $meldungen[] = 'Android hat keine Dateien übergeben. Bitte PDFs oder Bilder aus der Ursprungs-App teilen.';
        } elseif ($anzahl > EABLAGE_TEILEN_MAX || $anzahl >= (int)ini_get('max_file_uploads')) {
            $meldungen[] = 'Zu viele Dateien ausgewählt. Bitte höchstens ' . min(EABLAGE_TEILEN_MAX, max(1, (int)ini_get('max_file_uploads') - 1)) . ' Dateien auf einmal teilen.';
        } else {
            foreach ($namen as $i => $name) {
                $file = [
                    'name' => $name,
                    'tmp_name' => $files['tmp_name'][$i] ?? null,
                    'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $files['size'][$i] ?? null,
                ];
                try {
                    eablage_upload_pruefen($file);
                    $pfad = tempnam($tmp, 'eablage-share-');
                    if ($pfad === false || !move_uploaded_file($file['tmp_name'], $pfad)) {
                        if ($pfad !== false) @unlink($pfad);
                        throw new RuntimeException('Die Datei konnte nicht zwischengespeichert werden.');
                    }
                    $file['tmp_name'] = $pfad;
                    $offen[] = $file;
                } catch (RuntimeException $e) {
                    $meldungen[] = (is_string($name) ? $name : 'Datei') . ' – ' . $e->getMessage();
                }
            }
        }
    }
    if ($offen) {
        foreach ($batch['files'] ?? [] as $file) @unlink($file['tmp_name']);
        $batch = ['id' => bin2hex(random_bytes(16)), 'expires' => time() + EABLAGE_TEILEN_TTL, 'files' => $offen];
        $_SESSION['eablage_teilen'] = $batch;
    }
} elseif ($aktion === 'bestaetigen' || $aktion === 'abbrechen') {
    try {
        eablage_aktion_pruefen($_POST['aktion_token'] ?? null);
        if (!$batch || $batch['id'] !== ($_POST['batch'] ?? null)) {
            throw new RuntimeException('Diese Auswahl ist nicht mehr verfügbar. Bitte die Dateien erneut teilen.');
        }
        unset($_SESSION['eablage_teilen']);
        foreach ($batch['files'] as $file) {
            try {
                if ($aktion === 'bestaetigen') {
                    if ($batch['expires'] <= time()) throw new RuntimeException('Die Auswahl ist abgelaufen.');
                    eablage_upload_speichern(PFAD_INBOX, $file);
                    $meldungen[] = $file['name'] . ' – In die Inbox übernommen.';
                }
            } catch (RuntimeException $e) {
                $meldungen[] = $file['name'] . ' – ' . $e->getMessage();
            } finally {
                @unlink($file['tmp_name']);
            }
        }
        if ($aktion === 'abbrechen') $meldungen[] = 'Übernahme abgebrochen.';
    } catch (RuntimeException $e) {
        $meldungen[] = $e->getMessage();
    }
}
session_write_close();
?>
<!doctype html>
<html lang="de">
<head><?php eablage_seitenkopf('Geteilte Dateien'); ?></head>
<body>
<main class="container">
    <div class="panel panel-primary" id="ea-share-panel">
        <div class="panel-heading">
            <h1 class="ea-panel-title"><img src="ea_app_192.png" width="32" height="32" alt=""> eAblage · Geteilte Dateien</h1>
        </div>
        <div class="panel-body">
            <?php if ($meldungen): ?>
                <ul class="list-group"><?php foreach ($meldungen as $meldung): ?><li class="list-group-item ea-break-anywhere"><?= h($meldung) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($offen): ?>
                <ul class="list-group"><?php foreach ($offen as $file): ?><li class="list-group-item ea-break-anywhere"><?= h($file['name']) ?></li><?php endforeach; ?></ul>
                <form method="post" action="teilen.php?aktion=bestaetigen">
                    <input type="hidden" name="aktion_token" value="<?= h($token) ?>">
                    <input type="hidden" name="batch" value="<?= h($batch['id']) ?>">
                    <button type="submit" class="btn btn-primary">In Inbox übernehmen</button>
                    <button type="submit" class="btn btn-secondary" formaction="teilen.php?aktion=abbrechen">Abbrechen</button>
                </form>
            <?php else: ?>
                <a class="btn btn-primary" href="eingang.php">Zum Eingang</a>
                <?php if ($aktion === 'bestaetigen'): ?>
                    <button type="button" class="btn btn-secondary" id="ea-share-close">Schließen</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <p id="ea-share-closed" class="alert alert-info" tabindex="-1" hidden>Du kannst eAblage jetzt verlassen.</p>
</main>
<script src="teilen.js?v=<?=filemtime(__DIR__ . '/teilen.js')?>" defer></script>
</body>
</html>
