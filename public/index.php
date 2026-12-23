<?php
// Admin page: the library with its images, the web pages it was scanned from, and the API's endpoint list.
require __DIR__ . '/../src/bootstrap.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    set_time_limit(0);
    ignore_user_abort(true); // finish the scan even if the browser stops waiting
    try {
        // PHP drops the whole form when it's bigger than post_max_size
        if (!$_POST) throw new RuntimeException('The upload is too big. The server accepts files up to ' . ini_get('upload_max_filesize') . 'B.');
        $id = $_POST['id'] ?? '';
        $key = $_POST['key'] ?? '';
        switch ($_POST['action'] ?? '') {
            case 'add':
                $msg = 'Done: found ' . scan_source($_POST['url'] ?? '', true) . ' items, ' . update_artwork() . ' titles got new images.';
                break;
            case 'rescan_all':
                [$count, $errors] = rescan_all();
                $msg = "Rescanned all pages: $count items, " . update_artwork() . ' titles got new images.';
                if ($errors) throw new RuntimeException($msg . ' Failed: ' . implode(' | ', $errors));
                break;
            case 'delete_item':
                $msg = delete_items(fn($it) => $it['id'] === $id) . ' file deleted.';
                break;
            case 'delete_title':
                $msg = delete_items(fn($it) => title_key($it) === $key) . ' files deleted.';
                break;
            case 'rescan':
                $url = array_column(all_sources(), 'url', 'id')[$id] ?? throw new RuntimeException('Unknown page.');
                $msg = 'Rescanned: found ' . scan_source($url) . ' items, ' . update_artwork() . ' titles got new images.';
                break;
            case 'change_domain':
                [$fileCount, $pageCount] = change_domain($_POST['from'] ?? '', $_POST['to'] ?? '');
                $msg = 'Changed ' . url_base($_POST['from']) . ' to ' . url_base(trim($_POST['to'])) . ". Files: $fileCount, pages: $pageCount.";
                break;
            case 'artwork':
                $msg = 'Downloaded images for ' . update_artwork() . ' titles.';
                break;
            case 'set_image':
                set_custom_image(find_title($key), image_kind(), posted_image());
                $msg = 'Image saved.';
                break;
            case 'reset_image':
                reset_image(find_title($key), image_kind());
                $msg = 'Image reset.';
                break;
            case 'delete':
                db_update(function (PDO $db) use ($id) {
                    $db->prepare('DELETE FROM sources WHERE id = ?')->execute([$id]);
                    prune_artwork($db);
                });
                $msg = 'Page deleted.';
                break;
        }
        $result = ['msg' => $msg ?? ''];
    } catch (Throwable $e) {
        $result = ['err' => $e->getMessage()];
    }
    // redirect so a refresh doesn't resubmit, back to the view the form was on
    header('Location: index.php?' . http_build_query($result + array_diff_key($_GET, ['msg' => 1, 'err' => 1])));
    exit;
}

// Any item of the title; its images are the same on all of them.
function find_title(string $key): array
{
    foreach (all_items() as $it) {
        if (title_key($it) === $key) return $it;
    }
    throw new RuntimeException('This title is not in the library any more.');
}

function image_kind(): string
{
    $kind = $_POST['kind'] ?? '';
    return in_array($kind, IMAGE_KINDS, true) ? $kind : throw new InvalidArgumentException('Unknown kind of image.');
}

// The picture from the image form: an uploaded file, or else one downloaded from the pasted URL.
function posted_image(): string
{
    $error = $_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_OK) return file_get_contents($_FILES['file']['tmp_name']);
    if ($error === UPLOAD_ERR_INI_SIZE) throw new RuntimeException('That file is too big. The server accepts up to ' . ini_get('upload_max_filesize') . 'B.');
    if ($error !== UPLOAD_ERR_NO_FILE) throw new RuntimeException("The upload failed (PHP upload error $error). Please try again.");

    $url = trim($_POST['url'] ?? '');
    if (!preg_match('~^https?://~i', $url)) throw new InvalidArgumentException('Choose a file, or paste an http(s) image URL.');
    return http_request($url)[0];
}

$sources = all_sources();
$items = all_items();
$titles = [];
foreach ($items as $it) $titles[title_key($it)][] = $it;

