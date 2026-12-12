<?php

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/search_kb.php';
require_once __DIR__ . '/llm.php';

// Security note: All message bodies returned by this endpoint are plain text.
// Any client/widget must render them with textContent (never innerHTML).

try {
    cors_headers();

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        json_error('METHOD_NOT_ALLOWED', 'Only POST requests are allowed.', 405);
    }

    $input = read_json_input();
    $action = clean_text($input['action'] ?? '', 30);

    if ($action === 'send') {
        handle_send($input);
    } elseif ($action === 'poll') {
        handle_poll($input);
    } elseif ($action === 'history') {
        handle_history($input);
    } else {
        json_error('BAD_REQUEST', 'Invalid or missing action.', 400);
    }
} catch (Throwable $e) {
    error_log('chat error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Something went wrong', 500);
}

/**
 * Handle POST action=send: store user message, search KB, query LLM or escalate.
 */
function handle_send(array $input): never
{
    $rawMessage = $input['message'] ?? '';
    if (!is_string($rawMessage)) {
        json_error('BAD_REQUEST', 'Message must be a string.', 400);
    }

    $trimmedRaw = trim($rawMessage);
    if ($trimmedRaw === '') {
        json_error('BAD_REQUEST', 'Message cannot be empty.', 400);
    }
    if (mb_strlen($trimmedRaw, 'UTF-8') > MAX_MESSAGE_LEN) {
        json_error('BAD_REQUEST', 'Message exceeds maximum allowed length.', 400);
    }

    $message = clean_text($trimmedRaw, MAX_MESSAGE_LEN);
    if ($message === '') {
        json_error('BAD_REQUEST', 'Message cannot be empty.', 400);
    }

    $ip = client_ip();
    if (!rate_limit('chat_ip:' . $ip, 20, 60)) {
        json_error('RATE_LIMITED', 'Too many messages sent. Please wait a minute.', 429);
    }

    $rawToken = clean_text($input['session_token'] ?? '', 128);
    if ($rawToken !== '') {
        $tokenBucket = 'chat_tok:' . substr(hash_token($rawToken), 0, 32);
        if (!rate_limit($tokenBucket, 20, 60)) {
            json_error('RATE_LIMITED', 'Too many messages for this session. Please wait a minute.', 429);
        }
    }

    try {
        $pdo = get_pdo();
        $conversation = null;
        $issuedToken = null;

        if ($rawToken !== '') {
            $tokenHash = hash_token($rawToken);
            $stmt = $pdo->prepare('SELECT `id`, `status` FROM `conversations` WHERE `session_token` = ?');
            $stmt->execute([$tokenHash]);
            $conversation = $stmt->fetch() ?: null;
        }

        if ($conversation === null) {
            $issuedToken = new_token();
            $tokenHash = hash_token($issuedToken);
            $insertConv = $pdo->prepare('INSERT INTO `conversations` (`session_token`, `status`) VALUES (?, ?)');
            $insertConv->execute([$tokenHash, 'bot']);
            $conversation = [
                'id'     => (int) $pdo->lastInsertId(),
                'status' => 'bot',
            ];
        }

        $convId = (int) $conversation['id'];
        $status = (string) $conversation['status'];

        if ($status === 'closed') {
            json_error('CONVERSATION_CLOSED', 'This conversation has been closed. Please start a new chat.', 409);
        }

        // Persist user message
        $userMsgId = insert_message($pdo, $convId, 'user', $message);

        // If waiting for or chatting with a human agent, skip bot response
        if ($status === 'waiting' || $status === 'with_agent') {
            $payload = [
                'status'   => $status,
                'reply'    => null,
                'escalate' => false,
            ];
            if ($issuedToken !== null) {
                $payload['session_token'] = $issuedToken;
            }
            json_response($payload);
        }

        // Check for explicit human handoff intent
        $humanPattern = '/\b(human|agent|real person|representative|support team|talk to someone|customer care|live chat|ticket)\b/i';
        if (preg_match($humanPattern, $message) === 1) {
            $escalateText = 'Sure, I will connect you with a human agent. Please share your name and email to open a support ticket.';
            $replyRow = save_and_fetch_message($pdo, $convId, 'bot', $escalateText);

            $payload = [
                'status'   => $status,
                'reply'    => $replyRow,
                'escalate' => true,
            ];
            if ($issuedToken !== null) {
                $payload['session_token'] = $issuedToken;
            }
            json_response($payload);
        }

        // Search FAQ knowledge base
        $faqs = search_faqs($pdo, $message, KB_MAX_RESULTS);

        // Fetch recent user/bot history prior to the current message
        $histStmt = $pdo->prepare('
            SELECT `sender`, `body`
            FROM `messages`
            WHERE `conversation_id` = ?
              AND `sender` IN (\'user\', \'bot\')
              AND `id` < ?
            ORDER BY `id` DESC
            LIMIT ?
        ');
        $histStmt->bindValue(1, $convId, PDO::PARAM_INT);
        $histStmt->bindValue(2, $userMsgId, PDO::PARAM_INT);
        $histStmt->bindValue(3, HISTORY_TURNS, PDO::PARAM_INT);
        $histStmt->execute();
        $history = array_reverse($histStmt->fetchAll());

        $llmResult = ask_llm($message, $faqs, $history);

        if ($llmResult['status'] === 'answer' && $llmResult['text'] !== '') {
            $replyRow = save_and_fetch_message($pdo, $convId, 'bot', $llmResult['text']);
            $payload = [
                'status'   => $status,
                'reply'    => $replyRow,
                'escalate' => false,
            ];
            if ($issuedToken !== null) {
                $payload['session_token'] = $issuedToken;
            }
            json_response($payload);
        }

        if ($llmResult['status'] === 'error') {
            $escalateText = "I'm having trouble generating an automated answer right now, so I'll connect you with a human agent. Please share your name and email to open a support ticket.";
        } else {
            $escalateText = "I couldn't find a reliable answer, so I'll connect you with a human agent. Please share your name and email to open a support ticket.";
        }

        $replyRow = save_and_fetch_message($pdo, $convId, 'bot', $escalateText);
        $payload = [
            'status'   => $status,
            'reply'    => $replyRow,
            'escalate' => true,
        ];
        if ($issuedToken !== null) {
            $payload['session_token'] = $issuedToken;
        }
        json_response($payload);
    } catch (Throwable $e) {
        error_log('chat send error: ' . $e->getMessage());
        json_error('SERVER_ERROR', 'Unable to process message right now.', 500);
    }
}

/**
 * Handle POST action=poll: fetch messages after a given message ID.
 */
function handle_poll(array $input): never
{
    $rawToken = clean_text($input['session_token'] ?? '', 128);
    if ($rawToken === '') {
        json_error('BAD_REQUEST', 'session_token is required.', 400);
    }

    $tokenHash = hash_token($rawToken);
    $bucket = 'poll:' . substr($tokenHash, 0, 32) . ':' . client_ip();
    if (!rate_limit($bucket, 30, 60)) {
        json_error('RATE_LIMITED', 'Polling rate limit exceeded.', 429);
    }

    $afterId = isset($input['after_id']) && is_numeric($input['after_id'])
        ? max(0, (int) $input['after_id'])
        : 0;

    try {
        $pdo = get_pdo();
        $convStmt = $pdo->prepare('SELECT `id`, `status` FROM `conversations` WHERE `session_token` = ?');
        $convStmt->execute([$tokenHash]);
        $conversation = $convStmt->fetch();

        if (!$conversation) {
            json_error('NOT_FOUND', 'Conversation not found.', 404);
        }

        $msgStmt = $pdo->prepare('
            SELECT `id`, `sender`, `body`, `created_at`
            FROM `messages`
            WHERE `conversation_id` = ? AND `id` > ?
            ORDER BY `id` ASC
        ');
        $msgStmt->execute([(int) $conversation['id'], $afterId]);
        $messages = format_messages($msgStmt->fetchAll());

        json_response([
            'status'   => (string) $conversation['status'],
            'messages' => $messages,
        ]);
    } catch (Throwable $e) {
        error_log('chat poll error: ' . $e->getMessage());
        json_error('SERVER_ERROR', 'Unable to poll messages.', 500);
    }
}

/**
 * Handle POST action=history: return all messages in chronological order.
 */
function handle_history(array $input): never
{
    $rawToken = clean_text($input['session_token'] ?? '', 128);
    if ($rawToken === '') {
        json_error('BAD_REQUEST', 'session_token is required.', 400);
    }

    $tokenHash = hash_token($rawToken);
    $bucket = 'history:' . substr($tokenHash, 0, 32) . ':' . client_ip();
    if (!rate_limit($bucket, 30, 60)) {
        json_error('RATE_LIMITED', 'History rate limit exceeded.', 429);
    }

    try {
        $pdo = get_pdo();
        $convStmt = $pdo->prepare('SELECT `id`, `status` FROM `conversations` WHERE `session_token` = ?');
        $convStmt->execute([$tokenHash]);
        $conversation = $convStmt->fetch();

        if (!$conversation) {
            json_error('NOT_FOUND', 'Conversation not found.', 404);
        }

        $msgStmt = $pdo->prepare('
            SELECT `id`, `sender`, `body`, `created_at`
            FROM `messages`
            WHERE `conversation_id` = ?
            ORDER BY `id` ASC
        ');
        $msgStmt->execute([(int) $conversation['id']]);
        $messages = format_messages($msgStmt->fetchAll());

        json_response([
            'status'   => (string) $conversation['status'],
            'messages' => $messages,
        ]);
    } catch (Throwable $e) {
        error_log('chat history error: ' . $e->getMessage());
        json_error('SERVER_ERROR', 'Unable to load conversation history.', 500);
    }
}

function insert_message(PDO $pdo, int $conversationId, string $sender, string $body): int
{
    $stmt = $pdo->prepare('INSERT INTO `messages` (`conversation_id`, `sender`, `body`) VALUES (?, ?, ?)');
    $stmt->execute([$conversationId, $sender, $body]);
    return (int) $pdo->lastInsertId();
}

/**
 * @return array{id: int, sender: string, body: string, created_at: string}
 */
function save_and_fetch_message(PDO $pdo, int $conversationId, string $sender, string $body): array
{
    $id = insert_message($pdo, $conversationId, $sender, $body);
    $stmt = $pdo->prepare('SELECT `id`, `sender`, `body`, `created_at` FROM `messages` WHERE `id` = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();

    return [
        'id'         => (int) ($row['id'] ?? $id),
        'sender'     => (string) ($row['sender'] ?? $sender),
        'body'       => (string) ($row['body'] ?? $body),
        'created_at' => (string) ($row['created_at'] ?? gmdate('Y-m-d H:i:s')),
    ];
}

/**
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, array{id: int, sender: string, body: string, created_at: string}>
 */
function format_messages(array $rows): array
{
    return array_map(static function (array $row): array {
        return [
            'id'         => (int) $row['id'],
            'sender'     => (string) $row['sender'],
            'body'       => (string) $row['body'],
            'created_at' => (string) $row['created_at'],
        ];
    }, $rows);
}
