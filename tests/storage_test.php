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

// images set by hand, on a title with a non-ASCII name and no IMDb ID
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$images = fn() => array_map('basename', glob("$dir/public/images/custom-*"));
db_update(fn($db) => save_source($db, $source('s3', [item('e', 'Élan', null)])));
set_custom_image(all_items()['e'], 'poster', $png);
$first = all_items()['e']['poster'];
check('a custom poster is saved and found by title', [$first], array_map(fn($f) => "images/$f", $images()));
set_custom_image(all_items()['e'], 'poster', $png);
check('replacing it removes the old file and uses a new name', [count($images()), all_items()['e']['poster'] !== $first], [1, true]);
$current = all_items()['e']['poster'];
touch("$dir/public/images/fetched.png");
set_artwork(artwork_key(all_items()['e']), 'poster', 'images/fetched.png', false);
check('a fetched image does not replace it', [all_items()['e']['poster'], is_file("$dir/public/images/fetched.png")], [$current, false]);
try {
    set_custom_image(all_items()['e'], 'poster', '<?php echo 1;');
    check('a file that is not an image is refused', false, true);
} catch (InvalidArgumentException) {
}
check('and changes nothing', all_items()['e']['poster'], $current);
delete_items(fn($it) => $it['id'] === 'a');
check('deleting another title keeps it', count($images()), 1);
set_custom_image(all_items()['e'], 'background', $png);
reset_image(all_items()['e'], 'poster');
check('reset removes only that image', [all_items()['e']['poster'], count($images())], [null, 1]);
delete_items(fn($it) => $it['id'] === 'e');
check('deleting the title removes its images', $images(), []);

db_update(fn($db) => save_source($db, $source('s2', [item('a', 'alpha', 'tt2')])));
db_update(fn($db) => $db->exec("DELETE FROM sources WHERE id = 's2'"));
check('deleting a page deletes its items', (int) db()->query('SELECT COUNT(*) FROM items')->fetchColumn(), 0);

// a site moves: old.x -> new.x
$link = fn(string $url) => ['id' => item_id($url), 'url' => $url] + item('x', 'Moved', null);
$page = fn(string $url, array $links) => ['id' => source_id($url), 'url' => $url, 'items' => array_map($link, $links)] + $source('p', []);
$urls = fn(string $table) => db()->query("SELECT url FROM $table ORDER BY url")->fetchAll(PDO::FETCH_COLUMN);
db_update(function ($db) use ($page) {
    $db->exec("DELETE FROM deleted; INSERT INTO deleted VALUES ('https://old.x/gone.mkv', '')");
    save_source($db, $page('https://old.x/s/', ['https://OLD.x/s/1.mkv?a=https://old.x/', 'https://old.x.evil/2.mkv', 'https://old.x:81/3.mkv']));
    save_source($db, $page('https://other.x/', ['https://old.x/4.mkv']));
});
check('domain: counts', change_domain('https://old.x', ' https://New.x/any/path '), [2, 1]);
check('domain: only that exact address changes', $urls('items'),
    ['https://new.x/4.mkv', 'https://new.x/s/1.mkv?a=https://old.x/', 'https://old.x.evil/2.mkv', 'https://old.x:81/3.mkv']);
check('domain: pages', $urls('sources'), ['https://new.x/s/', 'https://other.x/']);
check('domain: deleted links stay deleted', $urls('deleted'), ['https://new.x/gone.mkv']);
$ids = fn() => array_map(fn($it) => [$it['id'] === item_id($it['url']), isset($counts()[$it['source_id']])], array_values(all_items()));
check('domain: ids match the new URLs, as a rescan expects', [$ids(), isset($counts()[source_id('https://new.x/s/')])], [array_fill(0, 4, [true, true]), true]);

// the old page is still in the library, but the new one was scanned already
db_update(fn($db) => save_source($db, $page('https://old.x/s/', ['https://old.x/s/1.mkv?a=https://old.x/', 'https://old.x/s/5.mkv'])));
change_domain('https://old.x', 'https://new.x');
check('domain: merges into an already scanned page', [$urls('sources'), count($urls('items')), count(all_items())], [['https://new.x/s/', 'https://other.x/'], 5, 5]);
check('domain: no broken references', db()->query('PRAGMA foreign_key_check')->fetchAll(), []);
foreach ([['https://new.x', 'nonsense'], ['https://new.x', 'https://NEW.x/'], ['https://unused.x', 'https://y.x']] as [$from, $to]) {
    try {
        change_domain($from, $to);
        check("domain: $from to $to is refused", false, true);
    } catch (InvalidArgumentException | RuntimeException) {
    }
}
echo "OK\n";
