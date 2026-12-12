<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$agent = require_agent();
$pdo = get_pdo();

$allowedStatuses = ['all', 'open', 'in_progress', 'resolved'];
$status = (string) ($_GET['status'] ?? 'all');
if (!in_array($status, $allowedStatuses, true)) {
    $status = 'all';
}

$search = clean_text($_GET['q'] ?? '', 100);
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

// Status counts
$countStmt = $pdo->prepare('SELECT `status`, COUNT(*) AS `cnt` FROM `tickets` GROUP BY `status`');
$countStmt->execute();
$counts = [
    'all'         => 0,
    'open'        => 0,
    'in_progress' => 0,
    'resolved'    => 0,
];
foreach ($countStmt->fetchAll() as $row) {
    $st = (string) $row['status'];
    $cnt = (int) $row['cnt'];
    if (array_key_exists($st, $counts)) {
        $counts[$st] = $cnt;
    }
    $counts['all'] += $cnt;
}

$where = [];
$params = [];

if ($status !== 'all') {
    $where[] = 't.`status` = ?';
    $params[] = $status;
}

if ($search !== '') {
    $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
    $like = '%' . $escapedSearch . '%';
    if (ctype_digit($search)) {
        $where[] = '(t.`id` = ? OR t.`customer_name` LIKE ? ESCAPE \'\\\\\' OR t.`email` LIKE ? ESCAPE \'\\\\\')';
        $params[] = (int) $search;
        $params[] = $like;
        $params[] = $like;
    } else {
        $where[] = '(t.`customer_name` LIKE ? ESCAPE \'\\\\\' OR t.`email` LIKE ? ESCAPE \'\\\\\')';
        $params[] = $like;
        $params[] = $like;
    }
}

$whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

$totalStmt = $pdo->prepare("SELECT COUNT(*) FROM `tickets` t {$whereSql}");
$totalStmt->execute($params);
$total = (int) $totalStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$listSql = "
    SELECT
        t.`id`,
        t.`conversation_id`,
        t.`customer_name`,
        t.`email`,
        t.`status`,
        t.`assigned_agent_id`,
        a.`name` AS `assigned_agent_name`,
        t.`created_at`,
        t.`updated_at`
    FROM `tickets` t
    LEFT JOIN `agents` a ON a.`id` = t.`assigned_agent_id`
    {$whereSql}
    ORDER BY FIELD(t.`status`, 'open', 'in_progress', 'resolved'), t.`created_at` ASC, t.`id` ASC
    LIMIT ? OFFSET ?
";

