<?php
// Settings. Private ones are in secret.php.
$secret = require __DIR__ . '/secret.php';

return [
    'openai_api_key'  => getenv('OPENAI_API_KEY') ?: $secret['openai_api_key'],
    'openai_base_url' => getenv('OPENAI_BASE_URL') ?: 'https://api.avalai.ir/v1', // any OpenAI-compatible API, e.g. https://api.openai.com/v1
    'openai_model'    => 'gpt-6-luna',
    'links_per_call'  => 150, // big pages are sent to the LLM in batches of this many links
    'admin_password'  => $secret['admin_password'],
    'data_file'       => __DIR__ . '/data/library.sqlite',
];
