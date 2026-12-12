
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