$listStmt = $pdo->prepare($listSql);
$idx = 1;
foreach ($params as $param) {
    $listStmt->bindValue($idx++, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$listStmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
$listStmt->bindValue($idx, $offset, PDO::PARAM_INT);
$listStmt->execute();

$tickets = array_map(static function (array $row): array {
    return [
        'id'                  => (int) $row['id'],
        'conversation_id'     => (int) $row['conversation_id'],
        'customer_name'       => (string) $row['customer_name'],
        'email'               => (string) $row['email'],
        'status'              => (string) $row['status'],
        'assigned_agent_id'   => $row['assigned_agent_id'] !== null ? (int) $row['assigned_agent_id'] : null,
        'assigned_agent_name' => $row['assigned_agent_name'] !== null ? (string) $row['assigned_agent_name'] : null,
        'created_at'          => (string) $row['created_at'],
        'updated_at'          => (string) $row['updated_at'],
    ];
}, $listStmt->fetchAll());

if (($_GET['format'] ?? '') === 'json') {
    json_response([
        'counts'      => $counts,
        'tickets'     => $tickets,
        'page'        => $page,
        'per_page'    => $perPage,
        'total'       => $total,
        'total_pages' => $totalPages,
    ]);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Ticket Queue — SmartFAQ Admin</title>
  <style>
    :root {
      color-scheme: light;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      color: #1F3347;
      background: #FFE7EA;
    }

    * {
      box-sizing: border-box;
    }

    body {
      min-height: 100vh;
      margin: 0;
      background:
        radial-gradient(ellipse at 12% 10%, rgba(255, 255, 255, 0.8), transparent 38%),
        #FFE7EA;
    }

    header {
      border-bottom: 1px solid #F4D9B6;
      background: #FFFFFF;
      box-shadow: 0 4px 18px rgba(31, 51, 71, 0.05);
    }

    header nav {
      display: flex;
      width: min(1200px, calc(100% - 40px));
      min-height: 68px;
      margin: 0 auto;
      align-items: center;
      gap: 22px;
    }

    header nav strong {
      margin-right: auto;
      font-size: 1.05rem;
    }

    header nav span {
      color: #657789;
      font-size: 0.9rem;
    }

    a {
      color: #245F94;
      font-weight: 600;
      text-decoration: none;
    }

    a:hover {
      color: #163F65;
      text-decoration: underline;
    }

    .back-home-link {
      display: inline-flex;
      align-items: center;
      min-height: 40px;
      padding: 8px 14px;
      border: 1px solid #4898DF;
      border-radius: 9px;
      background: #5BAFF9;
      color: #1F3347;
      text-decoration: none;
    }

    .back-home-link:hover {
      background: #78BEFA;
      color: #1F3347;
      text-decoration: none;
    }

    main {
      width: min(1200px, calc(100% - 40px));
      margin: 40px auto;
    }

    h1 {
      margin: 0 0 24px;
      font-size: clamp(1.7rem, 4vw, 2.2rem);
      line-height: 1.2;
    }

    section[aria-label="Ticket counts"] {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
      gap: 12px;
      margin-bottom: 20px;
    }

    section[aria-label="Ticket counts"] a {
      padding: 14px 16px;
      border: 1px solid #F4D9B6;
      border-radius: 12px;
      background: #FFFFFF;
      box-shadow: 0 4px 14px rgba(31, 51, 71, 0.05);
    }

    form {
      display: grid;
      grid-template-columns: max-content minmax(140px, auto) max-content minmax(220px, 1fr) auto;
      align-items: end;
      gap: 10px 12px;
      margin-bottom: 18px;
      padding: 16px;
      border: 1px solid #F4D9B6;
      border-radius: 14px;
      background: #FFFFFF;
    }

    form label {
      padding-bottom: 10px;
      font-size: 0.9rem;
      font-weight: 600;
    }

    select,
    input[type="search"] {
      width: 100%;
      min-height: 42px;
      padding: 8px 11px;
      border: 1px solid #D3DCE4;
      border-radius: 9px;
      background: #FFFFFF;
      color: #1F3347;
      font: inherit;
    }

    select:focus,
    input[type="search"]:focus {
      border-color: #5BAFF9;
      outline: none;
      box-shadow: 0 0 0 3px rgba(91, 175, 249, 0.2);
    }

    button {
      min-height: 42px;
      padding: 8px 18px;
      border: 1px solid #4898DF;
      border-radius: 9px;
      background: #5BAFF9;
      color: #1F3347;
      font: inherit;
      font-weight: 700;
      cursor: pointer;
    }

    button:hover {
      background: #78BEFA;
    }

    table {
      width: 100%;
      overflow: hidden;
      border: 1px solid #F4D9B6;
      border-spacing: 0;
      border-radius: 14px;
      background: #FFFFFF;
      box-shadow: 0 8px 24px rgba(31, 51, 71, 0.06);
      text-align: left;
    }

    th,
    td {
      padding: 14px 16px;
      border-bottom: 1px solid #E8EDF2;
      white-space: nowrap;
    }

    th {
      background: #F7FAFC;
      color: #536779;
      font-size: 0.8rem;
      letter-spacing: 0.04em;
      text-transform: uppercase;
    }

    tbody tr:last-child td {
      border-bottom: 0;
    }

    tbody tr:hover {
      background: #FFFAF7;
    }

    main > nav[aria-label="Pagination"] {
      display: flex;
      justify-content: flex-end;
      align-items: center;
      gap: 16px;
      margin-top: 16px;
      color: #657789;
      font-size: 0.9rem;
    }

    @media (max-width: 760px) {
      header nav {
        flex-wrap: wrap;
        gap: 12px 16px;
        padding: 14px 0;
      }

      header nav strong {
        width: 100%;
      }

      main {
        margin: 28px auto;
      }

      form {
        grid-template-columns: max-content minmax(0, 1fr);
      }

      form label:first-of-type {
        grid-column: 1;
        grid-row: 1;
      }

      form select {
        grid-column: 2;
        grid-row: 1;
      }

      form label:nth-of-type(2) {
        grid-column: 1;
        grid-row: 2;
      }

      form input[type="search"] {
        grid-column: 2;
        grid-row: 2;
      }

      form button {
        grid-column: 1 / -1;
      }

      table {
        display: block;
        overflow-x: auto;
      }
    }
  </style>
</head>
<body>
  <header>
    <nav aria-label="Admin navigation">
      <strong>SmartFAQ Admin</strong>
      <span>Signed in as <?= e($agent['name']) ?></span>
      <a href="tickets.php" aria-current="page">Tickets</a>
      <a href="kb_manage.php">Knowledge Base</a>
      <a class="back-home-link" href="../demo/index.html">Back to Home</a>
      <a href="login.php?logout=1">Logout</a>
    </nav>
  </header>

  <main>
    <h1>Support Ticket Queue</h1>

    <section aria-label="Ticket counts">
      <a href="?status=all<?= $search !== '' ? '&q=' . e(urlencode($search)) : '' ?>">
        All (<span id="count-all"><?= e($counts['all']) ?></span>)
      </a>
      <a href="?status=open<?= $search !== '' ? '&q=' . e(urlencode($search)) : '' ?>">
        Open (<span id="count-open"><?= e($counts['open']) ?></span>)
      </a>
      <a href="?status=in_progress<?= $search !== '' ? '&q=' . e(urlencode($search)) : '' ?>">
        In Progress (<span id="count-in_progress"><?= e($counts['in_progress']) ?></span>)
      </a>
      <a href="?status=resolved<?= $search !== '' ? '&q=' . e(urlencode($search)) : '' ?>">
        Resolved (<span id="count-resolved"><?= e($counts['resolved']) ?></span>)
      </a>
    </section>

    <form method="get" action="tickets.php">
      <label for="status-filter">Status</label>
      <select id="status-filter" name="status">
        <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>All</option>
        <option value="open" <?= $status === 'open' ? 'selected' : '' ?>>Open</option>
        <option value="in_progress" <?= $status === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
        <option value="resolved" <?= $status === 'resolved' ? 'selected' : '' ?>>Resolved</option>
      </select>

      <label for="search-input">Search</label>
      <input id="search-input" name="q" type="search" value="<?= e($search) ?>" placeholder="Name, email, or ticket ID" />

      <button type="submit">Filter</button>
    </form>

    <table>
      <thead>
        <tr>
          <th>ID</th>
          <th>Customer</th>
          <th>Email</th>
          <th>Status</th>
          <th>Assigned Agent</th>
          <th>Created (UTC)</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody id="ticket-tbody">
        <?php if ($tickets === []): ?>
          <tr>
            <td colspan="7">No tickets found.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($tickets as $ticket): ?>
            <tr data-ticket-id="<?= e($ticket['id']) ?>">
              <td>#<?= e($ticket['id']) ?></td>
              <td><?= e($ticket['customer_name']) ?></td>
              <td><?= e($ticket['email']) ?></td>
              <td><?= e($ticket['status']) ?></td>
              <td><?= e($ticket['assigned_agent_name'] ?? 'Unassigned') ?></td>
              <td><?= e($ticket['created_at']) ?></td>
              <td><a href="ticket_view.php?id=<?= e($ticket['id']) ?>">View</a></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>

    <nav aria-label="Pagination">
      <?php if ($page > 1): ?>
        <a href="?status=<?= e(urlencode($status)) ?>&q=<?= e(urlencode($search)) ?>&page=<?= e($page - 1) ?>">Previous</a>
      <?php endif; ?>
      <span>Page <?= e($page) ?> of <?= e($totalPages) ?></span>
      <?php if ($page < $totalPages): ?>
        <a href="?status=<?= e(urlencode($status)) ?>&q=<?= e(urlencode($search)) ?>&page=<?= e($page + 1) ?>">Next</a>
      <?php endif; ?>
    </nav>
  </main>

  <script>
    (() => {
      const tbody = document.getElementById('ticket-tbody');
      const knownIds = new Set(
        Array.from(tbody.querySelectorAll('tr[data-ticket-id]')).map((tr) => tr.dataset.ticketId)
      );

      async function pollTickets() {
        try {
          const url = new URL(window.location.href);
          url.searchParams.set('format', 'json');
          const res = await fetch(url.toString(), { headers: { 'Accept': 'application/json' } });
          if (!res.ok) return;
          const data = await res.json();
          if (!data || !data.ok) return;

          if (data.counts) {
            ['all', 'open', 'in_progress', 'resolved'].forEach((key) => {
              const el = document.getElementById('count-' + key);
              if (el && data.counts[key] !== undefined) {
                el.textContent = String(data.counts[key]);
              }
            });
          }

          if (Array.isArray(data.tickets)) {
            tbody.innerHTML = '';
            if (data.tickets.length === 0) {
              const tr = document.createElement('tr');
              const td = document.createElement('td');
              td.colSpan = 7;
              td.textContent = 'No tickets found.';
              tr.appendChild(td);
              tbody.appendChild(tr);
              return;
            }

            data.tickets.forEach((ticket) => {
              const idStr = String(ticket.id);
              const tr = document.createElement('tr');
              tr.dataset.ticketId = idStr;
              if (!knownIds.has(idStr)) {
                tr.setAttribute('data-new', 'true');
                knownIds.add(idStr);
              }

              const cells = [
                '#' + idStr,
                ticket.customer_name,
                ticket.email,
                ticket.status,
                ticket.assigned_agent_name || 'Unassigned',
                ticket.created_at,
              ];
              cells.forEach((val) => {
                const td = document.createElement('td');
                td.textContent = val;
                tr.appendChild(td);
              });

              const actionTd = document.createElement('td');
              const link = document.createElement('a');
              link.href = 'ticket_view.php?id=' + encodeURIComponent(idStr);
              link.textContent = 'View';
              actionTd.appendChild(link);
              tr.appendChild(actionTd);

              tbody.appendChild(tr);
            });
          }
        } catch (_) {
          // Ignore transient polling failures
        }
      }

      setInterval(pollTickets, 5000);
    })();
  </script>
</body>
</html>
