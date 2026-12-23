<?php
// Admin page: add a web page that lists movie/series links, and browse what was found.
require __DIR__ . '/../src/bootstrap.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    set_time_limit(0);
    ignore_user_abort(true); // finish the scan even if the browser stops waiting
    try {
        $id = $_POST['id'] ?? '';
        switch ($_POST['action'] ?? '') {
            case 'add':
                $msg = 'Done: found ' . scan_source($_POST['url'] ?? '', true) . ' items, ' . update_artwork() . ' new posters.';
                break;
            case 'rescan_all':
                [$count, $errors] = rescan_all();
                $msg = "Rescanned all pages: $count items, " . update_artwork() . ' new posters.';
                if ($errors) throw new RuntimeException($msg . ' Failed: ' . implode(' | ', $errors));
                break;
            case 'delete_item':
                $msg = delete_items(fn($it) => $it['id'] === $id) . ' file deleted.';
                break;
            case 'delete_title':
                $key = $_POST['key'] ?? '';
                $msg = delete_items(fn($it) => title_key($it) === $key) . ' files deleted.';
                break;
            case 'rescan':
                $url = array_column(all_sources(), 'url', 'id')[$id] ?? throw new RuntimeException('Unknown page.');
                $msg = 'Rescanned: found ' . scan_source($url) . ' items, ' . update_artwork() . ' new posters.';
                break;
            case 'artwork':
                $msg = 'Downloaded images for ' . update_artwork() . ' titles.';
                break;
            case 'delete':
                db_update(function (PDO $db) use ($id) {
                    $db->prepare('DELETE FROM sources WHERE id = ?')->execute([$id]);
                    prune_artwork($db);
                });
                $msg = 'Page deleted.';
                break;
        }
        $query = ['msg' => $msg ?? ''];
    } catch (Throwable $e) {
        $query = ['err' => $e->getMessage()];
    }
    header('Location: index.php?' . http_build_query($query)); // redirect so a refresh doesn't resubmit
    exit;
}

