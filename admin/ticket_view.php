<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$agent = require_agent();
$pdo = get_pdo();

$ticketId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int) $_GET['id'] : 0;
if ($ticketId <= 0) {
    if (($_GET['format'] ?? '') === 'json') {
        json_error('BAD_REQUEST', 'Invalid ticket ID.', 400);
    }
    http_response_code(400);
    exit('Invalid ticket ID.');
}

function load_ticket(PDO $pdo, int $ticketId): ?array
{
    $stmt = $pdo->prepare('
        SELECT
            t.`id`,
            t.`conversation_id`,
            t.`customer_name`,
            t.`email`,
            t.`status`,
            t.`assigned_agent_id`,
            a.`name` AS `assigned_agent_name`,
            t.`created_at`,
            t.`updated_at`,
            c.`status` AS `conversation_status`
        FROM `tickets` t
        INNER JOIN `conversations` c ON c.`id` = t.`conversation_id`
        LEFT JOIN `agents` a ON a.`id` = t.`assigned_agent_id`
        WHERE t.`id` = ?
        LIMIT 1
    ');
    $stmt->execute([$ticketId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

$ticket = load_ticket($pdo, $ticketId);
if ($ticket === null) {
    if (($_GET['format'] ?? '') === 'json') {
        json_error('NOT_FOUND', 'Ticket not found.', 404);
    }
    http_response_code(404);
    exit('Ticket not found.');
}

$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf()) {
        http_response_code(403);
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $action = clean_text($_POST['action'] ?? '', 30);

        try {
            if ($action === 'claim') {
                $stmt = $pdo->prepare('UPDATE `tickets` SET `assigned_agent_id` = ? WHERE `id` = ?');
                $stmt->execute([$agent['id'], $ticketId]);
                header('Location: ticket_view.php?id=' . $ticketId);
                exit;
            } elseif ($action === 'reply') {
                if ((string) $ticket['status'] === 'resolved') {
                    http_response_code(409);
                    $error = 'Cannot reply to a resolved ticket. Reopen the ticket first.';
                } else {
                    $rawBody = (string) ($_POST['body'] ?? '');
                    $trimmed = trim($rawBody);
                    if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 2000) {
                        http_response_code(400);
                        $error = 'Reply must be between 1 and 2000 characters.';
                    } else {
                        $body = clean_text($trimmed, 2000);
                        if ($body === '') {
                            http_response_code(400);
                            $error = 'Reply cannot be empty.';
                        } else {
                            $pdo->beginTransaction();

                            $msgStmt = $pdo->prepare('
                                INSERT INTO `messages` (`conversation_id`, `sender`, `body`)
                                VALUES (?, \'agent\', ?)
                            ');
                            $msgStmt->execute([(int) $ticket['conversation_id'], $body]);

                            $convStmt = $pdo->prepare('UPDATE `conversations` SET `status` = \'with_agent\' WHERE `id` = ?');
                            $convStmt->execute([(int) $ticket['conversation_id']]);

                            $tktStmt = $pdo->prepare('
                                UPDATE `tickets`
                                SET
                                    `status` = IF(`status` = \'open\', \'in_progress\', `status`),
                                    `assigned_agent_id` = COALESCE(`assigned_agent_id`, ?)
                                WHERE `id` = ?
                            ');
                            $tktStmt->execute([$agent['id'], $ticketId]);

                            $pdo->commit();
                            header('Location: ticket_view.php?id=' . $ticketId);
                            exit;
                        }
                    }
                }
            } elseif ($action === 'set_status') {
                $newStatus = clean_text($_POST['status'] ?? '', 20);
                if (!in_array($newStatus, ['open', 'in_progress', 'resolved'], true)) {
                    http_response_code(400);
                    $error = 'Invalid status selected.';
                } else {
                    $oldStatus = (string) $ticket['status'];
                    $pdo->beginTransaction();

                    $tktStmt = $pdo->prepare('UPDATE `tickets` SET `status` = ? WHERE `id` = ?');
                    $tktStmt->execute([$newStatus, $ticketId]);

                    if ($newStatus === 'resolved' && $oldStatus !== 'resolved') {
                        $convStmt = $pdo->prepare('UPDATE `conversations` SET `status` = \'closed\' WHERE `id` = ?');
                        $convStmt->execute([(int) $ticket['conversation_id']]);

                        $msgStmt = $pdo->prepare('
                            INSERT INTO `messages` (`conversation_id`, `sender`, `body`)
                            VALUES (?, \'bot\', ?)
                        ');
                        $msgStmt->execute([
                            (int) $ticket['conversation_id'],
                            'This conversation has been resolved. Start a new chat any time.',
                        ]);
                    } elseif ($newStatus !== 'resolved' && ($oldStatus === 'resolved' || (string) $ticket['conversation_status'] === 'closed')) {
                        $convStmt = $pdo->prepare('UPDATE `conversations` SET `status` = \'with_agent\' WHERE `id` = ?');
                        $convStmt->execute([(int) $ticket['conversation_id']]);
                    }

                    $pdo->commit();
                    header('Location: ticket_view.php?id=' . $ticketId);
                    exit;
                }
            } else {
                http_response_code(400);
                $error = 'Unsupported action.';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('ticket_view error: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Action failed. Please try again.';
        }

        // Reload after POST error
        $ticket = load_ticket($pdo, $ticketId) ?? $ticket;
    }
}

$afterId = isset($_GET['after_id']) && is_numeric($_GET['after_id']) ? max(0, (int) $_GET['after_id']) : 0;

if (($_GET['format'] ?? '') === 'json') {
    $msgStmt = $pdo->prepare('
        SELECT `id`, `sender`, `body`, `created_at`
        FROM `messages`
        WHERE `conversation_id` = ? AND `id` > ?
        ORDER BY `id` ASC
    ');
    $msgStmt->execute([(int) $ticket['conversation_id'], $afterId]);
    $newMessages = array_map(static function (array $row): array {
        return [
            'id'         => (int) $row['id'],
            'sender'     => (string) $row['sender'],
            'body'       => (string) $row['body'],
            'created_at' => (string) $row['created_at'],
        ];
    }, $msgStmt->fetchAll());

    json_response([
        'ticket_status'       => (string) $ticket['status'],
        'conversation_status' => (string) $ticket['conversation_status'],
        'assigned_agent_name' => $ticket['assigned_agent_name'] !== null ? (string) $ticket['assigned_agent_name'] : null,
        'messages'            => $newMessages,
    ]);
}

$msgStmt = $pdo->prepare('
    SELECT `id`, `sender`, `body`, `created_at`
    FROM `messages`
    WHERE `conversation_id` = ?
    ORDER BY `id` ASC
');
$msgStmt->execute([(int) $ticket['conversation_id']]);
$messages = $msgStmt->fetchAll();

$lastMessageId = 0;
foreach ($messages as $m) {
    $lastMessageId = max($lastMessageId, (int) $m['id']);
}

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Ticket #<?= e($ticket['id']) ?> — SmartFAQ Admin</title>
</head>
<body>
  <header>
    <nav aria-label="Admin navigation">
      <a href="tickets.php">Back to Queue</a>
      <a href="kb_manage.php">Knowledge Base</a>
      <a href="login.php?logout=1">Logout</a>
    </nav>
  </header>

  <main>
    <h1>Ticket #<?= e($ticket['id']) ?></h1>

    <?php if ($error !== ''): ?>
      <p role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <section aria-label="Ticket details">
      <h2>Customer &amp; Status</h2>
      <dl>
        <dt>Customer</dt>
        <dd><?= e($ticket['customer_name']) ?></dd>
        <dt>Email</dt>
        <dd><?= e($ticket['email']) ?></dd>
        <dt>Ticket Status</dt>
        <dd id="ticket-status"><?= e($ticket['status']) ?></dd>
        <dt>Conversation Status</dt>
        <dd id="conversation-status"><?= e($ticket['conversation_status']) ?></dd>
        <dt>Assigned Agent</dt>
        <dd id="assigned-agent"><?= e($ticket['assigned_agent_name'] ?? 'Unassigned') ?></dd>
        <dt>Created (UTC)</dt>
        <dd><?= e($ticket['created_at']) ?></dd>
      </dl>

      <form method="post" action="ticket_view.php?id=<?= e($ticket['id']) ?>">
        <input type="hidden" name="csrf_token" value="<?= e($token) ?>" />
        <input type="hidden" name="action" value="claim" />
        <button type="submit">Assign to me</button>
      </form>

      <form method="post" action="ticket_view.php?id=<?= e($ticket['id']) ?>">
        <input type="hidden" name="csrf_token" value="<?= e($token) ?>" />
        <input type="hidden" name="action" value="set_status" />
        <label for="status-select">Update Status</label>
        <select id="status-select" name="status">
          <option value="open" <?= $ticket['status'] === 'open' ? 'selected' : '' ?>>open</option>
          <option value="in_progress" <?= $ticket['status'] === 'in_progress' ? 'selected' : '' ?>>in_progress</option>
          <option value="resolved" <?= $ticket['status'] === 'resolved' ? 'selected' : '' ?>>resolved</option>
        </select>
        <button type="submit">Save Status</button>
      </form>
    </section>

    <section aria-label="Conversation transcript">
      <h2>Conversation</h2>
      <ul id="message-list" aria-live="polite">
        <?php foreach ($messages as $msg): ?>
          <li data-message-id="<?= e($msg['id']) ?>">
            <strong><?= e($msg['sender']) ?></strong>
            <span>(<?= e($msg['created_at']) ?>)</span>:
            <span><?= e($msg['body']) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>

      <?php if ($ticket['status'] === 'resolved'): ?>
        <p>This ticket is resolved. Change status above to reopen before replying.</p>
      <?php else: ?>
        <form method="post" action="ticket_view.php?id=<?= e($ticket['id']) ?>">
          <input type="hidden" name="csrf_token" value="<?= e($token) ?>" />
          <input type="hidden" name="action" value="reply" />
          <div>
            <label for="reply-body">Agent Reply</label>
            <textarea id="reply-body" name="body" rows="4" maxlength="2000" required></textarea>
          </div>
          <button type="submit">Send Reply</button>
        </form>
      <?php endif; ?>
    </section>
  </main>

  <script>
    (() => {
      const list = document.getElementById('message-list');
      const ticketId = <?= (int) $ticket['id'] ?>;
      let afterId = <?= (int) $lastMessageId ?>;

      async function pollMessages() {
        try {
          const url = `ticket_view.php?id=${ticketId}&format=json&after_id=${afterId}`;
          const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
          if (!res.ok) return;
          const data = await res.json();
          if (!data || !data.ok) return;

          const ticketStatusEl = document.getElementById('ticket-status');
          const convStatusEl = document.getElementById('conversation-status');
          const agentEl = document.getElementById('assigned-agent');
          if (ticketStatusEl && data.ticket_status) ticketStatusEl.textContent = data.ticket_status;
          if (convStatusEl && data.conversation_status) convStatusEl.textContent = data.conversation_status;
          if (agentEl) agentEl.textContent = data.assigned_agent_name || 'Unassigned';

          if (Array.isArray(data.messages)) {
            data.messages.forEach((msg) => {
              if (Number(msg.id) <= afterId) return;
              afterId = Number(msg.id);

              const li = document.createElement('li');
              li.dataset.messageId = String(msg.id);

              const senderEl = document.createElement('strong');
              senderEl.textContent = msg.sender;

              const timeEl = document.createElement('span');
              timeEl.textContent = ` (${msg.created_at}): `;

              const bodyEl = document.createElement('span');
              bodyEl.textContent = msg.body;

              li.appendChild(senderEl);
              li.appendChild(timeEl);
              li.appendChild(bodyEl);
              list.appendChild(li);
            });
          }
        } catch (_) {
          // Ignore transient polling failures
        }
      }

      setInterval(pollMessages, 4000);
    })();
  </script>
</body>
</html>
