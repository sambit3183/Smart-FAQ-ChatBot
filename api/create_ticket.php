<?php

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

require_once __DIR__ . '/../includes/helpers.php';

try {
    cors_headers();

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        json_error('METHOD_NOT_ALLOWED', 'Only POST requests are allowed.', 405);
    }

    $input = read_json_input();

    $rawToken = clean_text($input['session_token'] ?? '', 128);
    if ($rawToken === '') {
        json_error('BAD_REQUEST', 'session_token is required.', 400);
    }

    $rawName = $input['name'] ?? '';
    if (!is_string($rawName)) {
        json_error('BAD_REQUEST', 'Name must be a string.', 400);
    }
    $trimmedName = trim($rawName);
    if ($trimmedName === '' || mb_strlen($trimmedName, 'UTF-8') > 100) {
        json_error('BAD_REQUEST', 'Name must be between 1 and 100 characters.', 400);
    }
    $name = clean_text($trimmedName, 100);
    if ($name === '') {
        json_error('BAD_REQUEST', 'Name must be between 1 and 100 characters.', 400);
    }

    $rawEmail = $input['email'] ?? '';
    if (!is_string($rawEmail)) {
        json_error('BAD_REQUEST', 'Email must be a string.', 400);
    }
    $email = clean_text($rawEmail, 190);
    if (!valid_email($email)) {
        json_error('BAD_REQUEST', 'A valid email address is required.', 400);
    }

    if (!rate_limit('ticket_ip:' . client_ip(), 5, 3600)) {
        json_error('RATE_LIMITED', 'Too many tickets created. Please try again later.', 429);
    }

    $pdo = get_pdo();
    $tokenHash = hash_token($rawToken);

    $convStmt = $pdo->prepare('SELECT `id`, `status` FROM `conversations` WHERE `session_token` = ?');
    $convStmt->execute([$tokenHash]);
    $conversation = $convStmt->fetch();

    if (!$conversation) {
        json_error('NOT_FOUND', 'Conversation not found.', 404);
    }

    $convId = (int) $conversation['id'];

    $pdo->beginTransaction();

    // Idempotency check under row lock
    $existingStmt = $pdo->prepare('SELECT `id`, `status` FROM `tickets` WHERE `conversation_id` = ? FOR UPDATE');
    $existingStmt->execute([$convId]);
    $existing = $existingStmt->fetch();

    if ($existing) {
        $pdo->commit();
        json_response([
            'ticket_id' => (int) $existing['id'],
            'status'    => (string) $existing['status'],
        ]);
    }

    if ((string) $conversation['status'] === 'closed') {
        $pdo->rollBack();
        json_error('CONVERSATION_CLOSED', 'Cannot create a ticket for a closed conversation.', 409);
    }

    $insertTicket = $pdo->prepare('
        INSERT INTO `tickets` (`conversation_id`, `customer_name`, `email`, `status`)
        VALUES (?, ?, ?, \'open\')
    ');
    $insertTicket->execute([$convId, $name, $email]);
    $ticketId = (int) $pdo->lastInsertId();

    $updateConv = $pdo->prepare('UPDATE `conversations` SET `status` = \'waiting\' WHERE `id` = ?');
    $updateConv->execute([$convId]);

    $botMessage = "Ticket #{$ticketId} created. A human agent will reply here soon.";
    $insertMsg = $pdo->prepare('INSERT INTO `messages` (`conversation_id`, `sender`, `body`) VALUES (?, \'bot\', ?)');
    $insertMsg->execute([$convId, $botMessage]);

    $pdo->commit();

    json_response([
        'ticket_id' => $ticketId,
        'status'    => 'open',
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('create_ticket error: ' . $e->getMessage());
    json_error('SERVER_ERROR', 'Something went wrong', 500);
}