$key = $_GET['title'] ?? '';
$files = $titles[$key] ?? []; // the title page's files
$view = $files ? 'title' : ($_GET['view'] ?? 'library');
$year = fn(array $files) => current(array_filter(array_column($files, 'year')));
// addresses in use => number of files, 0 for a site that only has a scanned page
$bases = fn(array $rows) => array_count_values(array_filter(array_map(fn($row) => url_base($row['url']), $rows)));
$domains = $bases($items) + array_fill_keys(array_keys($bases($sources)), 0);
$plural = fn(int $n, string $word) => "$n $word" . ($n === 1 ? '' : 's');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $files ? h($files[0]['title']) . ' · ' : '' ?>Movie API</title>
<link rel="stylesheet" href="style.css?<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>
<header class="topbar">
    <strong>Movie API</strong>
    <nav aria-label="Main">
        <a href="index.php" <?= in_array($view, ['pages', 'api'], true) ? '' : 'aria-current="page"' ?>>Library</a>
        <a href="index.php?view=pages" <?= $view === 'pages' ? 'aria-current="page"' : '' ?>>Pages</a>
        <a href="index.php?view=api" <?= $view === 'api' ? 'aria-current="page"' : '' ?>>API</a>
    </nav>
</header>
<main>

<?php if (!empty($_GET['msg'])): ?><div class="msg" role="status"><?= h($_GET['msg']) ?></div><?php endif ?>
<?php if (!empty($_GET['err'])): ?><div class="msg err" role="alert"><?= h($_GET['err']) ?></div><?php endif ?>

<?php if ($view === 'title'): $first = $files[0]; $noun = $first['type'] === 'series' ? 'series' : 'movie' ?>
    <a class="back" href="index.php">← Library</a>
    <div class="head">
        <div>
            <h1 dir="auto"><?= h($first['title']) ?></h1>
            <div class="muted">
                <?= h(implode(' · ', array_filter([ucfirst($noun), $year($files), $plural(count($files), 'file')]))) ?>
                <?php if ($first['imdb_id']): ?> · <a href="https://www.imdb.com/title/<?= h($first['imdb_id']) ?>/" target="_blank" rel="noreferrer">IMDb</a><?php endif ?>
            </div>
        </div>
        <form method="post" data-confirm="<?= h('Delete ' . $plural(count($files), 'file') . " of \"{$first['title']}\"? Rescans will skip them.") ?>">
            <input type="hidden" name="action" value="delete_title"><input type="hidden" name="key" value="<?= h($key) ?>">
            <button class="danger">Delete <?= $noun ?></button>
        </form>
    </div>

    <div class="images">
        <?php foreach (['poster' => ['Poster', 'Upright, 2:3. Shown in lists.'], 'background' => ['Album image', 'Wide, 16:9. Shown behind the title.']] as $kind => [$name, $hint]):
            $custom = str_starts_with((string) $first[$kind], 'images/custom-') ?>
            <section class="panel">
                <div class="<?= $kind ?>"><?php if ($first[$kind]): ?><img src="<?= h($first[$kind]) ?>" alt="Current <?= strtolower($name) ?>"><?php else: ?>No image<?php endif ?></div>
                <div>
                    <h2><?= $name ?></h2>
                    <div class="muted"><?= $hint ?> JPEG, PNG or WebP, up to <?= h(ini_get('upload_max_filesize')) ?>B.</div>
                    <form method="post" enctype="multipart/form-data" data-busy="Saving…">
                        <input type="hidden" name="action" value="set_image"><input type="hidden" name="key" value="<?= h($key) ?>"><input type="hidden" name="kind" value="<?= $kind ?>">
                        <input type="file" name="file" accept="image/jpeg,image/png,image/webp" aria-label="<?= $name ?> file">
                        <label class="muted">or an image URL <input type="url" name="url" placeholder="https://"></label>
                        <button class="primary">Save <?= strtolower($name) ?></button>
                    </form>
                    <?php if ($custom || ($first['imdb_id'] && !$first[$kind])): ?>
                        <form method="post" data-busy="Working…" <?= $custom ? 'data-confirm="Your image will be deleted. Continue?"' : '' ?>>
                            <input type="hidden" name="action" value="reset_image"><input type="hidden" name="key" value="<?= h($key) ?>"><input type="hidden" name="kind" value="<?= $kind ?>">
                            <button><?= $first['imdb_id'] ? 'Use the original' : 'Remove' ?></button>
                        </form>
                    <?php endif ?>
                </div>
            </section>
        <?php endforeach ?>
    </div>

    <h2>Files</h2>
    <div class="scroll"><table>
        <thead><tr><?php if ($noun === 'series'): ?><th>Episode</th><?php endif ?><th>File</th><th>Quality</th><th>Version</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($files as $it): ?>
            <tr>
                <?php if ($noun === 'series'): ?><td><?= ($it['season'] !== null ? sprintf('S%02d', $it['season']) : '') . ($it['episode'] !== null ? sprintf('E%02d', $it['episode']) : '') ?></td><?php endif ?>
                <td><div class="muted"><?= h($it['label']) ?></div></td>
                <td><?= h($it['quality']) ?></td>
                <td><?= h($it['version']) ?></td>
                <td class="actions">
                    <a href="<?= h($it['url']) ?>" target="_blank" rel="noreferrer">Open</a> · <a href="api.php?action=item&amp;id=<?= h($it['id']) ?>">JSON</a>
                    <form method="post" data-confirm="Delete this file? Rescans will skip it.">
                        <input type="hidden" name="action" value="delete_item"><input type="hidden" name="id" value="<?= h($it['id']) ?>">
                        <button class="danger" aria-label="Delete <?= h($it['label']) ?>">Delete</button>
                    </form>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>

