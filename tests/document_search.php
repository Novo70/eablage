<?php
require_once __DIR__ . '/web_fixture.php';
// Nur gegen eine ausdrücklich freigegebene lokale Wegwerf-MariaDB ausführen:
// EABLAGE_TEST_DB_PORT=3307 php tests/document_search.php
if (!getenv('EABLAGE_TEST_DB_PORT')) {
    echo "Document search: SKIP (EABLAGE_TEST_DB_PORT required)\n";
    exit(0);
}
$dsn = 'mysql:host=127.0.0.1;port=' . (int)getenv('EABLAGE_TEST_DB_PORT') . ';charset=utf8mb4';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$db = new PDO($dsn, 'root', getenv('EABLAGE_TEST_DB_PASSWORD') ?: '', $options);
$name = 'eablage_search_' . bin2hex(random_bytes(6));
$directory = sys_get_temp_dir() . '/' . $name;
mkdir($directory);
$db->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $db->exec("USE `$name`");
    $db->exec('CREATE TABLE dokumente (DokID INT PRIMARY KEY, Datum DATE, Partner TEXT, Betreff TEXT,
        Nummer TEXT, Tags TEXT, Doktext TEXT, GeloeschtAm DATETIME NULL, doktyp_id INT, kategorie_id INT, kategorie2_id INT)');
    $db->exec(file_get_contents(__DIR__ . '/../sql/update_dokumentnotiz.sql'));
    $db->exec('CREATE TABLE kategorie (id INT PRIMARY KEY, katBez TEXT)');
    $db->exec('CREATE TABLE doktyp (id INT PRIMARY KEY, doktypBez TEXT)');
    $db->exec('CREATE TABLE dokument_nummer (DokumentID INT, Wert VARCHAR(255), Suchwert VARCHAR(255))');
    $db->exec(file_get_contents(__DIR__ . '/../sql/update_document_links.sql'));
    $db->exec("INSERT INTO vorgang (ID, Bezeichnung, Beschreibung) VALUES (1, 'Versicherung – Gebäude', '')");
    $insertNumber=$db->prepare('INSERT INTO dokument_nummer VALUES (?,?,?)');
    $insert = $db->prepare('INSERT INTO dokumente (DokID,Datum,Partner,Betreff,Nummer,Tags,Doktext,GeloeschtAm,doktyp_id,kategorie_id,kategorie2_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $fixtures = [
        [1, '2026-01-01', 'Bank', '', 'AB12345', '', '', null, 1, 1, null],
        [2, '2026-01-02', 'Bank', '', 'ab-123/45', '', '', null, 1, 1, null],
        [3, '2026-01-03', 'Bank', '', 'AB.123 (45)', '', '', null, 1, 1, null],
        [4, '2026-01-04', '', 'AB-123/45', null, '', '', null, 2, 2, null],
        [5, '2026-01-05', '', 'AB12345', null, '', '', null, 2, 2, null],
        [6, '2026-01-06', '', '', null, '', 'AB-123/45', null, 2, 2, null],
        [7, '2026-01-07', 'Bank', '', 'AB12345', '', '', '2026-01-08', 1, 1, null],
        [8, '2026-01-08', '', '', '0012345', '', '', null, 1, 1, null],
        [9, '2026-01-09', '', '', '12345', '', '', null, 1, 1, null],
        [10, '2026-01-10', 'Bank', '', "AB\u{00A0}123\u{2011}45", '', '', null, 1, 2, 1],
    ];
    foreach ($fixtures as $row) { $insert->execute($row); if ($row[4]!==null) $insertNumber->execute([$row[0],$row[4],strtoupper(preg_replace('/[^a-zA-Z0-9]/','',$row[4]))]); }
    $insertNumber->execute([1,'AB12345','AB12345']);
    $insertNumber->execute([4,'VER98765','VER98765']);
    $db->exec('INSERT INTO dokument_vorgang (DokumentID, VorgangID) VALUES (1, 1), (4, 1)');
    eablage_test_copy_web($directory);
    file_put_contents("$directory/app.css", '');
    file_put_contents("$directory/search_results.js", '');
    file_put_contents("$directory/navbar.php", '');
    file_put_contents("$directory/funktionen.php", '<?php
        function eablage_lade_kategorien($db) { return []; }
        function eablage_lade_dokumenttypen($db) { return []; }');
    file_put_contents("$directory/konfiguration.php", '<?php $db_config = new PDO(' .
        var_export($dsn . ';dbname=' . $name, true) . ', "root", getenv("EABLAGE_TEST_DB_PASSWORD") ?: "", ' .
        var_export($options, true) . ');');
    file_put_contents("$directory/run.php", '<?php
        parse_str($argv[1], $_GET); $_REQUEST = $_GET; $_POST = [];
        $_SERVER["QUERY_STRING"] = $argv[1];
        chdir(__DIR__); require "dokumente.php";');

    // Exercise the actual page helpers without duplicating their implementation.
    file_put_contents("$directory/highlight.php", '<?php
        $_GET = $_REQUEST = $_POST = [];
        chdir(__DIR__); ob_start(); require "dokumente.php"; ob_end_clean();
        echo highlight_text($argv[1], json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR));');
    $highlightCases = [
        ['Müller & Söhne GmbH', ['Müller', 'ma'], '<mark>Müller</mark> &amp; Söhne GmbH'],
        ['Rechnung Mai 2026', ['Rechnung', 'ar'], '<mark>Rechnung</mark> Mai 2026'],
        ['Müller & Söhne', ['am'], 'Müller &amp; Söhne'],
        ["O'Brien", ['03'], 'O&#039;Brien'],
        ['<script>alert(1)</script>', ['script', 'alert'], '&lt;<mark>script</mark>&gt;<mark>alert</mark>(1)&lt;/<mark>script</mark>&gt;'],
        ['MÜLLER & Müller', ['müller'], '<mark>MÜLLER</mark> &amp; <mark>Müller</mark>'],
        ['A & B', ['', 'A'], 'A &amp; B'],
        ['AB-123/45 (Test)', ['123/45', '(Test)'], 'AB-<mark>123/45</mark> <mark>(Test)</mark>'],
    ];
    foreach ($highlightCases as [$text, $terms, $expected]) {
        $process = proc_open([PHP_BINARY, "$directory/highlight.php", $text, json_encode($terms)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $actual = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || $errors !== '') throw new RuntimeException($errors);
        if ($actual !== $expected) {
            throw new RuntimeException('Highlight mismatch: ' . json_encode([$text, $terms, $actual], JSON_UNESCAPED_UNICODE));
        }
    }

    $search = function (string $term, array $expected, array $filters = [], ?int $total = null, bool $checkOrder = false) use ($directory): void {
        $query = http_build_query(['Suchbegriff' => $term] + $filters);
        $process = proc_open([PHP_BINARY, "$directory/run.php", $query],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $html = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || $errors !== '') throw new RuntimeException($errors);
        preg_match_all('/href="ansehen\.php\?dokid=(\d+)&amp;return=[^"]*"/', $html, $matches);
        $actual = array_map('intval', $matches[1]);
        if (!$checkOrder) {
            sort($actual);
            sort($expected);
        }
        if ($actual !== $expected) throw new RuntimeException($query . ': ' . json_encode($actual));
        $total = $total ?? count($expected);
        if (!str_contains($html, '<strong>' . $total . '</strong> Treffer gefunden')) {
            throw new RuntimeException('Incorrect count: ' . $query);
        }
    };
    $db->exec("UPDATE dokumente SET Notiz='Terminvereinbarung' WHERE DokID=1");
    $search('', [1, 2, 3, 8, 9, 10], ['Kategorie' => '1', 'Dokumententyp' => '0', 'Partner' => '', 'Betreff' => '', 'Nummer' => '', 'Datumvon' => '', 'Datumbis' => '']);
    $search('Terminvereinbarung', [1]);
    $search('VER-987/65', [4]);
    $search('AB12345', [1, 2, 3, 5, 10], ['Vorgang' => ['invalid'], 'Volltextsuche' => ['invalid']]);
    $search('AB-123/45', [1, 2, 3, 4, 10]);
    $search('AB-123/45', [1, 4], ['Vorgang' => '1']);
    $search('AB-123/45', [], ['Vorgang' => '999']);
    $search('AB12345', [1, 2, 3, 5, 10]);
    $search('ab12345', [1, 2, 3, 5, 10]);
    $search('AB-123/45', [1, 2, 3, 4, 6, 10], ['Volltextsuche' => '1']);
    $search('AB12345', [1, 2, 3, 5, 10], ['Volltextsuche' => '1']);
    $search('Bank AB-123/45', [1, 2, 3, 10]);
    $search('AB 123 45', [1, 2, 3, 4, 5, 10]);
    $search('AB12345 unbekannt', []);
    $search('AB12345', [10], ['Kategorie' => '1', 'Dokumententyp' => '1', 'Datumvon' => '2026-01-10']);
    $search('AB12345', [1, 2], ['Datumbis' => '2026-01-02']);
    $search('00-123/45', [8]);
    $search('-', [2, 4]); // Kein leerer normalisierter Vergleich mit LIKE '%%'.
    $search('()', []);
    $search('AB%unbekannt', []);
    $search('%', []);
    $search('_', []);
    $search('AB_unbekannt', []);
    $search('AB12345', [10, 5, 3, 2, 1], checkOrder: true);
    $search('AB12345', [5, 10, 3, 2, 1], ['sort' => 'subject-asc'], checkOrder: true);
    $search('AB12345', [10, 3, 2, 1, 5], ['sort' => 'partner-asc'], checkOrder: true);
    $search('AB12345', [1, 2, 3, 5, 10], ['sort' => 'date-asc'], checkOrder: true);
    $numberFilters = ['Datumvon' => '2026-01-08', 'Datumbis' => '2026-01-09'];
    $search('12345', [8, 9], $numberFilters + ['sort' => 'number-asc'], checkOrder: true);
    $search('12345', [9, 8], $numberFilters + ['sort' => 'number-desc'], checkOrder: true);
    $search('AB12345', [10, 5, 3, 2, 1], ['sort' => ['invalid']], checkOrder: true);
    foreach (range(100, 154) as $id) {
        $date = (new DateTimeImmutable('2026-02-01'))->modify('+' . ($id - 100) . ' days')->format('Y-m-d');
        $insert->execute([$id, $date, '', '', 'PAGE-123/45', '', '', null, 1, 1, null]);
        $insertNumber->execute([$id,'PAGE-123/45','PAGE12345']);
    }
    $search('PAGE12345', [], ['page' => '2', 'Kategorie' => '2']);
    $search('PAGE12345', [100, 101, 102, 103, 104], ['page' => '2'], 55);
    $search('PAGE12345', range(150, 154), ['sort' => 'date-asc', 'page' => '2'], 55, true);
    if ($db->query('SELECT Nummer FROM dokumente WHERE DokID=2')->fetchColumn() !== 'ab-123/45') {
        throw new RuntimeException('Original number changed');
    }
    echo "Document search: PASS\n";
} finally {
    $db->exec("DROP DATABASE `$name`");
    eablage_test_remove_tree($directory);
}


