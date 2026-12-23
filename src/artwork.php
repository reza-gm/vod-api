<?php
// Posters and backgrounds: from Cinemeta by IMDb ID, or set by hand on the admin page.

const IMAGE_KINDS = ['poster', 'background'];

// What a title's images are stored under (artwork.imdb_id): its IMDb ID, or its title key when the ID is unknown.
// shortcut: without an IMDb ID, a rescan that spells the title differently loses its images; let admins set the ID if that happens.
function artwork_key(array $item): string
{
    return $item['imdb_id'] ?? title_key($item);
}

// Download the posters and backgrounds that titles with an IMDb ID don't have yet. Returns how many titles got one.
function update_artwork(): int
{
    $todo = db()->query('SELECT i.imdb_id, type, poster, background FROM items i LEFT JOIN artwork a ON a.imdb_id = i.imdb_id
                         WHERE i.imdb_id IS NOT NULL AND (poster IS NULL OR background IS NULL) GROUP BY i.imdb_id')->fetchAll();
    $count = 0;
    foreach ($todo as $row) {
        $missing = array_values(array_filter(IMAGE_KINDS, fn($kind) => !$row[$kind]));
        $found = array_filter(fetch_artwork($row['imdb_id'], $row['type'], $missing)); // misses are retried next time
        // not replacing: this can run for minutes, and the admin may set an image meanwhile
        foreach ($found as $kind => $path) set_artwork($row['imdb_id'], $kind, $path, false);
        if ($found) $count++;
    }
    return $count;
}

// Save one title's images from Cinemeta into images/. Returns their paths, null where unavailable.
function fetch_artwork(string $imdb, string $type, array $kinds = IMAGE_KINDS): array
{
    $art = array_fill_keys($kinds, null);
    try {
        [$body] = http_request("https://v3-cinemeta.strem.io/meta/$type/$imdb.json");
    } catch (RuntimeException) {
        return $art;
    }
    $meta = json_decode($body, true)['meta'] ?? [];

    foreach ($kinds as $kind) {
        if (empty($meta[$kind])) continue;
        try {
            [$image] = http_request($meta[$kind]);
        } catch (RuntimeException) {
            continue;
        }
        $art[$kind] = save_image($image, "$imdb-$kind");
    }
    return $art;
}

// Write an image into images/. Returns its path, or null if it's not an image the TV app can show.
function save_image(string $data, string $name): ?string
{
    $type = getimagesizefromstring($data)[2] ?? null;
    if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return null;
    if (!is_dir(PUBLIC_DIR . '/images')) mkdir(PUBLIC_DIR . '/images', 0775, true);
    $path = "images/$name" . image_type_to_extension($type); // poster is .webp, background .jpeg
    if (file_put_contents(PUBLIC_DIR . "/$path", $data) !== strlen($data)) {
        throw new RuntimeException('Could not save the image. Is public/images writable, and is there disk space?');
    }
    return $path;
}

// Point one of a title's images at a new file (null = no image) and remove the file it replaces.
// With $replace off, an image that's already set wins and the new file is removed.
function set_artwork(string $key, string $kind, ?string $path, bool $replace = true): void
{
    $unused = null;
    db_update(function (PDO $db) use ($key, $kind, $path, $replace, &$unused) {
        $find = $db->prepare('SELECT poster, background FROM artwork WHERE imdb_id = ?');
        $find->execute([$key]);
        $art = $find->fetch() ?: array_fill_keys(IMAGE_KINDS, null);
        if ($art[$kind] === $path) return;
        if ($art[$kind] && !$replace) {
            $unused = $path;
            return;
        }
        $unused = $art[$kind];
        save_artwork($db, $key, [$kind => $path] + $art);
    });
    delete_image($unused); // only once the change is saved
}

// Replace one of a title's images with a picture the admin chose.
function set_custom_image(array $item, string $kind, string $data): void
{
    // a new name every time, so browsers and the TV app don't keep showing the old picture
    $path = save_image($data, 'custom-' . bin2hex(random_bytes(8)) . "-$kind")
        ?? throw new InvalidArgumentException('That is not a JPEG, PNG or WebP image.');
    set_artwork(artwork_key($item), $kind, $path);
}

// Undo set_custom_image: back to the Cinemeta image, or to none for a title without an IMDb ID.
function reset_image(array $item, string $kind): void
{
    $path = null;
    if ($item['imdb_id']) {
        $path = fetch_artwork($item['imdb_id'], $item['type'], [$kind])[$kind]
            ?? throw new RuntimeException('Cinemeta has no image for this title, or could not be reached. Nothing was changed.');
    }
    set_artwork(artwork_key($item), $kind, $path);
}

function delete_image(?string $path): void
{
    if ($path && is_file(PUBLIC_DIR . "/$path")) unlink(PUBLIC_DIR . "/$path");
}

// Remove the images of titles that have no items any more.
function prune_artwork(PDO $db): void
{
    $used = array_flip(array_map('artwork_key', $db->query('SELECT DISTINCT imdb_id, type, title FROM items')->fetchAll()));
    $delete = $db->prepare('DELETE FROM artwork WHERE imdb_id = ?');
    foreach ($db->query('SELECT * FROM artwork')->fetchAll() as $art) {
        if (isset($used[$art['imdb_id']])) continue;
        foreach (IMAGE_KINDS as $kind) delete_image($art[$kind]);
        $delete->execute([$art['imdb_id']]);
    }
}
