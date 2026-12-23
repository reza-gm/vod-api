<?php
// Posters and backgrounds from Cinemeta, by IMDb ID.

// Download posters and backgrounds for every IMDb ID in the library that doesn't have them yet. Returns how many were added.
function update_artwork(): int
{
    $todo = db()->query('SELECT DISTINCT imdb_id, type FROM items WHERE imdb_id NOT IN (SELECT imdb_id FROM artwork)')->fetchAll(PDO::FETCH_KEY_PAIR);
    $found = [];
    foreach ($todo as $imdb => $type) {
        $art = fetch_artwork($imdb, $type);
        if ($art['poster'] || $art['background']) $found[$imdb] = $art; // misses are retried next time
    }
    if ($found) {
        db_update(function (PDO $db) use ($found) {
            foreach ($found as $imdb => $art) save_artwork($db, $imdb, $art);
        });
    }
    return count($found);
}

// Save one title's poster and background into images/. Returns their paths, null where unavailable.
function fetch_artwork(string $imdb, string $type): array
{
    $art = ['poster' => null, 'background' => null];
    try {
        [$body] = http_request("https://v3-cinemeta.strem.io/meta/$type/$imdb.json");
    } catch (RuntimeException) {
        return $art;
    }
    $meta = json_decode($body, true)['meta'] ?? [];

    foreach ($art as $kind => $_) {
        if (empty($meta[$kind])) continue;
        try {
            [$image] = http_request($meta[$kind]);
        } catch (RuntimeException) {
            continue;
        }
        $info = getimagesizefromstring($image);
        if (!$info) continue; // not an image
        if (!is_dir(PUBLIC_DIR . '/images')) mkdir(PUBLIC_DIR . '/images', 0775, true);
        $path = "images/$imdb-$kind" . image_type_to_extension($info[2]); // poster is .webp, background .jpeg
        file_put_contents(PUBLIC_DIR . "/$path", $image);
        $art[$kind] = $path;
    }
    return $art;
}

// Remove poster and background files of IMDb IDs no item uses any more.
function prune_artwork(PDO $db): void
{
    $unused = 'FROM artwork WHERE imdb_id NOT IN (SELECT imdb_id FROM items WHERE imdb_id IS NOT NULL)';
    foreach ($db->query("SELECT poster, background $unused")->fetchAll() as $art) {
        foreach ($art as $path) {
            if ($path && is_file(PUBLIC_DIR . "/$path")) unlink(PUBLIC_DIR . "/$path");
        }
    }
    $db->exec("DELETE $unused");
}
