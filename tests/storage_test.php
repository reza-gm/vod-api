<?php
// Storage self-check, run with: php tests/storage_test.php
// Works on a copy of src/ in a temp folder, so the real library and images aren't touched.
if (PHP_SAPI !== 'cli') exit;

$dir = sys_get_temp_dir() . '/vod-test-' . uniqid();
mkdir("$dir/data", 0775, true);
mkdir("$dir/public/images", recursive: true);
mkdir("$dir/src");
foreach (glob(__DIR__ . '/../src/*.php') as $file) copy($file, "$dir/src/" . basename($file));
file_put_contents("$dir/config.php", "<?php return ['data_file' => __DIR__ . '/data/library.sqlite'];");
foreach (['tt1', 'tt2'] as $imdb) touch("$dir/public/images/$imdb.jpeg");

function check(string $what, mixed $actual, mixed $expected): void
{
    if ($actual === $expected) return;
    echo "FAILED: $what\n", var_export($actual, true), "\nexpected\n", var_export($expected, true), "\n";
    exit(1);
}
function item(string $id, string $title, ?string $imdb): array
{
    return ['id' => $id, 'title' => $title, 'type' => 'movie', 'year' => 1999, 'season' => null, 'episode' => null,
            'quality' => null, 'version' => null, 'imdb_id' => $imdb, 'label' => $id, 'url' => "http://x/$id"];
}
$source = fn(string $id, array $items) => ['id' => $id, 'url' => "http://x/$id/", 'title' => $id, 'scanned_at' => '2026-01-01T00:00:00+00:00', 'items' => $items];

// "b" is on both pages; "old" has no version/imdb_id, like items saved before those fields existed
$old = array_diff_key(item('old', 'élan', null), ['version' => 1, 'imdb_id' => 1]);
file_put_contents("$dir/data/library.json", json_encode([
    'sources' => ['s1' => $source('s1', [item('b', 'Beta', 'tt1'), $old]), 's2' => $source('s2', [item('b', 'Beta', 'tt1'), item('a', 'alpha', 'tt2')])],
    'artwork' => ['tt1' => ['poster' => 'images/tt1.jpeg', 'background' => null], 'tt2' => ['poster' => 'images/tt2.jpeg', 'background' => null]],
    'deleted' => ['http://x/gone' => '2026-01-01T00:00:00+00:00'],
]));
require "$dir/src/bootstrap.php";

$counts = fn() => array_column(all_sources(), 'items', 'id');
$deleted = fn() => db()->query('SELECT url FROM deleted ORDER BY url')->fetchAll(PDO::FETCH_COLUMN);

check('import: items sorted, listed once', array_keys(all_items()), ['a', 'b', 'old']);
check('import: item', all_items()['b'], item('b', 'Beta', 'tt1') + ['poster' => 'images/tt1.jpeg', 'background' => null, 'source_id' => 's2']);
check('import: sources', $counts(), ['s1' => 2, 's2' => 2]);
check('import: deleted links', $deleted(), ['http://x/gone']);

db_update(fn($db) => save_source($db, $source('s1', [item('b', 'Beta', 'tt1')])));
check('rescan replaces the items and keeps the page order', $counts(), ['s1' => 1, 's2' => 2]);

try {
    db_update(function ($db) { $db->exec('DELETE FROM sources'); throw new Exception('stop'); });
} catch (Exception) {
}
check('a failed update changes nothing', $counts(), ['s1' => 1, 's2' => 2]);

check('delete counts every copy', delete_items(fn($it) => $it['id'] === 'b'), 2);
check('the emptied page is gone', $counts(), ['s2' => 1]);
check('the deleted link is remembered', $deleted(), ['http://x/b', 'http://x/gone']);
check('only the unused poster is removed', [is_file("$dir/public/images/tt1.jpeg"), is_file("$dir/public/images/tt2.jpeg")], [false, true]);

db_update(fn($db) => $db->exec("DELETE FROM sources WHERE id = 's2'"));
check('deleting a page deletes its items', (int) db()->query('SELECT COUNT(*) FROM items')->fetchColumn(), 0);
echo "OK\n";
