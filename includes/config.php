<?php

declare(strict_types=1);

// Block direct browser access to internal configuration
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit;
}

date_default_timezone_set('UTC');

$env = getenv('APP_ENV');
define('APP_ENV', ($env === 'prod' || $env === 'dev') ? $env : 'dev');

ini_set('log_errors', '1');
ini_set('display_errors', APP_ENV === 'dev' ? '1' : '0');
error_reporting(E_ALL);

// Database configuration
define('DB_HOST', getenv('DB_HOST') !== false ? (string) getenv('DB_HOST') : '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') !== false ? (int) getenv('DB_PORT') : 3307);
define('DB_NAME', getenv('DB_NAME') !== false ? (string) getenv('DB_NAME') : 'faq_chatbot');
define('DB_USER', getenv('DB_USER') !== false ? (string) getenv('DB_USER') : 'faq_user');
define('DB_PASS', getenv('DB_PASS') !== false ? (string) getenv('DB_PASS') : 'sambit123');

// Gemini's OpenAI-compatible API endpoint; never expose the key to the client.
define('LLM_API_URL', getenv('LLM_API_URL') !== false ? (string) getenv('LLM_API_URL') : 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions');
define('LLM_API_KEY', getenv('LLM_API_KEY') !== false ? (string) getenv('LLM_API_KEY') : '');
define('LLM_MODEL', getenv('LLM_MODEL') !== false ? (string) getenv('LLM_MODEL') : 'gemini-3.5-flash-lite');
define('LLM_TIMEOUT', getenv('LLM_TIMEOUT') !== false ? (int) getenv('LLM_TIMEOUT') : 60);

// Knowledge-base & chat limits
define('KB_MAX_RESULTS', getenv('KB_MAX_RESULTS') !== false ? (int) getenv('KB_MAX_RESULTS') : 3);
// Note: MySQL and MariaDB compute different FULLTEXT relevance scores; tune KB_MIN_SCORE per engine.
define('KB_MIN_SCORE', getenv('KB_MIN_SCORE') !== false ? (float) getenv('KB_MIN_SCORE') : 0.15);
define('HISTORY_TURNS', getenv('HISTORY_TURNS') !== false ? (int) getenv('HISTORY_TURNS') : 6);
define('MAX_MESSAGE_LEN', getenv('MAX_MESSAGE_LEN') !== false ? (int) getenv('MAX_MESSAGE_LEN') : 1000);

// CORS allowed origins
$originsEnv = getenv('ALLOWED_ORIGINS');
if ($originsEnv !== false && trim($originsEnv) !== '') {
    $parsedOrigins = array_values(array_filter(array_map('trim', explode(',', $originsEnv))));
    define('ALLOWED_ORIGINS', $parsedOrigins);
} else {
    define('ALLOWED_ORIGINS', ['http://localhost', 'http://127.0.0.1']);
}
