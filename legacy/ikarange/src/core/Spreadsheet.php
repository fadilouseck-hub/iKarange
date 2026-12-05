<?php

/**
 * Generic spreadsheet reader / writer without dependencies (no composer): Excel 2007+ (.xlsx) and CSV. Used by the
 * back-office imports and exports (medical matrix, catalogues of acts and medications…). No database and no JSON
 * response: user-facing problems are thrown as InvalidArgumentException with a French message, callers turn them into
 * their own responses (send() is the only method that writes HTTP output).
 *
 * Load it with require_once where it is needed (not from Subscription/autoload.php).
 *
 * Reading — read($path, $originalName, $opts): list<list<string>>
 *   Index i is row i + 1 of the sheet (missing rows are []), cells are trimmed strings, trailing empty cells dropped.
 *   - .xlsx (sniffed from the content, not the name): first visible sheet, or $opts['sheet'] by name, located through
 *     the workbook relationships; shared strings (rich-text runs joined, phonetic runs ignored), inline strings,
 *     booleans ('1'/'0'), formulas (their cached value), errors ('#N/A'…), numbers (integral values without float
 *     noise: 11.999999999999998 → '12'). ZipArchive + XMLReader with LIBXML_NONET; a part with a DTD is refused; every
 *     part is size-checked before it is inflated (zip bombs); rows and columns are capped.
 *   - CSV: UTF-8 (with or without BOM), UTF-16 (BOM or NUL pattern) or Windows-1252 (French Excel's "CSV (séparateur :
 *     point-virgule)"); separator ';', tab or ',' detected on the first lines; old Mac CR line endings; the "'" that
 *     toCsv() puts before = + - @ is removed.
 *   - refused with a clear message: .xls / password-protected workbooks (OLE), .ods / Numbers, HTML or XML "Excel"
 *     exports, binary files.
 *   $opts: sheet (name), maxBytes, maxPartBytes, maxRows, maxCols, maxCells (non-empty cells, memory guard).
 *
 * Writing — toXlsx($rows, $sheetName, $opts) / toCsv($rows): the file's bytes; send($bytes, $filename) streams it.
 *   Cells: string → text (an .xlsx never contains a formula), int/float → number, bool → Oui/Non, null/'' → empty.
 *   CSV: UTF-8 BOM, ';', CRLF, decimal comma, "'" before text starting with = + - @ tab CR (formula injection).
 *   toXlsx $opts: title (row indexes, large bold), bold (row indexes, bold on a light fill), widths [col => chars],
 *   freeze (number of top rows kept visible), autoFilter ('A1:D20'), lists [['range' => 'D2:D9 F2:F9', 'values' =>
 *   ['Oui', 'Non']]] (drop-down validation).
 *
 * Mapping — header labels matched case- and accent-insensitively with aliases (catalogue importers):
 *   normalizeLabel(), mapHeader($headerRow, $columns), findHeader(), records($rows, $columns, $required),
 *   parseBool() (strict Oui/Non), parseNumber().
 */
final class Spreadsheet
{
    public const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    public const CSV_MIME = 'text/csv; charset=utf-8';
    /** Largest file read() accepts (bytes). */
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;
    /** Largest uncompressed .xlsx part (sheet, shared strings…) that is inflated: zip-bomb guard. */
    public const MAX_PART_BYTES = 40 * 1024 * 1024;
    /** Rows with a value read at most (more is an error) and columns read at most (further cells are ignored). */
    public const MAX_ROWS = 20000;
    public const MAX_COLS = 200;
    /** Non-empty cells read at most (a small, highly compressed file could otherwise exhaust the memory). */
    public const MAX_CELLS = 400000;

