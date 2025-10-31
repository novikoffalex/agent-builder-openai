<?php
// Minimal PHP webhook for ManyChat ↔ OpenAI Responses API
// - POST JSON: { "text": "user message" }
// - Responds JSON: { "reply": string, "handoff": bool }

// Basic runtime config
date_default_timezone_set('UTC');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/error.log');

header('Content-Type: application/json; charset=utf-8');

// Health check for GET
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['status' => 'ok']);
    exit;
}

// Read input safely
function readJsonBody(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

// Send JSON response helper
function sendJson(array $payload, int $code = 200): void {
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// cURL POST helper
function httpPostJson(string $url, array $headers, array $body, int $timeoutSec = 30): array {
    $ch = curl_init($url);
    $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $opts = [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_TIMEOUT => $timeoutSec,
    ];
    curl_setopt_array($ch, $opts);
    $respBody = curl_exec($ch);
    $err = curl_error($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($respBody === false) {
        error_log('[OpenAI cURL error] ' . $err);
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $err];
    }

    $decoded = json_decode($respBody, true);
    if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        error_log('[OpenAI JSON decode error] ' . json_last_error_msg() . ' | Raw: ' . substr($respBody, 0, 2000));
        return ['ok' => false, 'status' => $status, 'data' => null, 'error' => 'invalid_json'];
    }

    if ($status < 200 || $status >= 300) {
        error_log('[OpenAI HTTP error] status=' . $status . ' body=' . substr($respBody, 0, 2000));
        return ['ok' => false, 'status' => $status, 'data' => $decoded, 'error' => 'http_error'];
    }

    return ['ok' => true, 'status' => $status, 'data' => $decoded, 'error' => null];
}

// Extract structured output from Responses API (supporting multiple shapes)
function extractResult(array $response): array {
    // Preferred: output_parsed (structured_output)
    if (isset($response['output_parsed']) && is_array($response['output_parsed'])) {
        $parsed = $response['output_parsed'];
        // If array with single object
        if (is_array($parsed) && isset($parsed[0]) && is_array($parsed[0])) {
            $parsed = $parsed[0];
        }
        $final = $parsed['final_answer'] ?? null;
        $handoff = $parsed['handoff'] ?? null;
        if (is_string($final) && is_bool($handoff)) {
            return ['final_answer' => $final, 'handoff' => $handoff];
        }
    }

    // Fallback: output_text contains JSON
    if (isset($response['output_text']) && is_string($response['output_text'])) {
        $maybe = json_decode($response['output_text'], true);
        if (is_array($maybe) && isset($maybe['final_answer']) && isset($maybe['handoff'])) {
            $final = is_string($maybe['final_answer']) ? $maybe['final_answer'] : null;
            $handoff = is_bool($maybe['handoff']) ? $maybe['handoff'] : null;
            if ($final !== null && $handoff !== null) {
                return ['final_answer' => $final, 'handoff' => $handoff];
            }
        }
    }

    // Another fallback: output as array of content blocks with text
    if (isset($response['output']) && is_array($response['output'])) {
        $texts = [];
        foreach ($response['output'] as $item) {
            if (isset($item['content']) && is_array($item['content'])) {
                foreach ($item['content'] as $c) {
                    if (($c['type'] ?? '') === 'output_text' && isset($c['text'])) {
                        $texts[] = $c['text'];
                    }
                }
            }
        }
        if (!empty($texts)) {
            $joined = trim(implode("\n", $texts));
            // Try JSON first
            $maybe = json_decode($joined, true);
            if (is_array($maybe) && isset($maybe['final_answer']) && isset($maybe['handoff'])) {
                $final = is_string($maybe['final_answer']) ? $maybe['final_answer'] : null;
                $handoff = is_bool($maybe['handoff']) ? $maybe['handoff'] : null;
                if ($final !== null && $handoff !== null) {
                    return ['final_answer' => $final, 'handoff' => $handoff];
                }
            }
            // Otherwise treat as plain text answer
            return ['final_answer' => $joined, 'handoff' => true];
        }
    }

    return ['final_answer' => null, 'handoff' => null];
}

// Main handler (POST only)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(['reply' => 'Method not allowed', 'handoff' => true], 405);
    exit;
}

$input = readJsonBody();
$userText = isset($input['text']) && is_string($input['text']) ? trim($input['text']) : '';

if ($userText === '') {
    sendJson(['reply' => 'Извините, сейчас не могу ответить.', 'handoff' => true], 200);
    exit;
}

$apiKey = getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? '');
if ($apiKey === '') {
    error_log('Missing OPENAI_API_KEY');
    sendJson(['reply' => 'Извините, сейчас не могу ответить.', 'handoff' => true], 200);
    exit;
}

$payload = [
    'model' => 'gpt-5.1-mini',
    'input' => [
        [
            'role' => 'system',
            'content' => 'Ты — ассистент службы поддержки Wanttopay. Отвечай кратко и по делу. Если вопрос про сервис, карты, регистрацию или оплату — ищи только по сайту faq.wanttopay.net. Формат ответа: JSON с полями final_answer и handoff.'
        ],
        [
            'role' => 'user',
            'content' => $userText,
        ],
    ],
    'tools' => [
        [
            'type' => 'web_search',
            'config' => [
                'site' => ['faq.wanttopay.net'],
                'search_context_size' => 'small',
            ],
        ],
        [
            'type' => 'structured_output',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'final_answer' => ['type' => 'string'],
                    'handoff' => ['type' => 'boolean'],
                ],
                'required' => ['final_answer', 'handoff'],
                'additionalProperties' => false,
            ],
        ],
    ],
];

$headers = [
    'Authorization: Bearer ' . $apiKey,
    'Content-Type: application/json',
];

$resp = httpPostJson('https://api.openai.com/v1/responses', $headers, $payload, 45);

if (!$resp['ok']) {
    sendJson([
        'reply' => 'Извините, сейчас не могу ответить.',
        'handoff' => true,
    ], 200);
    exit;
}

$result = extractResult($resp['data']);
$final = $result['final_answer'];
$handoff = $result['handoff'];

if (!is_string($final) || $final === '' || !is_bool($handoff)) {
    sendJson(['reply' => 'Извините, сейчас не могу ответить.', 'handoff' => true], 200);
    exit;
}

sendJson(['reply' => $final, 'handoff' => $handoff], 200);

// Heroku notes: use built-in server via Procfile: php -S 0.0.0.0:$PORT index.php
?>


