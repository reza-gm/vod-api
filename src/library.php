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
            $id = substr(md5($link['url']), 0, 12);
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

    $id = substr(md5($url), 0, 10); // same URL again = rescan, not a duplicate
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
