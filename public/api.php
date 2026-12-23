<?php
// Read-only JSON API over the library. The endpoint list is at the bottom of index.php.
require __DIR__ . '/../src/bootstrap.php';

header('Access-Control-Allow-Origin: *'); // let any player or app call it

$items = array_map('with_image_urls', all_items());

switch ($_GET['action'] ?? 'items') {
    case 'items':
        json_out(paginate(filter_items($items, $_GET)));

    case 'movies':
        json_out(paginate(filter_items($items, ['type' => 'movie'] + $_GET)));

    case 'series': // shows only, without their episodes
        $shows = group_series(filter_items($items, ['type' => 'series'] + $_GET));
        json_out(paginate(array_values(array_map('show_summary', $shows)), 'series'));

    case 'episodes': // one show with its seasons and episodes
        $shows = group_series(filter_items($items, ['type' => 'series'] + $_GET));
        json_out($shows[$_GET['id'] ?? ''] ?? json_out(['error' => 'Series not found, or no episodes match the filters.'], 404));

    case 'item':
        json_out($items[$_GET['id'] ?? ''] ?? json_out(['error' => 'Item not found.'], 404));

    case 'stream': // redirect to the file, so this URL works in a player or for downloading
        $item = $items[$_GET['id'] ?? ''] ?? json_out(['error' => 'Item not found.'], 404);
        header('Location: ' . $item['url'], true, 302);
        exit;

    case 'sources':
        $sources = all_sources();
        json_out(['total' => count($sources), 'sources' => $sources]);

    default:
        json_out(['error' => 'Unknown action. Use items, movies, series, episodes, item, stream or sources.'], 400);
}

// Filters: q (search in title and file name) plus exact matches on the fields below.
function filter_items(array $items, array $f): array
{
    $q = trim($f['q'] ?? '');
    return array_values(array_filter($items, function ($it) use ($f, $q) {
        if ($q !== '' && mb_stripos("{$it['title']} {$it['label']}", $q) === false) return false;
        foreach (['type', 'year', 'season', 'episode', 'quality', 'version', 'imdb_id', 'source_id'] as $field) {
            if (($f[$field] ?? '') !== '' && strcasecmp((string) $it[$field], $f[$field]) !== 0) return false;
        }
        return true;
    }));
}

// Episodes grouped as show -> seasons -> episodes, keyed by show id:
// the IMDb ID, or a hash of the title for shows without one.
function group_series(array $episodes): array
{
    $shows = [];
    foreach ($episodes as $ep) {
        $id = $ep['imdb_id'] ?? substr(md5(mb_strtolower($ep['title'])), 0, 12);
        $shows[$id]['id'] ??= $id;
        $shows[$id]['title'] ??= $ep['title'];
        $shows[$id]['year'] ??= $ep['year'];
        $shows[$id]['imdb_id'] ??= $ep['imdb_id'];
        $shows[$id]['poster'] ??= $ep['poster'];
        $shows[$id]['background'] ??= $ep['background'];
        // the show-level fields above don't need repeating on every episode
        $shows[$id]['seasons'][$ep['season'] ?? 0][] = array_diff_key($ep, array_flip(['title', 'type', 'year', 'imdb_id', 'poster', 'background']));
    }
    return array_map(function ($show) {
        ksort($show['seasons']);
        $show['seasons'] = array_map(
            fn($n, $eps) => ['season' => $n ?: null, 'episodes' => $eps],
            array_keys($show['seasons']),
            $show['seasons']
        );
        return $show;
    }, $shows);
}

// A show for the series list: its seasons and episodes reduced to counts and what's available.
function show_summary(array $show): array
{
    $episodes = array_merge(...array_column($show['seasons'], 'episodes'));
    $distinct = fn($field) => array_values(array_unique(array_filter(array_column($episodes, $field))));
    return array_merge($show, [
        'seasons'       => array_values(array_filter(array_column($show['seasons'], 'season'))),
        'episode_count' => count($episodes),
        'versions'      => $distinct('version'),
        'qualities'     => $distinct('quality'),
    ]);
}

// Stored image paths (images/...) become full URLs for API clients.
function with_image_urls(array $item): array
{
    static $base;
    $base ??= (($_SERVER['HTTPS'] ?? 'off') !== 'off' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']
            . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/';
    foreach (['poster', 'background'] as $kind) {
        if ($item[$kind]) $item[$kind] = $base . $item[$kind];
    }
    return $item;
}

// Optional ?limit=&offset= paging.
function paginate(array $list, string $key = 'items'): array
{
    $offset = max(0, (int) ($_GET['offset'] ?? 0));
    $limit = (int) ($_GET['limit'] ?? 0);
    return ['total' => count($list), $key => array_slice($list, $offset, $limit > 0 ? $limit : null)];
}