<?php elseif ($view === 'pages'): ?>
    <section class="panel">
        <h2>Add a page</h2>
        <form method="post" class="bar" data-busy="Scanning… this can take a minute">
            <input type="hidden" name="action" value="add">
            <input class="grow" type="url" name="url" placeholder="https://example.com/movies/" aria-label="Page URL" required>
            <button class="primary">Scan page</button>
        </form>
        <p class="muted">Paste the URL of a page that lists movie or episode links. The page is fetched and <?= h(config('openai_model')) ?> picks out the titles, seasons, episodes and quality.</p>
    </section>

    <div class="head">
        <h2>Scanned pages (<?= count($sources) ?>)</h2>
        <?php if ($sources): ?>
            <form method="post" data-busy="Rescanning every page…">
                <input type="hidden" name="action" value="rescan_all">
                <button>Rescan all</button>
            </form>
        <?php endif ?>
    </div>
    <?php if (!$sources): ?>
        <p class="muted">Nothing yet. Add a page above.</p>
    <?php else: ?>
        <div class="scroll"><table>
            <thead><tr><th>Page</th><th>Items</th><th>Scanned</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($sources as $s): ?>
                <tr>
                    <td><a href="<?= h($s['url']) ?>" target="_blank" rel="noreferrer"><?= h($s['title']) ?></a><div class="muted"><?= h($s['url']) ?></div></td>
                    <td><?= $s['items'] ?></td>
                    <td style="white-space: nowrap"><?= h(date('Y-m-d H:i', strtotime($s['scanned_at']))) ?></td>
                    <td class="actions">
                        <form method="post" data-busy="Scanning…">
                            <input type="hidden" name="action" value="rescan"><input type="hidden" name="id" value="<?= h($s['id']) ?>">
                            <button>Rescan</button>
                        </form>
                        <form method="post" data-confirm="Delete this page and its items?">
                            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($s['id']) ?>">
                            <button class="danger">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table></div>
    <?php endif ?>

    <?php if ($domains): ?>
        <section class="panel">
            <h2>Change a domain</h2>
            <form method="post" class="bar" data-busy="Changing…">
                <input type="hidden" name="action" value="change_domain">
                <select class="grow" name="from" aria-label="Current address">
                    <?php foreach ($domains as $base => $n): ?><option value="<?= h($base) ?>"><?= h("$base (" . $plural($n, 'file') . ')') ?></option><?php endforeach ?>
                </select>
                <span aria-hidden="true">→</span>
                <input class="grow" type="url" name="to" placeholder="https://new-domain.org" aria-label="New address" required>
                <button class="primary">Change domain</button>
            </form>
            <p class="muted">For when a site moves. Updates every file and scanned page on that address. Only the domain changes: folders and file names stay the same, so you can paste any link from the new site.</p>
        </section>
    <?php endif ?>

