<?php
/**
 * Lumina AI configuration example.
 * Online (InfinityFree): Groq free cloud AI — copy to ai-config.php,
 * paste your free key from https://console.groq.com/keys on api_key.
 * On your computer: local Ollama — base_url http://127.0.0.1:11434,
 * model llama3.2:latest (or qwen2.5:14b), api_key empty.
 * Never share ai-config.php; it can contain your API key.
 */
return [
    'base_url'        => 'https://api.groq.com/openai',
    'model'           => 'openai/gpt-oss-120b',
    'fallback_model'  => 'openai/gpt-oss-20b',
    'api_key'         => '',
    'timeout_seconds' => 45,
    'temperature'     => 0.2,
    'max_tokens'      => 1400,
    'rate_limit'      => 30,
];
