<?php
// Fetching a web page and listing its links.

// GET a URL (or POST, via $options). Returns [body, final URL after redirects].
function http_request(string $url, array $options = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, $options + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_MAXFILESIZE    => 20 * 1024 * 1024, // stop if someone pastes a link to a video file instead of a page
        CURLOPT_ENCODING       => '',               // accept gzip
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
    ]);
    // WAMP's PHP ships without a CA bundle, so trust the Windows certificate store instead.
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
    $body = curl_exec($ch);
    if ($body === false) {
        throw new RuntimeException("Could not fetch $url: " . curl_error($ch));
    }
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($status >= 400) {
        throw new RuntimeException("$url answered HTTP $status: " . mb_strimwidth(strip_tags($body), 0, 300, '…'));
    }
    return [$body, curl_getinfo($ch, CURLINFO_EFFECTIVE_URL)];
}

// All links on the page as ['text', 'url', 'context'] with absolute URLs. Returns [page title, links].
function extract_links(string $html, string $pageUrl): array
{
    libxml_use_internal_errors(true); // real-world HTML is rarely valid
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    $xpath = new DOMXPath($doc);

    $title = squish($xpath->evaluate('string(//title)'));
    $base = trim($xpath->evaluate('string(//base/@href)'));
    $base = $base !== '' ? abs_url($base, $pageUrl) : $pageUrl;

    $links = [];
    foreach ($xpath->query('//a[@href] | //video[@src] | //source[@src]') as $el) {
        $href = trim($el->getAttribute($el->nodeName === 'a' ? 'href' : 'src'));
        if ($href === '' || $href[0] === '#' || preg_match('~^(javascript|mailto|tel|data):~i', $href)) continue;

        $url = abs_url($href, $base);
        $text = squish($el->textContent) ?: squish($el->getAttribute('title') ?: $xpath->evaluate('string(.//img/@alt)', $el));
        if (isset($links[$url])) {
            $links[$url]['text'] = $links[$url]['text'] ?: $text; // same link twice (poster + title): keep the one with text
            continue;
        }
        $links[$url] = ['text' => $text, 'url' => $url, 'context' => link_context($xpath, $el, $text)];
    }
    return [$title, array_values($links)];
}

// Text of the link's table row / list item / card: often holds the year, quality or episode number.
function link_context(DOMXPath $xpath, DOMNode $el, string $text): string
{
    for ($node = $el->parentNode, $depth = 0; $node instanceof DOMElement && $depth < 3; $node = $node->parentNode, $depth++) {
        if ($node->childNodes->length > 20) break; // that's the whole list, not one entry
        $parts = [];
        foreach ($xpath->query('.//text()', $node) as $t) $parts[] = $t->nodeValue; // keeps table cells apart
        $context = squish(implode(' ', $parts));
        if (mb_strlen($context) > 250) break;
        if (mb_strlen($context) > mb_strlen($text) + 3) return $context; // first wrapper that adds something
    }
    return '';
}

// Resolve a relative link against the page URL, like a browser does.
function abs_url(string $href, string $base): string
{
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) return $href; // already absolute
    $b = parse_url($base);
    if (str_starts_with($href, '//')) return $b['scheme'] . ':' . $href;
    $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    $basePath = $b['path'] ?? '/';
    if ($href[0] === '?') return $origin . $basePath . $href;

    $suffix = ''; // keep ?query and #fragment out of the path math
    if (($cut = strcspn($href, '?#')) < strlen($href)) {
        [$href, $suffix] = [substr($href, 0, $cut), substr($href, $cut)];
    }
    $path = $href[0] === '/' ? $href : substr($basePath, 0, strrpos($basePath, '/') + 1) . $href;

    $segments = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg === '..') {
            if (count($segments) > 1) array_pop($segments);
        } elseif ($seg !== '.') {
            $segments[] = $seg;
        }
    }
    return $origin . implode('/', $segments) . $suffix;
}

function squish(?string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', (string) $s) ?? (string) $s);
}
