<?php
// The LLM call: which links are movies / episodes?

const LLM_PROMPT = <<<'TXT'
You get the links found on one web page, one per line as a JSON array:
[index, link text, url, surrounding text]

Return only the links that download or stream ONE movie or ONE TV episode: video files (.mkv, .mp4, .avi, .m3u8 ...) or download/play links for a specific title.
Skip everything else: navigation, folders, parent directory, sort links, categories, genres, tags, login, social, ads, trailers, subtitles, images, pages that only describe a title.

For each link you keep:
- i: the link's index.
- title: the clean movie name, or the show name for an episode. Replace dots/underscores with spaces and remove the year, quality, codec, release group and site tags. Keep the original language. Spell a show the same way for all its episodes.
- type: "series" for a TV episode (S01E02, 1x02, "Episode 5", a file inside a season folder ...), otherwise "movie".
- season, episode: numbers for episodes, else null. The season may only appear in the page title or URL (e.g. ".../S02/").
- year: release year if shown, else null.
- quality: resolution like "2160p", "1080p", "720p", "480p" (4K = 2160p) if shown, else null.
- imdb_id: the IMDb ID (like "tt0903747") if it appears in the link, the page URL or the page, else null. Never fill it in from memory.
- version: "SoftSub" (selectable subtitles, سافت ساب), "HardSub" (burned-in subtitles, زیرنویس چسبیده) or "Dubbed" (دوبله) when the link, folder or page says so, else null.
Use the page title and URL as context, e.g. the show name, IMDb ID or version may only appear in a folder name.
TXT;

const LLM_SCHEMA = [
    'type' => 'object',
    'properties' => [
        'items' => [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'i'       => ['type' => 'integer'],
                    'title'   => ['type' => 'string'],
                    'type'    => ['type' => 'string', 'enum' => ['movie', 'series']],
                    'year'    => ['type' => ['integer', 'null']],
                    'season'  => ['type' => ['integer', 'null']],
                    'episode' => ['type' => ['integer', 'null']],
                    'quality' => ['type' => ['string', 'null']],
                    'imdb_id' => ['type' => ['string', 'null']],
                    'version' => ['anyOf' => [['type' => 'string', 'enum' => ['SoftSub', 'HardSub', 'Dubbed']], ['type' => 'null']]],
                ],
                'required' => ['i', 'title', 'type', 'year', 'season', 'episode', 'quality', 'imdb_id', 'version'],
                'additionalProperties' => false,
            ],
        ],
    ],
    'required' => ['items'],
    'additionalProperties' => false,
];

// Send a batch of links to the LLM. Returns the movie/episode ones, described per LLM_SCHEMA.
function llm_parse_links(array $links, string $pageTitle, string $pageUrl): array
{
    $key = config('openai_api_key');
    if (!$key) throw new RuntimeException('Set your API key in secret.php (or the OPENAI_API_KEY environment variable).');

    $json = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    $lines = '';
    foreach ($links as $i => $l) {
        $lines .= json_encode([$i, $l['text'], $l['url'], $l['context']], $json) . "\n";
    }

    [$body] = http_request(rtrim(config('openai_base_url'), '/') . '/chat/completions', [
        CURLOPT_POST       => true,
        CURLOPT_TIMEOUT    => 300,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer $key"],
        CURLOPT_POSTFIELDS => json_encode([
            'model'           => config('openai_model'),
            'temperature'     => 0,
            'messages'        => [
                ['role' => 'system', 'content' => LLM_PROMPT],
                ['role' => 'user', 'content' => "Page title: $pageTitle\nPage URL: $pageUrl\n\nLinks:\n$lines"],
            ],
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'media_links', 'strict' => true, 'schema' => LLM_SCHEMA]],
        ], $json),
    ]);

    $choice = json_decode($body, true)['choices'][0] ?? null;
    if (($choice['finish_reason'] ?? '') === 'length') {
        throw new RuntimeException('The LLM answer was cut off. Lower links_per_call in config.php.');
    }
    $result = json_decode($choice['message']['content'] ?? '', true);
    if (!isset($result['items'])) {
        throw new RuntimeException('Unexpected LLM response: ' . mb_strimwidth($body, 0, 300, '…'));
    }
    return $result['items'];
}
