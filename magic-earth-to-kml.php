#!/usr/bin/env php
<?php
/**
 * Magic Earth DB to KML/KMZ Export
 * Generates CoMaps-compatible KML and KMZ from a Magic Earth SQLite database.
 * One KML and KMZ file per category (CTG) in a directory named after HEAD.name.
 *
 * Usage: php magic-earth-to-kml.php <favorites.db> [<output path>]
 * Example: php magic-earth-to-kml.php favorites.db
 *          Creates: Favourites.kml/*.kml and Favourites.kmz/*.kmz
 */

declare(strict_types=1);

const SCALE = 3200000.0;
const MOD_2_32 = 4294967296;
const SIGN_THRESHOLD = 2147483648;
const CATEG_OFFSET = 10000;

function coordToLatLon($coord): array
{
    $coord = (int) $coord;
    $high = (int) ($coord / MOD_2_32);
    $low = (int) ($coord % MOD_2_32);
    if ($low >= SIGN_THRESHOLD) {
        $low -= (int) MOD_2_32;
    }
    return [
        'lat' => $high / SCALE,
        'lon' => $low / SCALE,
    ];
}

function xmlEscape(string $str): string
{
    return htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function sanitizeFilename(string $name, int $id): string
{
    $safe = preg_replace('/[^\p{L}\p{N}\s\-_]/u', '_', $name);
    $safe = preg_replace('/\s+/', '_', trim($safe));
    $safe = preg_replace('/_+/', '_', $safe);
    return $safe !== '' ? $safe : "No List";
}

function sanitizeDirName(string $name): string
{
    $safe = preg_replace('/[\/\\\\:\*\?"<>|]/', '_', $name);
    $safe = preg_replace('/\s+/', '_', trim($safe));
    $safe = preg_replace('/_+/', '_', $safe);
    return $safe !== '' ? $safe : 'Favourites';
}

function usage(): void
{
    echo "Usage: php " . basename(__FILE__) . " <favorites.db> [<output path>]\n";
    echo "  favorites.db   Path to Magic Earth SQLite database\n";
    echo "  output path   Optional (default: .)\n";
    echo "                Creates <path>/<HEAD.name>.kml/*.kml and <path>/<HEAD.name>.kmz/*.kmz\n";
}

// Argument parsing
$dbPath = $argv[1] ?? null;
$outputBase = $argv[2] ?? '.';

if ($dbPath === null || $dbPath === '-h' || $dbPath === '--help') {
    usage();
    exit($dbPath === null ? 1 : 0);
}

if (!file_exists($dbPath)) {
    fwrite(STDERR, "Error: Database file not found: {$dbPath}\n");
    exit(1);
}

try {
    $db = new SQLite3($dbPath);
} catch (Exception $e) {
    fwrite(STDERR, "Error: Could not open SQLite database: " . $e->getMessage() . "\n");
    exit(1);
}

$db->enableExceptions(true);

// HEAD: document name
$docName = 'Favourites';
$headResult = $db->query('SELECT name FROM HEAD LIMIT 1');
if ($headResult && ($row = $headResult->fetchArray(SQLITE3_ASSOC))) {
    $docName = $row['name'] ?? $docName;
}

// CTG: categories
$categories = [];
$ctgResult = $db->query('SELECT id, name FROM CTG ORDER BY id');
if ($ctgResult) {
    while ($row = $ctgResult->fetchArray(SQLITE3_ASSOC)) {
        $filename = sanitizeFilename($row['name'] ?? '', (int) $row['id']);
        $categories[(int) $row['id']] = [
            'name' => $filename === 'No List' ? 'No List' : ($row['name'] ?? ''),
            'filename' => $filename,
        ];
    }
}

// LMK: group placemarks by category (categ = 10000 + CTG.id)
$placemarksByCateg = [];
$lmkResult = $db->query('SELECT id, name, desc, coord, categ FROM LMK ORDER BY name');
if (!$lmkResult) {
    fwrite(STDERR, "Error: Could not read LMK table\n");
    exit(1);
}

while ($row = $lmkResult->fetchArray(SQLITE3_ASSOC)) {
    $coord = $row['coord'] ?? 0;
    if ($coord == 0) {
        continue;
    }
    $ll = coordToLatLon($coord);
    $pm = [
        'name' => $row['name'] ?? '',
        'desc' => $row['desc'] ?? '',
        'lon' => $ll['lon'],
        'lat' => $ll['lat'],
    ];
    $categ = isset($row['categ']) ? (int) $row['categ'] - CATEG_OFFSET : 0;
    if (!isset($placemarksByCateg[$categ])) {
        $placemarksByCateg[$categ] = [];
    }
    $placemarksByCateg[$categ][] = $pm;
}

$db->close();

// Create directories
$baseName = sanitizeDirName($docName);
$kmlDir = rtrim($outputBase, '/') . '/' . $baseName . '.kml';
$kmzDir = rtrim($outputBase, '/') . '/' . $baseName . '.kmz';

$dirsToRemove = array_filter([$kmlDir, $kmzDir], 'is_dir');
if (!empty($dirsToRemove)) {
    fwrite(STDERR, "Directory already exists: " . implode(', ', $dirsToRemove) . "\n");
    echo "Delete and overwrite? (y/n): ";
    $line = fgets(STDIN);
    $answer = strtolower(trim($line ?? ''));
    if ($answer === '' || ($answer[0] !== 'j' && $answer[0] !== 'y')) {
        echo "Cancelled.\n";
        exit(0);
    }
    foreach ($dirsToRemove as $dir) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

if (!mkdir($kmlDir, 0755, true)) {
    fwrite(STDERR, "Error: Could not create directory: {$kmlDir}\n");
    exit(1);
}
if (!mkdir($kmzDir, 0755, true)) {
    fwrite(STDERR, "Error: Could not create directory: {$kmzDir}\n");
    exit(1);
}
echo "Directories: {$kmlDir}, {$kmzDir}\n";

// Merge LMK without matching CTG into "Uncategorized"
$orphans = [];
foreach ($placemarksByCateg as $categId => $placemarks) {
    if (!isset($categories[$categId])) {
        $orphans = array_merge($orphans, $placemarks);
        unset($placemarksByCateg[$categId]);
    }
}
if (!empty($orphans)) {
    $placemarksByCateg[-1] = $orphans;
    $categories[-1] = ['name' => 'Uncategorized', 'filename' => 'Uncategorized'];
}

// Ignore _parked_car_
$placemarksByCateg = array_filter($placemarksByCateg, function ($placemarks, $categId) use ($categories) {
    $filename = $categories[$categId]['filename'] ?? '';
    return $filename !== '_parked_car_';
}, ARRAY_FILTER_USE_BOTH);

// Merge _home_ and _work_ into "Home & Work"
$homeWorkPlacemarks = [];
$homeWorkCategIds = [];
foreach ($placemarksByCateg as $categId => $placemarks) {
    $filename = $categories[$categId]['filename'] ?? '';
    if ($filename === '_home_' || $filename === '_work_') {
        $homeWorkPlacemarks = array_merge($homeWorkPlacemarks, $placemarks);
        $homeWorkCategIds[] = $categId;
    }
}
foreach ($homeWorkCategIds as $categId) {
    unset($placemarksByCateg[$categId]);
}
if (!empty($homeWorkPlacemarks)) {
    $placemarksByCateg[-2] = $homeWorkPlacemarks;
    $categories[-2] = ['name' => 'Home & Work', 'filename' => 'Home & Work'];
}

// Generate KML and KMZ per category
foreach ($placemarksByCateg as $categId => $placemarks) {
    if (empty($placemarks)) {
        continue;
    }
    $catName = $categories[$categId]['name'] ?? '';
    $filename = $categories[$categId]['filename'] ?? sanitizeFilename($catName, $categId);

    $kml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $kml .= '<kml xmlns="http://www.opengis.net/kml/2.2">' . "\n";
    $kml .= '<Document>' . "\n";
    $kml .= '  <name>' . xmlEscape($catName) . '</name>' . "\n";

    foreach ($placemarks as $pm) {
        $kml .= '  <Placemark>' . "\n";
        $kml .= '    <name>' . xmlEscape($pm['name']) . '</name>' . "\n";
        $kml .= '    <description>' . xmlEscape($pm['desc']) . '</description>' . "\n";
        $kml .= '    <Point><coordinates>' . $pm['lon'] . ',' . $pm['lat'] . ',0</coordinates></Point>' . "\n";
        $kml .= '  </Placemark>' . "\n";
    }

    $kml .= '</Document>' . "\n";
    $kml .= '</kml>';

    $kmlPath = $kmlDir . '/' . $filename . '.kml';
    if (file_put_contents($kmlPath, $kml, LOCK_EX) === false) {
        fwrite(STDERR, "Error: Could not write KML: {$kmlPath}\n");
        continue;
    }

    $kmzPath = $kmzDir . '/' . $filename . '.kmz';
    $zip = new ZipArchive();
    if ($zip->open($kmzPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $zip->addFromString('doc.kml', $kml);
        $zip->close();
        echo "  {$filename}.kml, {$filename}.kmz\n";
    } else {
        fwrite(STDERR, "Error: Could not create KMZ: {$kmzPath}\n");
    }
}
