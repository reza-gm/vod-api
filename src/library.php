<?php
// Scanning pages into the library, and deleting from it.

// Fetch a page, let the LLM pick the movie/episode links, and save them as one source. Returns the item count.
// Links you deleted stay out, unless $restore (adding the page again on purpose brings them back).
function scan_source(string $url, bool $restore = false): int
{
    $deleted = $restore ? [] : db()->query('SELECT url, deleted_at FROM deleted')->fetchAll(PDO::FETCH_KEY_PAIR);
    $url = trim($url);
    if (!preg_match('~^https?://~i', $url) || !parse_url($url, PHP_URL_HOST)) {
        throw new InvalidArgumentException('Please enter a valid http(s) URL.');
    }
    [$html, $finalUrl] = http_request($url);
    [$title, $links] = extract_links($html, $finalUrl);
    if (!$links) throw new RuntimeException('No links found on that page.');

    $items = [];
    foreach (array_chunk($links, config('links_per_call'), true) as $batch) {
        foreach (llm_parse_links($batch, $title, $finalUrl) as $m) {
            $link = $batch[$m['i']] ?? null;
            if (!$link) continue; // ignore an index the model made up
            if (isset($deleted[$link['url']])) continue;
            $id = item_id($link['url']);
            // keep the IMDb ID only if it's well-formed and really on the page (not recalled by the model)
            $imdb = preg_match('/^tt\d{7,10}$/', (string) $m['imdb_id']) && str_contains($html . $finalUrl, $m['imdb_id']) ? $m['imdb_id'] : null;
            $items[$id] = [
                'id'      => $id,
                'title'   => $m['title'],
                'type'    => $m['type'],
                'year'    => $m['year'],
                'season'  => $m['season'],
                'episode' => $m['episode'],
                'quality' => $m['quality'],
                'version' => $m['version'],
                'imdb_id' => $imdb,
                'label'   => $link['text'], // original link text, usually the file name
                'url'     => $link['url'],
            ];
        }
    }

    $id = source_id($url); // same URL again = rescan, not a duplicate
    db_update(function (PDO $db) use ($id, $url, $title, $items, $restore) {
        save_source($db, [
            'id'         => $id,
            'url'        => $url,
            'title'      => $title ?: $url,
            'scanned_at' => date('c'),
            'items'      => $items,
        ]);
        if ($restore) {
            $undelete = $db->prepare('DELETE FROM deleted WHERE url = ?');
            foreach ($items as $it) $undelete->execute([$it['url']]);
        }
    });
    return count($items);
}

// Rescan every page. One failing page doesn't stop the others. Returns [item count, errors].
function rescan_all(): array
{
    $count = 0;
    $errors = [];
    foreach (all_sources() as $source) {
        try {
            $count += scan_source($source['url']);
        } catch (Throwable $e) {
            $errors[] = "{$source['url']}: {$e->getMessage()}";
        }
    }
    return [$count, $errors];
}

function item_id(string $url): string
{
    return substr(md5($url), 0, 12);
}

function source_id(string $url): string
{
    return substr(md5($url), 0, 10);
}

// The part of a URL that changes when a site moves: "https://host" or "https://host:port". Null if it's not http(s).
function url_base(string $url): ?string
{
    return preg_match('~^https?://[^/?#\s]+~i', $url, $m) ? strtolower($m[0]) : null;
}

// A site moved: change its address in every file, page and remembered deleted link. Paths stay the same.
// Ids are hashes of the URL, so they change too; otherwise the next rescan would add everything a second time.
// Returns [files changed, pages changed].
function change_domain(string $from, string $to): array
{
    $from = url_base(trim($from));
    $to = url_base(trim($to));
    if (!$from || !$to || !parse_url($to, PHP_URL_HOST)) throw new InvalidArgumentException('Please enter a valid http(s) address.');
    if ($from === $to) throw new InvalidArgumentException('The new address is the same as the old one.');

    $files = $pages = 0;
    db_update(function (PDO $db) use ($from, $to, &$files, &$pages) {
        $db->exec('PRAGMA defer_foreign_keys = ON'); // a page's id changes before its items follow
        $moved = function (string $table) use ($db, $from, $to): array {
            $rows = array_filter($db->query("SELECT * FROM $table")->fetchAll(), fn($row) => url_base($row['url']) === $from);
            return array_map(fn($row) => $row + ['new_url' => $to . substr($row['url'], strlen($from))], $rows);
        };

        // "OR IGNORE" + delete: when the new address was already scanned, the copy that's there wins
        $update = $db->prepare('UPDATE OR IGNORE items SET id = ?, url = ? WHERE source_id = ? AND id = ?');
        $delete = $db->prepare('DELETE FROM items WHERE source_id = ? AND id = ?');
        foreach ($moved('items') as $it) {
            $update->execute([item_id($it['new_url']), $it['new_url'], $it['source_id'], $it['id']]);
            if (!$update->rowCount()) $delete->execute([$it['source_id'], $it['id']]);
            $files++;
        }

        $update = $db->prepare('UPDATE OR IGNORE sources SET id = ?, url = ? WHERE id = ?');
        $follow = $db->prepare('UPDATE OR IGNORE items SET source_id = ? WHERE source_id = ?');
        $delete = $db->prepare('DELETE FROM sources WHERE id = ?');
        foreach ($moved('sources') as $s) {
            $id = source_id($s['new_url']);
            $update->execute([$id, $s['new_url'], $s['id']]);
            $follow->execute([$id, $s['id']]);
            $delete->execute([$s['id']]); // only still there if the new address was already scanned
            $pages++;
        }

        $update = $db->prepare('UPDATE OR REPLACE deleted SET url = ? WHERE url = ?');
        foreach ($moved('deleted') as $d) $update->execute([$d['new_url'], $d['url']]);
    });
    if (!$files && !$pages) throw new RuntimeException("Nothing in the library uses $from.");
    return [$files, $pages];
}

// One movie or show, the way api.php groups series: by IMDb ID, or by title when the ID is unknown.
function title_key(array $item): string
{
    return $item['type'] . ':' . ($item['imdb_id'] ?? mb_strtolower($item['title']));
}

// Delete matching items from every page for good: remembered so a rescan doesn't bring them back.
// Pages left empty and posters nobody uses any more go too. Returns how many items were deleted.
function delete_items(callable $match): int
{
    $count = 0;
    db_update(function (PDO $db) use ($match, &$count) {
        $remember = $db->prepare('INSERT OR REPLACE INTO deleted (url, deleted_at) VALUES (?, ?)');
        $delete = $db->prepare('DELETE FROM items WHERE source_id = ? AND id = ?');
        $deleteIfEmpty = $db->prepare('DELETE FROM sources WHERE id = ? AND NOT EXISTS (SELECT 1 FROM items WHERE source_id = sources.id)');
        foreach ($db->query('SELECT * FROM items')->fetchAll() as $item) {
            if (!$match($item)) continue;
            $remember->execute([$item['url'], date('c')]);
            $delete->execute([$item['source_id'], $item['id']]);
            $deleteIfEmpty->execute([$item['source_id']]);
            $count++;
        }
        prune_artwork($db);
    });
    return $count;
}
