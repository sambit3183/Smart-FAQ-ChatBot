<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$agent = require_agent();
$pdo = get_pdo();

$error = '';
$notice = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf()) {
        http_response_code(403);
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $action = clean_text($_POST['action'] ?? '', 20);

        try {
            if ($action === 'add' || $action === 'edit') {
                $faqId = isset($_POST['id']) && is_numeric($_POST['id']) ? (int) $_POST['id'] : 0;
                $rawQuestion = trim((string) ($_POST['question'] ?? ''));
                $rawAnswer = trim((string) ($_POST['answer'] ?? ''));
                $rawCategory = trim((string) ($_POST['category'] ?? 'General'));

                $questionLen = mb_strlen($rawQuestion, 'UTF-8');
                $answerLen = mb_strlen($rawAnswer, 'UTF-8');
                $categoryLen = mb_strlen($rawCategory, 'UTF-8');

                if ($questionLen < 5 || $questionLen > 255) {
                    http_response_code(400);
                    $error = 'Question must be between 5 and 255 characters.';
                } elseif ($answerLen < 5 || $answerLen > 5000) {
                    http_response_code(400);
                    $error = 'Answer must be between 5 and 5000 characters.';
                } elseif ($categoryLen > 80) {
                    http_response_code(400);
                    $error = 'Category must be 80 characters or fewer.';
                } else {
                    $question = clean_text($rawQuestion, 255);
                    $answer = clean_text($rawAnswer, 5000);
                    $category = clean_text($rawCategory, 80);
                    if ($category === '') {
                        $category = 'General';
                    }

                    if ($action === 'add') {
                        $stmt = $pdo->prepare('INSERT INTO `faqs` (`question`, `answer`, `category`) VALUES (?, ?, ?)');
                        $stmt->execute([$question, $answer, $category]);
                        header('Location: kb_manage.php?msg=added');
                        exit;
                    } elseif ($faqId > 0) {
                        $stmt = $pdo->prepare('UPDATE `faqs` SET `question` = ?, `answer` = ?, `category` = ? WHERE `id` = ?');
                        $stmt->execute([$question, $answer, $category, $faqId]);
                        header('Location: kb_manage.php?msg=updated');
                        exit;
                    } else {
                        http_response_code(400);
                        $error = 'Invalid FAQ ID.';
                    }
                }
            } elseif ($action === 'delete') {
                $faqId = isset($_POST['id']) && is_numeric($_POST['id']) ? (int) $_POST['id'] : 0;
                if ($faqId <= 0) {
                    http_response_code(400);
                    $error = 'Invalid FAQ ID.';
                } else {
                    $stmt = $pdo->prepare('DELETE FROM `faqs` WHERE `id` = ?');
                    $stmt->execute([$faqId]);
                    header('Location: kb_manage.php?msg=deleted');
                    exit;
                }
            } else {
                http_response_code(400);
                $error = 'Unsupported action.';
            }
        } catch (Throwable $e) {
            error_log('kb_manage error: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Database error while updating FAQs.';
        }
    }
}

$msgFlag = (string) ($_GET['msg'] ?? '');
if ($msgFlag === 'added') {
    $notice = 'FAQ added.';
} elseif ($msgFlag === 'updated') {
    $notice = 'FAQ updated.';
} elseif ($msgFlag === 'deleted') {
    $notice = 'FAQ deleted.';
}

// Optional edit or delete confirmation targets
$editFaq = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT `id`, `question`, `answer`, `category` FROM `faqs` WHERE `id` = ?');
    $stmt->execute([(int) $_GET['edit']]);
    $editFaq = $stmt->fetch() ?: null;
}

$confirmDeleteFaq = null;
if (isset($_GET['confirm_delete']) && is_numeric($_GET['confirm_delete'])) {
    $stmt = $pdo->prepare('SELECT `id`, `question` FROM `faqs` WHERE `id` = ?');
    $stmt->execute([(int) $_GET['confirm_delete']]);
    $confirmDeleteFaq = $stmt->fetch() ?: null;
}

// Filters and pagination
$search = clean_text($_GET['q'] ?? '', 100);
$categoryFilter = clean_text($_GET['category'] ?? '', 80);
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$categoriesStmt = $pdo->prepare('SELECT DISTINCT `category` FROM `faqs` ORDER BY `category` ASC');
$categoriesStmt->execute();
$categories = $categoriesStmt->fetchAll(PDO::FETCH_COLUMN);

$where = [];
$params = [];

if ($categoryFilter !== '') {
    $where[] = '`category` = ?';
    $params[] = $categoryFilter;
}

if ($search !== '') {
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
    $like = '%' . $escaped . '%';
    $where[] = '(`question` LIKE ? ESCAPE \'\\\\\' OR `answer` LIKE ? ESCAPE \'\\\\\')';
    $params[] = $like;
    $params[] = $like;
}

$whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM `faqs` {$whereSql}");
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$listStmt = $pdo->prepare("
    SELECT `id`, `question`, `answer`, `category`, `updated_at`
    FROM `faqs`
    {$whereSql}
    ORDER BY `id` DESC
    LIMIT ? OFFSET ?
");
$idx = 1;
foreach ($params as $param) {
    $listStmt->bindValue($idx++, $param, PDO::PARAM_STR);
}
$listStmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
$listStmt->bindValue($idx, $offset, PDO::PARAM_INT);
$listStmt->execute();
$faqs = $listStmt->fetchAll();

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Knowledge Base — SmartFAQ Admin</title>
</head>
<body>
  <header>
    <nav aria-label="Admin navigation">
      <strong>SmartFAQ Admin</strong>
      <span>Signed in as <?= e($agent['name']) ?></span>
      <a href="tickets.php">Tickets</a>
      <a href="kb_manage.php" aria-current="page">Knowledge Base</a>
      <a href="login.php?logout=1">Logout</a>
    </nav>
  </header>

  <main>
    <h1>Manage FAQs</h1>

    <?php if ($notice !== ''): ?>
      <p role="status"><?= e($notice) ?></p>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
      <p role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <?php if ($confirmDeleteFaq !== null): ?>
      <section aria-label="Confirm FAQ deletion">
        <h2>Confirm Delete</h2>
        <p>Are you sure you want to delete FAQ #<?= e($confirmDeleteFaq['id']) ?>: "<?= e($confirmDeleteFaq['question']) ?>"?</p>
        <form method="post" action="kb_manage.php">
          <input type="hidden" name="csrf_token" value="<?= e($token) ?>" />
          <input type="hidden" name="action" value="delete" />
          <input type="hidden" name="id" value="<?= e($confirmDeleteFaq['id']) ?>" />
          <button type="submit">Confirm Delete</button>
          <a href="kb_manage.php">Cancel</a>
        </form>
      </section>
    <?php endif; ?>

    <section aria-label="<?= $editFaq ? 'Edit FAQ' : 'Add FAQ' ?>">
      <h2><?= $editFaq ? 'Edit FAQ #' . e($editFaq['id']) : 'Add New FAQ' ?></h2>
      <form method="post" action="kb_manage.php">
        <input type="hidden" name="csrf_token" value="<?= e($token) ?>" />
        <input type="hidden" name="action" value="<?= $editFaq ? 'edit' : 'add' ?>" />
        <?php if ($editFaq): ?>
          <input type="hidden" name="id" value="<?= e($editFaq['id']) ?>" />
        <?php endif; ?>

        <div>
          <label for="faq-question">Question</label>
          <input
            id="faq-question"
            name="question"
            type="text"
            minlength="5"
            maxlength="255"
            required
            value="<?= e($editFaq['question'] ?? '') ?>"
          />
        </div>

        <div>
          <label for="faq-category">Category</label>
          <input
            id="faq-category"
            name="category"
            type="text"
            maxlength="80"
            value="<?= e($editFaq['category'] ?? 'General') ?>"
          />
        </div>

        <div>
          <label for="faq-answer">Answer</label>
          <textarea
            id="faq-answer"
            name="answer"
            rows="4"
            minlength="5"
            maxlength="5000"
            required
          ><?= e($editFaq['answer'] ?? '') ?></textarea>
        </div>

        <button type="submit"><?= $editFaq ? 'Update FAQ' : 'Add FAQ' ?></button>
        <?php if ($editFaq): ?>
          <a href="kb_manage.php">Cancel Edit</a>
        <?php endif; ?>
      </form>
    </section>

    <section aria-label="FAQ list">
      <h2>Existing FAQs (<?= e($total) ?>)</h2>

      <form method="get" action="kb_manage.php">
        <label for="kb-category-filter">Category</label>
        <select id="kb-category-filter" name="category">
          <option value="">All Categories</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>

        <label for="kb-search">Search</label>
        <input id="kb-search" name="q" type="search" value="<?= e($search) ?>" placeholder="Search question or answer" />

        <button type="submit">Filter</button>
      </form>

      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Category</th>
            <th>Question</th>
            <th>Answer</th>
            <th>Updated (UTC)</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if ($faqs === []): ?>
            <tr>
              <td colspan="6">No FAQs found.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($faqs as $faq): ?>
              <tr>
                <td>#<?= e($faq['id']) ?></td>
                <td><?= e($faq['category']) ?></td>
                <td><?= e($faq['question']) ?></td>
                <td><?= e($faq['answer']) ?></td>
                <td><?= e($faq['updated_at']) ?></td>
                <td>
                  <a href="?edit=<?= e($faq['id']) ?>">Edit</a>
                  <a href="?confirm_delete=<?= e($faq['id']) ?>">Delete</a>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>

      <nav aria-label="Pagination">
        <?php if ($page > 1): ?>
          <a href="?category=<?= e(urlencode($categoryFilter)) ?>&q=<?= e(urlencode($search)) ?>&page=<?= e($page - 1) ?>">Previous</a>
        <?php endif; ?>
        <span>Page <?= e($page) ?> of <?= e($totalPages) ?></span>
        <?php if ($page < $totalPages): ?>
          <a href="?category=<?= e(urlencode($categoryFilter)) ?>&q=<?= e(urlencode($search)) ?>&page=<?= e($page + 1) ?>">Next</a>
        <?php endif; ?>
      </nav>
    </section>
  </main>
</body>
</html>
