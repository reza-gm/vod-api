<?php
// Storage: one SQLite file.

function db(): PDO
{
    static $db;
    if ($db) return $db;
    $file = config('data_file');
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0775, true);
    $pdo = new PDO("sqlite:$file", options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON'); // deleting a source deletes its items
    $db = $pdo;
    if (!$db->query('PRAGMA user_version')->fetchColumn()) db_update('db_create');
    return $db;
}

// Run changes in one transaction: all or nothing, and one writer at a time.
function db_update(callable $change): void
{
    $db = db();
    $db->exec('BEGIN IMMEDIATE'); // take the write lock before reading, so what $change reads can't go stale
    try {
        $change($db);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

// Create the tables and import library.json, the storage used before SQLite, if it's there.
function db_create(PDO $db): void
{
    if ($db->query('PRAGMA user_version')->fetchColumn()) return; // another request was first
    $db->exec('
        CREATE TABLE sources (id TEXT PRIMARY KEY, url TEXT NOT NULL, title TEXT NOT NULL, scanned_at TEXT NOT NULL);
        CREATE TABLE items (
            id TEXT NOT NULL, title TEXT NOT NULL, type TEXT NOT NULL, year INTEGER, season INTEGER, episode INTEGER,
            quality TEXT, version TEXT, imdb_id TEXT, label TEXT NOT NULL, url TEXT NOT NULL,
            source_id TEXT NOT NULL REFERENCES sources (id) ON DELETE CASCADE,
            PRIMARY KEY (source_id, id) -- two pages can list the same file
        );
        CREATE TABLE artwork (imdb_id TEXT PRIMARY KEY, poster TEXT, background TEXT); -- see artwork_key()
        CREATE TABLE deleted (url TEXT PRIMARY KEY, deleted_at TEXT NOT NULL);
        PRAGMA user_version = 1;
    ');

    $json = dirname(config('data_file')) . '/library.json';
    if (!is_file($json)) return;
    $old = json_decode(file_get_contents($json), true, flags: JSON_THROW_ON_ERROR);
    foreach ($old['sources'] as $source) save_source($db, $source);
    foreach ($old['artwork'] ?? [] as $imdb => $art) save_artwork($db, $imdb, $art);
    $deleted = $db->prepare('INSERT INTO deleted (url, deleted_at) VALUES (?, ?)');
    foreach ($old['deleted'] ?? [] as $url => $at) $deleted->execute([$url, $at]);
}

// Add a source with its items, or replace the items of one that's already there.
function save_source(PDO $db, array $source): void
{
    $db->prepare('INSERT INTO sources (id, url, title, scanned_at) VALUES (?, ?, ?, ?)
                  ON CONFLICT (id) DO UPDATE SET title = excluded.title, scanned_at = excluded.scanned_at')
       ->execute([$source['id'], $source['url'], $source['title'], $source['scanned_at']]);
    $db->prepare('DELETE FROM items WHERE source_id = ?')->execute([$source['id']]);
    $insert = $db->prepare('INSERT INTO items (id, title, type, year, season, episode, quality, version, imdb_id, label, url, source_id)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($source['items'] as $it) {
        $insert->execute([$it['id'], $it['title'], $it['type'], $it['year'], $it['season'], $it['episode'], $it['quality'],
                          $it['version'] ?? null, $it['imdb_id'] ?? null, $it['label'], $it['url'], $source['id']]);
    }
}

function save_artwork(PDO $db, string $imdb, array $art): void
{
    $db->prepare('INSERT OR REPLACE INTO artwork (imdb_id, poster, background) VALUES (?, ?, ?)')
       ->execute([$imdb, $art['poster'], $art['background']]);
}

// Every scanned page, with its number of items.
function all_sources(): array
{
    return db()->query('SELECT id, url, title, scanned_at, (SELECT COUNT(*) FROM items WHERE source_id = sources.id) AS items
                        FROM sources ORDER BY rowid')->fetchAll();
}

// Every item of every source in one list keyed by id, sorted by title, season, episode.
function all_items(): array
{
    $rows = db()->query('SELECT i.id, i.title, type, year, season, episode, quality, version, imdb_id, label, i.url, NULL AS poster, NULL AS background, source_id
                         FROM items i JOIN sources s ON s.id = i.source_id
                         ORDER BY s.rowid, i.rowid')->fetchAll();
    $items = array_column($rows, null, 'id');
    // joined here because SQLite can't build the title keys: it only lowercases ASCII
    $artwork = db()->query('SELECT imdb_id, poster, background FROM artwork')->fetchAll(PDO::FETCH_UNIQUE);
    $items = array_map(fn($it) => array_merge($it, $artwork[artwork_key($it)] ?? []), $items);
    // sorted here for the same reason
    uasort($items, fn($a, $b) => [mb_strtolower($a['title']), $a['season'], $a['episode'], $a['quality'], $a['version']]
                             <=> [mb_strtolower($b['title']), $b['season'], $b['episode'], $b['quality'], $b['version']]);
    return $items;
}