    public const MSG_OLD_EXCEL = 'Ancien format Excel (.xls) ou classeur protégé par mot de passe : enregistrez le fichier au format Excel (.xlsx) ou CSV, sans mot de passe.';
    public const MSG_ODS = 'Format OpenDocument / Numbers non pris en charge : enregistrez le fichier au format Excel (.xlsx) ou CSV.';
    public const MSG_UNKNOWN = 'Format de fichier non reconnu : utilisez un fichier Excel (.xlsx) ou CSV.';
    public const MSG_NO_ZIP = 'Format Excel indisponible sur ce serveur (extension zip ou xml) : utilisez le format CSV.';
    public const MSG_TOO_MANY_CELLS = 'Fichier trop volumineux : trop de cellules remplies.';

    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** Lower-case accented letters → ASCII (no intl/Normalizer on the servers). */
    private const FOLD = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe', 'ù' => 'u', 'ú' => 'u',
        'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss', '’' => "'", '‘' => "'", '–' => '-', '—' => '-',
    ];
    private const TRUE_WORDS = ['oui', 'o', 'x', 'yes', '1', 'vrai', 'true'];
    private const FALSE_WORDS = ['', 'non', 'n', 'no', '0', 'faux', 'false'];

    // ── Reading ─────────────────────────────────────────

    /**
     * Reads the first sheet of an .xlsx file or a CSV file (the format is sniffed from the content).
     * @param string|null $originalName the uploaded file's name (only used to explain a refused format)
     * @return list<list<string>>
     * @throws InvalidArgumentException French, user-facing
     */
    public static function read(string $path, ?string $originalName = null, array $opts = []): array
    {
        if (!is_file($path) || !is_readable($path)) throw new InvalidArgumentException('Fichier introuvable ou illisible.');
        $size = (int)filesize($path);
        $maxBytes = (int)($opts['maxBytes'] ?? self::MAX_FILE_BYTES);
        if ($size > $maxBytes) throw new InvalidArgumentException('Fichier trop volumineux (' . self::megabytes($maxBytes) . ' maximum).');
        if ($size === 0) throw new InvalidArgumentException('Fichier vide.');
        $head = (string)file_get_contents($path, false, null, 0, 512);
        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) throw new InvalidArgumentException(self::MSG_OLD_EXCEL);
        if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06")) return self::readXlsx($path, $opts);
        if (str_starts_with($head, '%PDF') || str_starts_with($head, "\x89PNG") || str_starts_with($head, "\xFF\xD8\xFF")) {
            throw new InvalidArgumentException(self::MSG_UNKNOWN);
        }
        $start = strtolower(ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head));
        if (str_starts_with($start, '<')) {
            // "Excel" exports of some applications are HTML tables or Excel 2003 XML: not readable here.
            throw new InvalidArgumentException('Ce fichier n\'est pas un vrai classeur Excel : ouvrez-le dans Excel et enregistrez-le au format Excel (.xlsx) ou CSV.');
        }
        $ext = strtolower(pathinfo((string)($originalName ?? $path), PATHINFO_EXTENSION));
        if (in_array($ext, ['ods', 'numbers'], true)) throw new InvalidArgumentException(self::MSG_ODS);
        return self::readCsv($path, $opts);
    }

    /**
     * Reads one sheet of an .xlsx file: $opts['sheet'] (name, case- and accent-insensitive) or the first visible one.
     * @return list<list<string>>
     */
    public static function readXlsx(string $path, array $opts = []): array
    {
        if (!class_exists('ZipArchive') || !class_exists('XMLReader')) throw new InvalidArgumentException(self::MSG_NO_ZIP);
        $maxPart = (int)($opts['maxPartBytes'] ?? self::MAX_PART_BYTES);
        $zip = new ZipArchive();
        if ($zip->open($path, defined('ZipArchive::RDONLY') ? ZipArchive::RDONLY : 0) !== true) {
            throw new InvalidArgumentException('Fichier Excel illisible (archive .xlsx endommagée).');
        }
        try {
            if ($zip->locateName('mimetype') !== false && str_contains(self::part($zip, 'mimetype', 4096), 'opendocument')) {
                throw new InvalidArgumentException(self::MSG_ODS);
            }
            $workbook = 'xl/workbook.xml';
            if ($zip->locateName('_rels/.rels') !== false) {
                foreach (self::relationships(self::part($zip, '_rels/.rels', $maxPart), '') as $rel) {
                    if (str_ends_with($rel['type'], '/officeDocument')) {
                        $workbook = $rel['target'];
                        break;
                    }
                }
            }
            if ($zip->locateName($workbook) === false) {
                throw new InvalidArgumentException($zip->locateName('index.xml') !== false ? self::MSG_ODS : 'Ce fichier n\'est pas un classeur Excel (.xlsx).');
            }
            $dir = str_contains($workbook, '/') ? substr($workbook, 0, (int)strrpos($workbook, '/')) : '';
            $relsPath = ($dir !== '' ? $dir . '/' : '') . '_rels/' . basename($workbook) . '.rels';
            $rels = $zip->locateName($relsPath) !== false ? self::relationships(self::part($zip, $relsPath, $maxPart), $dir) : [];

            $sheets = self::workbookSheets(self::part($zip, $workbook, $maxPart));
            $wanted = isset($opts['sheet']) ? self::normalizeLabel((string)$opts['sheet']) : null;
            $chosen = null;
            foreach ($sheets as $sheet) {
                if ($wanted !== null ? self::normalizeLabel($sheet['name']) === $wanted : !in_array($sheet['state'], ['hidden', 'veryHidden'], true)) {
                    $chosen = $sheet;
                    break;
                }
            }
            if ($wanted !== null && !$chosen) throw new InvalidArgumentException('Feuille « ' . mb_substr((string)$opts['sheet'], 0, 40) . ' » introuvable dans le classeur.');
            $chosen ??= $sheets[0] ?? null;
            $target = $chosen && isset($rels[$chosen['rid']]) ? $rels[$chosen['rid']]['target'] : ($dir !== '' ? $dir . '/' : '') . 'worksheets/sheet1.xml';
            if ($zip->locateName($target) === false) throw new InvalidArgumentException('Fichier Excel incomplet (feuille introuvable).');

            $sharedPath = ($dir !== '' ? $dir . '/' : '') . 'sharedStrings.xml';
            foreach ($rels as $rel) {
                if (str_ends_with($rel['type'], '/sharedStrings')) $sharedPath = $rel['target'];
            }
            $shared = $zip->locateName($sharedPath) !== false ? self::sharedStrings(self::part($zip, $sharedPath, $maxPart)) : [];
            return self::sheetRows(self::part($zip, $target, $maxPart), $shared, (int)($opts['maxRows'] ?? self::MAX_ROWS),
                (int)($opts['maxCols'] ?? self::MAX_COLS), (int)($opts['maxCells'] ?? self::MAX_CELLS));
        } finally {
            $zip->close();
        }
    }

    /** Reads a CSV file (see parseCsv()). @return list<list<string>> */
    public static function readCsv(string $path, array $opts = []): array
    {
        $content = @file_get_contents($path);
        if ($content === false) throw new InvalidArgumentException('Fichier introuvable ou illisible.');
        return self::parseCsv($content, $opts);
    }

    /**
     * Parses CSV text: encoding (UTF-8, UTF-16, Windows-1252) and separator (';', tab, ',') are detected.
     * $opts: delimiter (forces it), maxRows, maxCols, maxCells.
     * @return list<list<string>>
     */
    public static function parseCsv(string $content, array $opts = []): array
    {
        $content = self::decodeText($content);
        $delimiter = (string)($opts['delimiter'] ?? self::detectDelimiter($content));
        $maxRows = (int)($opts['maxRows'] ?? self::MAX_ROWS);
        $maxCols = (int)($opts['maxCols'] ?? self::MAX_COLS);
        $maxCells = (int)($opts['maxCells'] ?? self::MAX_CELLS);
        $cellCount = 0;
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $rows = [];
        try {
            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $line = [];
                foreach (array_slice($cells, 0, $maxCols) as $cell) $line[] = self::cleanCell((string)$cell);
                while ($line && end($line) === '') array_pop($line);
                if ($line && count($rows) >= $maxRows) throw new InvalidArgumentException('Fichier trop long : ' . $maxRows . ' lignes maximum.');
                $cellCount += count($line);
                if ($cellCount > $maxCells) throw new InvalidArgumentException(self::MSG_TOO_MANY_CELLS);
                $rows[] = $line;
            }
        } finally {
            fclose($handle);
        }
        while ($rows && end($rows) === []) array_pop($rows);
        return $rows;
    }

    // ── Writing ─────────────────────────────────────────

    /**
     * One-sheet .xlsx workbook. @param list<list<mixed>> $rows @return string the file's bytes
     */
    public static function toXlsx(array $rows, string $sheetName = 'Feuille1', array $opts = []): string
    {
        $sheetName = self::sheetName($sheetName);
        $titles = array_flip(array_map('intval', (array)($opts['title'] ?? [])));
        $bold = array_flip(array_map('intval', (array)($opts['bold'] ?? [])));
        $xml = [];
        $maxCol = 0;
        $rowCount = 0;
        foreach (array_values($rows) as $r => $row) {
            $cells = '';
            $style = isset($titles[$r]) ? ' s="2"' : (isset($bold[$r]) ? ' s="1"' : '');
            foreach (array_values((array)$row) as $c => $value) {
                if ($value === null || $value === '' || $c >= 16384) continue;
                $ref = self::columnName($c) . ($r + 1);
                if (is_int($value) || (is_float($value) && is_finite($value))) {
                    $cells .= '<c r="' . $ref . '"' . $style . '><v>' . self::xmlNumber($value) . '</v></c>';
                } else {
                    $text = self::xmlText(self::textOf($value));
                    if ($text === '') continue;
                    $cells .= '<c r="' . $ref . '"' . $style . ' t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
                }
                $maxCol = max($maxCol, $c);
            }
            if ($cells !== '') $xml[] = '<row r="' . ($r + 1) . '">' . $cells . '</row>';
            $rowCount = $r + 1;
        }
        $dimension = 'A1:' . self::columnName($maxCol) . max(1, $rowCount);

        $views = '<sheetViews><sheetView workbookViewId="0"';
        $freeze = (int)($opts['freeze'] ?? 0);
        $views .= $freeze > 0
            ? '><pane ySplit="' . $freeze . '" topLeftCell="A' . ($freeze + 1) . '" activePane="bottomLeft" state="frozen"/><selection pane="bottomLeft"/></sheetView></sheetViews>'
            : '/></sheetViews>';
        $cols = '';
        foreach ((array)($opts['widths'] ?? []) as $col => $width) {
            $n = (int)$col + 1;
            $cols .= '<col min="' . $n . '" max="' . $n . '" width="' . self::xmlNumber((float)$width) . '" customWidth="1"/>';
        }
        $filter = isset($opts['autoFilter']) && self::isRange((string)$opts['autoFilter']) ? (string)$opts['autoFilter'] : null;
        $validations = '';
        $count = 0;
        foreach ((array)($opts['lists'] ?? []) as $list) {
            $values = array_map('strval', (array)($list['values'] ?? []));
            $joined = implode(',', $values);
            $range = trim((string)($list['range'] ?? ''));
            // Literal lists: no comma or quote inside a value, 255 characters at most (Excel's limit).
            if (!$values || strlen($joined) > 255 || preg_match('/[",]/', implode('', $values)) || !self::isRange($range)) continue;
            $validations .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorTitle="Valeur invalide" error="'
                . self::xmlText('Choisissez une valeur de la liste : ' . implode(' / ', $values) . '.') . '" sqref="' . $range . '"><formula1>'
                . self::xmlText('"' . $joined . '"') . '</formula1></dataValidation>';
            $count++;
        }
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="' . self::NS_MAIN . '" xmlns:r="' . self::NS_REL . '">'
            . '<dimension ref="' . $dimension . '"/>' . $views . '<sheetFormatPr defaultRowHeight="15"/>'
            . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>' . implode('', $xml) . '</sheetData>'
            . ($filter ? '<autoFilter ref="' . $filter . '"/>' : '')
            . ($count ? '<dataValidations count="' . $count . '">' . $validations . '</dataValidations>' : '')
            . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            . '</worksheet>';

        $quotedName = "'" . str_replace("'", "''", $sheetName) . "'";
        $definedNames = $filter
            ? '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">'
                . self::xmlText($quotedName . '!' . self::absoluteRange($filter)) . '</definedName></definedNames>'
            : '';
        $parts = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="' . self::NS_PKG_REL . '">'
                . '<Relationship Id="rId1" Type="' . self::NS_REL . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<workbook xmlns="' . self::NS_MAIN . '" xmlns:r="' . self::NS_REL . '">'
                . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="28800" windowHeight="16000"/></bookViews>'
                . '<sheets><sheet name="' . self::xmlText($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>' . $definedNames . '</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="' . self::NS_PKG_REL . '">'
                . '<Relationship Id="rId1" Type="' . self::NS_REL . '/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="' . self::NS_REL . '/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => self::stylesXml(),
            'xl/worksheets/sheet1.xml' => $sheet,
        ];
        return !empty($opts['pureZip']) || !class_exists('ZipArchive') ? self::zipPure($parts) : self::zipNative($parts);
    }

    /** CSV for Excel in French: UTF-8 BOM, ';', CRLF, decimal comma, formula-injection guard. @return string bytes */
    public static function toCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            $cells = [];
            foreach (array_values((array)$row) as $value) $cells[] = self::csvCell($value);
            fputcsv($handle, $cells, ';', '"', '', "\r\n");
        }
        rewind($handle);
        $out = (string)stream_get_contents($handle);
        fclose($handle);
        return $out;
    }

    /** Sends a generated file as a download (private, never cached) and stops. */
    public static function send(string $bytes, string $filename): never
    {
        $type = match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'xlsx' => self::XLSX_MIME,
            'csv' => self::CSV_MIME,
            'json' => 'application/json; charset=utf-8',
            default => 'application/octet-stream',
        };
        $ascii = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename), '_') ?: 'export';
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Content-Length: ' . strlen($bytes));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo $bytes;
        exit;
    }

    // ── Header mapping and values ───────────────────────

    /** "Niv. 3 : Taux %" → "niv 3 taux": lower case, accents folded, any other character a single space. */
    public static function normalizeLabel(string $label): string
    {
        $s = strtr(mb_strtolower(trim($label), 'UTF-8'), self::FOLD);
        return trim((string)preg_replace('/[^a-z0-9]+/', ' ', $s));
    }

    /**
     * Maps the cells of a header row to canonical keys.
     * @param array<string, string|list<string>> $columns canonical key → accepted labels (the first is the official one)
     * @return array<string,int> canonical key → column index (columns found only; the first matching column wins)
     */
    public static function mapHeader(array $headerRow, array $columns): array
    {
        $aliases = [];
        foreach ($columns as $key => $labels) {
            foreach ((array)$labels as $label) {
                $normalized = self::normalizeLabel((string)$label);
                if ($normalized !== '' && !isset($aliases[$normalized])) $aliases[$normalized] = (string)$key;
            }
        }
        $map = [];
        foreach (array_values($headerRow) as $index => $cell) {
            $normalized = self::normalizeLabel((string)$cell);
            if ($normalized === '' || !isset($aliases[$normalized])) continue;
            $map[$aliases[$normalized]] ??= $index;
        }
        return $map;
    }

    /**
     * The first row (among the first $scan rows) whose cells contain every required column.
     * @return array{index:int, map:array<string,int>}|null index = 0-based row index
     */
    public static function findHeader(array $rows, array $columns, array $required, int $scan = 20): ?array
    {
        foreach (array_slice($rows, 0, $scan, true) as $index => $row) {
            if (!$row) continue;
            $map = self::mapHeader($row, $columns);
            if ($map && !array_diff($required, array_keys($map))) return ['index' => (int)$index, 'map' => $map];
        }
        return null;
    }

    /**
     * Rows below the header as records keyed by canonical names (blank rows skipped). For catalogue importers.
     * @param array<string, string|list<string>> $columns canonical key → accepted labels (first = official label)
     * @param list<string> $required keys the header must contain
     * @return array{headerLine:int, columns:array<string,int>, records:list<array{line:int, values:array<string,string>}>}
     *         line numbers are the spreadsheet's (1-based)
     * @throws InvalidArgumentException when no header row with the required columns is found
     */
    public static function records(array $rows, array $columns, array $required = [], int $scan = 20): array
    {
        $header = self::findHeader($rows, $columns, $required, $scan);
        if (!$header) {
            $labels = array_map(fn($key) => '« ' . (is_array($columns[$key] ?? null) ? $columns[$key][0] : ($columns[$key] ?? $key)) . ' »', $required);
            throw new InvalidArgumentException('Ligne d\'en-tête introuvable : colonnes attendues ' . implode(', ', $labels) . '.');
        }
        $records = [];
        foreach ($rows as $index => $row) {
            if ($index <= $header['index']) continue;
            $values = [];
            $filled = false;
            foreach ($header['map'] as $key => $col) {
                $values[$key] = (string)($row[$col] ?? '');
                if ($values[$key] !== '') $filled = true;
            }
            if ($filled) $records[] = ['line' => (int)$index + 1, 'values' => $values];
        }
        return ['headerLine' => $header['index'] + 1, 'columns' => $header['map'], 'records' => $records];
    }

    /** Strict yes/no: oui/o/x/yes/1/vrai/true → true; non/n/no/0/faux/false/empty → false; anything else → null. */
    public static function parseBool(string $value): ?bool
    {
        $v = strtr(mb_strtolower(trim($value), 'UTF-8'), self::FOLD);
        if (in_array($v, self::TRUE_WORDS, true)) return true;
        if (in_array($v, self::FALSE_WORDS, true)) return false;
        return null;
    }

    /**
     * "1 234,5" / "1234.5" / "1.234,5" / "12 %" ($percent) → float; null when empty or not a number. Spaces (also
     * non-breaking) are ignored; a single ',' or '.' is the decimal mark; when both appear the last one is.
     */
    public static function parseNumber(string $value, bool $percent = false): ?float
    {
        $s = (string)preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', '', $value);
        if ($percent && str_ends_with($s, '%')) $s = substr($s, 0, -1);
        if ($s === '') return null;
        $commas = substr_count($s, ',');
        $dots = substr_count($s, '.');
        if ($commas && $dots) {
            $decimal = strrpos($s, ',') > strrpos($s, '.') ? ',' : '.';
            if (substr_count($s, $decimal) > 1) return null;
            $s = str_replace($decimal === ',' ? '.' : ',', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif ($commas > 1) {
            $s = str_replace(',', '', $s);
        } elseif ($commas === 1) {
            $s = str_replace(',', '.', $s);
        } elseif ($dots > 1) {
            $s = str_replace('.', '', $s);
        }
        if (!is_numeric($s)) return null;
        $f = (float)$s;
        return is_finite($f) ? $f : null;
    }

    /** 0 → "A", 26 → "AA". */
    public static function columnName(int $index): string
    {
        $name = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) $name = chr(65 + ($n - 1) % 26) . $name;
        return $name;
    }

    /** "A" → 0, "AA" → 26. */
    public static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) $n = $n * 26 + (ord($ch) - 64);
        return $n - 1;
    }

    // ── Internals: xlsx ─────────────────────────────────

    /** A part of the archive, refused when its declared uncompressed size is above $max (inflates at most that). */
    private static function part(ZipArchive $zip, string $name, int $max): string
    {
        $stat = $zip->statName($name);
        if ($stat === false) throw new InvalidArgumentException('Fichier Excel incomplet.');
        if ((int)$stat['size'] > $max) throw new InvalidArgumentException('Fichier Excel trop volumineux une fois décompressé.');
        if ((int)$stat['size'] === 0) return '';
        $content = $zip->getFromName($name, (int)$stat['size']);
        if ($content === false) throw new InvalidArgumentException('Fichier Excel illisible (archive .xlsx endommagée).');
        return $content;
    }

    /** XMLReader on a part: no network, no DTD (entity expansion), libxml errors collected, not printed. */
    private static function xml(string $content): XMLReader
    {
        if (stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('Fichier Excel refusé (déclaration DTD).');
        }
        $reader = new XMLReader();
        if (!$reader->XML($content, null, LIBXML_NONET | LIBXML_COMPACT)) throw new InvalidArgumentException('Fichier Excel illisible (XML invalide).');
        return $reader;
    }

    /** Runs an XMLReader loop with libxml errors collected; any parse error → InvalidArgumentException. */
    private static function parseXml(string $content, callable $loop): mixed
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $reader = self::xml($content);
            $result = $loop($reader);
            $reader->close();
            foreach (libxml_get_errors() as $error) {
                if ($error->level >= LIBXML_ERR_ERROR) throw new InvalidArgumentException('Fichier Excel illisible (XML invalide).');
            }
            return $result;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return array<string, array{type:string, target:string}> relationship id → type, target (resolved path) */
    private static function relationships(string $xml, string $baseDir): array
    {
        return self::parseXml($xml, function (XMLReader $reader) use ($baseDir) {
            $rels = [];
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Relationship') continue;
                if (strcasecmp((string)$reader->getAttribute('TargetMode'), 'External') === 0) continue;
                $id = (string)$reader->getAttribute('Id');
                $target = (string)$reader->getAttribute('Target');
                if ($id === '' || $target === '') continue;
                $rels[$id] = ['type' => (string)$reader->getAttribute('Type'), 'target' => self::resolvePath($baseDir, $target)];
            }
            return $rels;
        });
    }

    /** @return list<array{name:string, rid:string, state:string}> sheets in workbook order */
    private static function workbookSheets(string $xml): array
    {
        return self::parseXml($xml, function (XMLReader $reader) {
            $sheets = [];
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'sheet') continue;
                $sheet = ['name' => '', 'rid' => '', 'state' => ''];
                if ($reader->moveToFirstAttribute()) {
                    do {
                        if ($reader->localName === 'id' && $reader->namespaceURI !== '') $sheet['rid'] = $reader->value;
                        elseif ($reader->namespaceURI === '' && $reader->localName === 'name') $sheet['name'] = $reader->value;
                        elseif ($reader->namespaceURI === '' && $reader->localName === 'state') $sheet['state'] = $reader->value;
                    } while ($reader->moveToNextAttribute());
                    $reader->moveToElement();
                }
                $sheets[] = $sheet;
            }
            return $sheets;
        });
    }

    /** @return list<string> shared strings: rich-text runs joined, phonetic runs (rPh) ignored */
    private static function sharedStrings(string $xml): array
    {
        return self::parseXml($xml, function (XMLReader $reader) {
            $strings = [];
            $current = null;
            $inText = false;
            $phoneticDepth = null;
            while ($reader->read()) {
                $type = $reader->nodeType;
                if ($type === XMLReader::ELEMENT) {
                    $name = $reader->localName;
                    if ($name === 'si') {
                        if ($reader->isEmptyElement) $strings[] = '';
                        else $current = '';
                    } elseif ($name === 't') {
                        $inText = !$reader->isEmptyElement;
                    } elseif ($name === 'rPh' && !$reader->isEmptyElement) {
                        $phoneticDepth = $reader->depth;
                    }
                } elseif ($type === XMLReader::END_ELEMENT) {
                    $name = $reader->localName;
                    if ($name === 'si') {
                        $strings[] = $current ?? '';
                        $current = null;
                    } elseif ($name === 't') {
                        $inText = false;
                    } elseif ($name === 'rPh' && $phoneticDepth !== null && $reader->depth === $phoneticDepth) {
                        $phoneticDepth = null;
                    }
                } elseif ($inText && $current !== null && $phoneticDepth === null && self::isText($type)) {
                    $current .= $reader->value;
                }
            }
            return $strings;
        });
    }

    /** @return list<list<string>> */
    private static function sheetRows(string $xml, array $shared, int $maxRows, int $maxCols, int $maxCells): array
    {
        $cells = self::parseXml($xml, function (XMLReader $reader) use ($shared, $maxRows, $maxCols, $maxCells) {
            $cells = [];
            $count = 0;
            $row = -1;
            $col = -1;
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT) continue;
                if ($reader->localName === 'row') {
                    $r = (int)$reader->getAttribute('r');
                    $row = $r > 0 ? $r - 1 : $row + 1;
                    $col = -1;
                    continue;
                }
                if ($reader->localName !== 'c') continue;
                $ref = (string)$reader->getAttribute('r');
                $type = (string)$reader->getAttribute('t');
                $col = $ref !== '' && preg_match('/^\$?([A-Za-z]{1,3})\$?\d*$/', $ref, $m) ? self::columnIndex($m[1]) : $col + 1;
                if ($ref !== '' && preg_match('/(\d+)$/', $ref, $m) && (int)$m[1] > 0) $row = (int)$m[1] - 1;
                $row = max(0, $row);
                [$v, $text] = self::cellContent($reader);
                $value = match ($type) {
                    's' => ctype_digit(trim($v)) ? ($shared[(int)trim($v)] ?? '') : '',
                    'inlineStr' => $text !== '' ? $text : $v,
                    'b' => trim($v) === '1' ? '1' : '0',
                    'str', 'e', 'd' => $v,
                    default => self::numberText($v),
                };
                $value = self::cleanCell($value);
                if ($value === '' || $col >= $maxCols) continue;
                if ($row >= $maxRows) throw new InvalidArgumentException('Fichier trop long : ' . $maxRows . ' lignes maximum.');
                if (!isset($cells[$row][$col]) && ++$count > $maxCells) throw new InvalidArgumentException(self::MSG_TOO_MANY_CELLS);
                $cells[$row][$col] = $value;
            }
            return $cells;
        });
        if (!$cells) return [];
        $rows = array_fill(0, max(array_keys($cells)) + 1, []);
        foreach ($cells as $r => $line) {
            $out = [];
            for ($c = 0, $last = max(array_keys($line)); $c <= $last; $c++) $out[] = $line[$c] ?? '';
            $rows[$r] = $out;
        }
        return $rows;
    }

    /** Reads a <c> element: [text of <v>, text of the inline string <is> (phonetic runs ignored)]; the formula is skipped. */
    private static function cellContent(XMLReader $reader): array
    {
        $v = '';
        $text = '';
        if ($reader->isEmptyElement) return [$v, $text];
        $depth = $reader->depth;
        $in = null;
        $phoneticDepth = null;
        while ($reader->read()) {
            $type = $reader->nodeType;
            if ($type === XMLReader::END_ELEMENT) {
                if ($reader->depth === $depth) break;
                if ($reader->localName === 'rPh' && $reader->depth === $phoneticDepth) $phoneticDepth = null;
                if (in_array($reader->localName, ['v', 't'], true)) $in = null;
            } elseif ($type === XMLReader::ELEMENT) {
                $name = $reader->localName;
                if ($name === 'rPh' && !$reader->isEmptyElement) $phoneticDepth = $reader->depth;
                elseif ($name === 'v' || $name === 't') $in = $reader->isEmptyElement ? null : $name;
            } elseif ($in !== null && self::isText($type)) {
                if ($in === 'v') $v .= $reader->value;
                elseif ($phoneticDepth === null) $text .= $reader->value;
            }
        }
        return [$v, $text];
    }

    private static function isText(int $type): bool
    {
        return in_array($type, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true);
    }

    /** Number cell: integral values without float noise ("11.999999999999998" → "12"), others as stored. */
    private static function numberText(string $v): string
    {
        $v = trim($v);
        if ($v === '' || !is_numeric($v) || preg_match('/^-?\d+$/', $v)) return $v;
        $f = (float)$v;
        if (is_finite($f) && abs($f) < 1e15 && abs($f - round($f)) < 1e-9) return (string)(int)round($f);
        return $v;
    }

    private static function resolvePath(string $baseDir, string $target): string
    {
        $target = str_replace('\\', '/', $target);
        $path = str_starts_with($target, '/') ? $target : ($baseDir !== '' ? $baseDir . '/' : '') . $target;
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') array_pop($parts);
            else $parts[] = $segment;
        }
        return implode('/', $parts);
    }

    private static function stylesXml(): string
    {
        $font = fn(string $extra, int $size) => '<font>' . $extra . '<sz val="' . $size . '"/><name val="Calibri"/><family val="2"/></font>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="' . self::NS_MAIN . '">'
            . '<fonts count="3">' . $font('', 11) . $font('<b/>', 11) . $font('<b/>', 13) . '</fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF4"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /** ZipArchive into a temporary file, read back, removed. */
    private static function zipNative(array $parts): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
        if ($tmp === false) throw new RuntimeException('Impossible de créer le fichier Excel (dossier temporaire).');
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Impossible de créer le fichier Excel.');
            foreach ($parts as $name => $content) $zip->addFromString($name, $content);
            $zip->close();
            $bytes = file_get_contents($tmp);
            if ($bytes === false) throw new RuntimeException('Impossible de lire le fichier Excel généré.');
            return $bytes;
        } finally {
            @unlink($tmp);
        }
    }

    /** Minimal ZIP writer (deflate when zlib is there, else stored) for servers without ext-zip. */
    private static function zipPure(array $parts): string
    {
        $now = getdate();
        $time = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
        $date = ((max(1980, $now['year']) - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
        $data = '';
        $central = '';
        foreach ($parts as $name => $content) {
            $deflated = function_exists('gzdeflate') ? gzdeflate($content, 6) : false;
            $method = $deflated !== false ? 8 : 0;
            $body = $deflated !== false ? $deflated : $content;
            $crc = crc32($content);
            $offset = strlen($data);
            $data .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $date, $crc, strlen($body), strlen($content), strlen($name), 0) . $name . $body;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $time, $date, $crc, strlen($body), strlen($content),
                strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        return $data . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($parts), count($parts), strlen($central), strlen($data), 0);
    }

    // ── Internals: values and text ──────────────────────

    /** Text of a CSV / xlsx file → UTF-8 with LF line endings. */
    private static function decodeText(string $content): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        } elseif (str_starts_with($content, "\xFF\xFE")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($content, "\xFE\xFF")) {
            $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_contains(substr($content, 0, 4096), "\0")) {
            // UTF-16 without BOM: ASCII characters alternate with NUL bytes.
            $sample = substr($content, 0, 4096);
            $even = $odd = 0;
            for ($i = 0, $n = strlen($sample); $i < $n; $i++) {
                if ($sample[$i] === "\0") $i % 2 ? $odd++ : $even++;
            }
            $half = intdiv(strlen($sample), 2);
            if ($odd > $half * 0.6 && $even === 0) $content = mb_convert_encoding($content, 'UTF-8', 'UTF-16LE');
            elseif ($even > $half * 0.6 && $odd === 0) $content = mb_convert_encoding($content, 'UTF-8', 'UTF-16BE');
        }
        if (str_contains($content, "\0")) throw new InvalidArgumentException(self::MSG_UNKNOWN);
        if (!mb_check_encoding($content, 'UTF-8')) $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        if (str_starts_with($content, "\xEF\xBB\xBF")) $content = substr($content, 3);
        return (string)preg_replace("/\r\n?/", "\n", $content);
    }

    /** ';', tab or ',': the one found on the most of the first 30 non-empty lines (then the most often); ';' by default. */
    private static function detectDelimiter(string $content): string
    {
        $lines = [];
        foreach (explode("\n", substr($content, 0, 65536)) as $line) {
            if (trim($line) !== '') $lines[] = $line;
            if (count($lines) >= 30) break;
        }
        $best = ';';
        $bestScore = [-1, -1];
        foreach ([';', "\t", ','] as $delimiter) {
            $withIt = 0;
            $total = 0;
            foreach ($lines as $line) {
                $count = 0;
                $quoted = false;
                for ($i = 0, $n = strlen($line); $i < $n; $i++) {
                    if ($line[$i] === '"') $quoted = !$quoted;
                    elseif (!$quoted && $line[$i] === $delimiter) $count++;
                }
                if ($count) $withIt++;
                $total += $count;
            }
            if ([$withIt, $total] > $bestScore) {
                $best = $delimiter;
                $bestScore = [$withIt, $total];
            }
        }
        return $best;
    }

    /** Trims (also non-breaking spaces) and removes the "'" added before = + - @ against formula injection. */
    private static function cleanCell(string $value): string
    {
        $trim = fn(string $s) => (string)(preg_replace('/^[\s\x{00A0}\x{202F}\x{FEFF}]+|[\s\x{00A0}\x{202F}\x{FEFF}]+$/u', '', $s) ?? trim($s));
        $value = $trim($value);
        if (strlen($value) > 1 && $value[0] === "'" && strpbrk($value[1], "=+-@\t\r") !== false) $value = $trim(substr($value, 1));
        return $value;
    }

    private static function textOf(mixed $value): string
    {
        if (is_bool($value)) return $value ? 'Oui' : 'Non';
        if (is_scalar($value)) return (string)$value;
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function csvCell(mixed $value): string
    {
        if ($value === null) return '';
        if (is_int($value)) return (string)$value;
        if (is_float($value)) {
            if (!is_finite($value)) return '';
            return abs($value - round($value)) < 1e-9 && abs($value) < 1e15 ? (string)(int)round($value) : str_replace('.', ',', (string)$value);
        }
        $text = mb_scrub(self::textOf($value), 'UTF-8');
        if ($text !== '' && strpbrk($text[0], "=+-@\t\r") !== false) $text = "'" . $text;
        return $text;
    }

    /** XML-escaped text without the characters XML 1.0 forbids; at most 32 767 characters (Excel's cell limit). */
    private static function xmlText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
        if (mb_strlen($text, 'UTF-8') > 32767) $text = mb_substr($text, 0, 32767, 'UTF-8');
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function xmlNumber(int|float $value): string
    {
        if (is_int($value)) return (string)$value;
        return abs($value - round($value)) < 1e-9 && abs($value) < 1e15 ? (string)(int)round($value) : (string)$value;
    }

    /** Excel sheet name: 31 characters, none of : \ / ? * [ ]. */
    private static function sheetName(string $name): string
    {
        $name = trim((string)preg_replace('/[:\\\\\/?*\[\]]+/', ' ', $name), " '");
        return mb_substr($name !== '' ? $name : 'Feuille1', 0, 31, 'UTF-8');
    }

    private static function isRange(string $range): bool
    {
        return (bool)preg_match('/^[A-Z]{1,3}\d+(:[A-Z]{1,3}\d+)?( [A-Z]{1,3}\d+(:[A-Z]{1,3}\d+)?)*$/', $range);
    }

    /** "A1:I9" → "$A$1:$I$9". */
    private static function absoluteRange(string $range): string
    {
        return (string)preg_replace('/([A-Z]{1,3})(\d+)/', '\$$1\$$2', $range);
    }

    private static function megabytes(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1, ',', ''), '0'), ',') . ' Mo';
    }
}