$sources = all_sources();
$items = all_items();
$titleCounts = array_count_values(array_map('title_key', $items));
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Movie API</title>
<style>
    body { font: 15px/1.5 system-ui, sans-serif; max-width: 1100px; margin: 0 auto; padding: 24px 16px; color: #1f2328; background: #f6f7f9; }
    h1 { margin: 0 0 16px; font-size: 24px; }
    h2 { margin: 0 0 12px; font-size: 17px; }
    section { background: #fff; border: 1px solid #e3e5e8; border-radius: 10px; padding: 16px; margin-bottom: 20px; }
    .row { display: flex; gap: 8px; }
    input[type=url], input[type=search] { flex: 1; min-width: 0; padding: 8px 10px; border: 1px solid #cdd1d6; border-radius: 6px; font: inherit; }
    input[type=search] { width: 100%; box-sizing: border-box; margin-bottom: 10px; }
    button { padding: 8px 14px; border: 0; border-radius: 6px; background: #2563eb; color: #fff; font: inherit; cursor: pointer; white-space: nowrap; }
    button.small { padding: 3px 10px; font-size: 13px; background: #eef0f3; color: #1f2328; }
    button:disabled { opacity: .6; cursor: wait; }
    .scroll { overflow-x: auto; }
    table { width: 100%; border-collapse: collapse; }
    th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #eef0f3; vertical-align: top; }
    th { font-size: 13px; color: #59636e; font-weight: 600; }
    td form { display: inline; }
    .head { display: flex; justify-content: space-between; align-items: baseline; }
    .title { display: flex; gap: 10px; }
    .title img { width: 36px; height: 54px; object-fit: cover; border-radius: 3px; flex-shrink: 0; }
    .msg { padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; background: #dcfce7; }
    .msg.err { background: #fee2e2; }
    .muted { color: #6b7280; font-size: 13px; word-break: break-all; }
    code { background: #f1f3f5; padding: 1px 5px; border-radius: 4px; font-size: 13px; }
    a { color: #2563eb; }
</style>
</head>
<body>
<h1>Movie API</h1>

<?php if (!empty($_GET['msg'])): ?><div class="msg"><?= h($_GET['msg']) ?></div><?php endif ?>
<?php if (!empty($_GET['err'])): ?><div class="msg err"><?= h($_GET['err']) ?></div><?php endif ?>

<section>
    <h2>Add a page</h2>
    <form method="post" class="row" onsubmit="busy(this, 'Scanning… this can take a minute')">
        <input type="hidden" name="action" value="add">
        <input type="url" name="url" placeholder="https://example.com/movies/" required>
        <button>Scan page</button>
    </form>
    <p class="muted">Paste the URL of a page that lists movie or episode links. The page is fetched and <?= h(config('openai_model')) ?> picks out the titles, seasons, episodes and quality.</p>
</section>

<section>
    <div class="head">
        <h2>Pages (<?= count($sources) ?>)</h2>
        <?php if ($sources): ?>
            <div>
                <form method="post" style="display: inline" onsubmit="busy(this, 'Rescanning every page…')">
                    <input type="hidden" name="action" value="rescan_all">
                    <button class="small">Rescan all</button>
                </form>
                <form method="post" style="display: inline" onsubmit="busy(this, 'Downloading…')">
                    <input type="hidden" name="action" value="artwork">
                    <button class="small">Fetch missing images</button>
                </form>
            </div>
        <?php endif ?>
    </div>
    <?php if (!$sources): ?>
        <p class="muted">Nothing yet. Add a page above.</p>
    <?php else: ?>
        <div class="scroll"><table>
            <tr><th>Page</th><th>Items</th><th>Scanned</th><th></th></tr>
            <?php foreach ($sources as $s): ?>
                <tr>
                    <td><a href="<?= h($s['url']) ?>" target="_blank" rel="noreferrer"><?= h($s['title']) ?></a><div class="muted"><?= h($s['url']) ?></div></td>
                    <td><?= $s['items'] ?></td>
                    <td class="muted"><?= h(date('Y-m-d H:i', strtotime($s['scanned_at']))) ?></td>
                    <td style="white-space: nowrap">
                        <form method="post" onsubmit="busy(this, 'Scanning…')">
                            <input type="hidden" name="action" value="rescan"><input type="hidden" name="id" value="<?= h($s['id']) ?>">
                            <button class="small">Rescan</button>
                        </form>
                        <form method="post" onsubmit="return confirm('Delete this page and its items?')">
                            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($s['id']) ?>">
                            <button class="small">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach ?>
        </table></div>
    <?php endif ?>
</section>

<section>
    <h2>Library (<?= count($items) ?>)</h2>
    <?php if ($items): ?>
        <input type="search" placeholder="Filter…" oninput="filterRows(this.value)">
        <div class="scroll"><table id="library">
            <thead><tr><th>Title</th><th>Type</th><th>Episode</th><th>Year</th><th>Quality</th><th>Version</th><th>Link</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr>
                    <td><div class="title">
                        <?php if ($it['poster']): ?><img src="<?= h($it['poster']) ?>" alt="" loading="lazy"><?php endif ?>
                        <div><?= h($it['title']) ?><div class="muted"><?= h($it['label']) ?></div></div>
                    </div></td>
                    <td><?= h($it['type']) ?></td>
                    <td><?= ($it['season'] !== null ? sprintf('S%02d', $it['season']) : '') . ($it['episode'] !== null ? sprintf('E%02d', $it['episode']) : '') ?></td>
                    <td><?= h($it['year']) ?></td>
                    <td><?= h($it['quality']) ?></td>
                    <td><?= h($it['version']) ?></td>
                    <td style="white-space: nowrap">
                        <a href="<?= h($it['url']) ?>" target="_blank" rel="noreferrer">open</a> · <a href="api.php?action=item&amp;id=<?= h($it['id']) ?>">json</a>
                        <?php if ($it['imdb_id']): ?> · <a href="https://www.imdb.com/title/<?= h($it['imdb_id']) ?>/" target="_blank" rel="noreferrer">imdb</a><?php endif ?>
                    </td>
                    <td style="white-space: nowrap">
                        <form method="post" onsubmit="return confirm(<?= h(json_encode('Delete this file? Rescans will skip it.')) ?>)">
                            <input type="hidden" name="action" value="delete_item"><input type="hidden" name="id" value="<?= h($it['id']) ?>">
                            <button class="small">Delete</button>
                        </form>
                        <?php $key = title_key($it) ?>
                        <form method="post" onsubmit="return confirm(<?= h(json_encode("Delete all {$titleCounts[$key]} files of \"{$it['title']}\"? Rescans will skip them.", JSON_UNESCAPED_UNICODE)) ?>)">
                            <input type="hidden" name="action" value="delete_title"><input type="hidden" name="key" value="<?= h($key) ?>">
                            <button class="small">Delete <?= $it['type'] === 'series' ? 'series' : 'movie' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table></div>
    <?php else: ?>
        <p class="muted">Items show up here after a page is scanned.</p>
    <?php endif ?>
</section>

<section>
    <h2>API</h2>
    <div class="scroll"><table>
        <tr><td><a href="api.php?action=items"><code>api.php?action=items</code></a></td><td>All items. Filters: <code>q</code> (search), <code>type</code>, <code>year</code>, <code>season</code>, <code>episode</code>, <code>quality</code>, <code>version</code> (SoftSub, HardSub, Dubbed), <code>imdb_id</code>, <code>source_id</code>. Paging: <code>limit</code>, <code>offset</code>.</td></tr>
        <tr><td><a href="api.php?action=movies"><code>api.php?action=movies</code></a></td><td>Movies only (same filters).</td></tr>
        <tr><td><a href="api.php?action=series"><code>api.php?action=series</code></a></td><td>All shows, without episodes: id, title, poster, background, season numbers, episode count, versions, qualities (same filters and paging).</td></tr>
        <tr><td><code>api.php?action=episodes&amp;id=SERIES_ID</code></td><td>One show's seasons and episodes. The id comes from the series list (usually the IMDb ID). Filters: <code>season</code>, <code>version</code>, <code>quality</code>.</td></tr>
        <tr><td><code>api.php?action=item&amp;id=ID</code></td><td>One item. Items and shows include <code>poster</code> and <code>background</code> image URLs when the IMDb ID is known.</td></tr>
        <tr><td><code>api.php?action=stream&amp;id=ID</code></td><td>Redirects to the file. Use it as the stream or download URL.</td></tr>
        <tr><td><a href="api.php?action=sources"><code>api.php?action=sources</code></a></td><td>The scanned pages.</td></tr>
    </table></div>
</section>

<script>
    function busy(form, text) {
        const button = form.querySelector('button');
        button.disabled = true;
        button.textContent = text;
    }
    function filterRows(q) {
        q = q.toLowerCase();
        document.querySelectorAll('#library tbody tr').forEach(tr => tr.hidden = !tr.textContent.toLowerCase().includes(q));
    }
</script>
</body>
</html>