<?php elseif ($view === 'api'): ?>
    <h1 style="margin-bottom: 16px">API</h1>
    <div class="scroll"><table>
        <tr><td><a href="api.php?action=items"><code>api.php?action=items</code></a></td><td>All items. Filters: <code>q</code> (search), <code>type</code>, <code>year</code>, <code>season</code>, <code>episode</code>, <code>quality</code>, <code>version</code> (SoftSub, HardSub, Dubbed), <code>imdb_id</code>, <code>source_id</code>. Paging: <code>limit</code>, <code>offset</code>.</td></tr>
        <tr><td><a href="api.php?action=movies"><code>api.php?action=movies</code></a></td><td>Movies only (same filters).</td></tr>
        <tr><td><a href="api.php?action=series"><code>api.php?action=series</code></a></td><td>All shows, without episodes: id, title, poster, background, season numbers, episode count, versions, qualities (same filters and paging).</td></tr>
        <tr><td><code>api.php?action=episodes&amp;id=SERIES_ID</code></td><td>One show's seasons and episodes. The id comes from the series list (usually the IMDb ID). Filters: <code>season</code>, <code>version</code>, <code>quality</code>.</td></tr>
        <tr><td><code>api.php?action=item&amp;id=ID</code></td><td>One item. Items and shows include <code>poster</code> and <code>background</code> image URLs when the title has them.</td></tr>
        <tr><td><code>api.php?action=stream&amp;id=ID</code></td><td>Redirects to the file. Use it as the stream or download URL.</td></tr>
        <tr><td><a href="api.php?action=sources"><code>api.php?action=sources</code></a></td><td>The scanned pages.</td></tr>
    </table></div>

<?php elseif (!$titles): ?>
    <h1>Your library is empty</h1>
    <p><a href="index.php?view=pages">Add a page</a> that lists movie or episode links to fill it.</p>

<?php else: ?>
    <div class="bar" id="filters">
        <input class="grow" type="search" id="q" placeholder="Search titles and file names" aria-label="Search titles and file names">
        <select id="type" aria-label="Type">
            <option value="">Movies and series</option>
            <option value="movie">Movies</option>
            <option value="series">Series</option>
        </select>
        <label><input type="checkbox" id="missing"> Missing images</label>
        <form method="post" data-busy="Downloading…">
            <input type="hidden" name="action" value="artwork">
            <button>Fetch missing images</button>
        </form>
    </div>
    <p class="muted" id="count" role="status"></p>
    <ul class="grid">
        <?php foreach ($titles as $titleKey => $files): $first = $files[0];
            $missing = array_keys(array_filter(['poster' => !$first['poster'], 'album image' => !$first['background']])) ?>
            <li data-type="<?= h($first['type']) ?>" data-missing="<?= $missing ? 1 : '' ?>" data-search="<?= h($first['title'] . ' ' . implode(' ', array_column($files, 'label'))) ?>">
                <a href="index.php?<?= h(http_build_query(['title' => $titleKey])) ?>">
                    <div class="poster"><?php if ($first['poster']): ?><img src="<?= h($first['poster']) ?>" alt="" loading="lazy"><?php else: ?>No poster<?php endif ?></div>
                    <div class="name" dir="auto"><?= h($first['title']) ?></div>
                    <div class="muted"><?= h(implode(' · ', array_filter([$year($files), $plural(count($files), $first['type'] === 'series' ? 'episode file' : 'file')]))) ?></div>
                    <?php if ($missing): ?><div class="warn">No <?= implode(' or ', $missing) ?></div><?php endif ?>
                </a>
            </li>
        <?php endforeach ?>
    </ul>
<?php endif ?>
</main>

<script>
    document.addEventListener('submit', e => {
        const { confirm: question, busy } = e.target.dataset;
        if (question && !confirm(question)) return e.preventDefault();
        const button = e.target.querySelector('button');
        button.disabled = true;
        if (busy) button.textContent = busy;
    });

    // preview the chosen file before saving
    document.addEventListener('change', e => {
        if (e.target.type !== 'file' || !e.target.files[0]) return;
        const img = new Image();
        img.alt = 'Preview, not saved yet';
        img.src = URL.createObjectURL(e.target.files[0]);
        e.target.closest('.panel').firstElementChild.replaceChildren(img);
    });

    const filters = document.getElementById('filters');
    if (filters) {
        const [q, type, missing, count] = ['q', 'type', 'missing', 'count'].map(id => document.getElementById(id));
        const cards = [...document.querySelectorAll('.grid li')];
        const filter = () => {
            const text = q.value.trim().toLowerCase();
            let shown = 0;
            for (const li of cards) {
                li.hidden = !li.dataset.search.toLowerCase().includes(text) || (type.value && li.dataset.type !== type.value) || (missing.checked && !li.dataset.missing);
                if (!li.hidden) shown++;
            }
            count.textContent = shown === cards.length ? `${shown} title${shown === 1 ? '' : 's'}` : `${shown} of ${cards.length} titles`;
            sessionStorage.filters = JSON.stringify([q.value, type.value, missing.checked]);
        };
        // keep the filters while going through the titles
        [q.value, type.value, missing.checked] = JSON.parse(sessionStorage.filters ?? '["", "", false]');
        filters.addEventListener('input', filter);
        filter();
    }
</script>
</body>
</html>
