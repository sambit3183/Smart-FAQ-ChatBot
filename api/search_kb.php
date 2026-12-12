<?php

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

require_once __DIR__ . '/../includes/helpers.php';

/**
 * Search the FAQ knowledge base using MySQL/MariaDB FULLTEXT search first,
 * falling back to tokenized keyword LIKE matching if FULLTEXT returns no rows.
 *
 * Note: MariaDB and MySQL calculate FULLTEXT NATURAL LANGUAGE MODE relevance
 * scores differently (especially on small tables). Tune KB_MIN_SCORE in
 * includes/config.php to match your database engine and dataset size.
 *
 * @return array<int, array{id: int, question: string, answer: string, category: string, score: float}>
 */
function search_faqs(PDO $pdo, string $query, int $limit): array
{
    $cleanQuery = clean_text($query, MAX_MESSAGE_LEN);
    if ($cleanQuery === '' || $limit <= 0) {
        return [];
    }

    // Step 1: FULLTEXT natural-language search
    $ftSql = '
        SELECT
            `id`,
            `question`,
            `answer`,
            `category`,
            MATCH (`question`, `answer`) AGAINST (? IN NATURAL LANGUAGE MODE) AS `score`
        FROM `faqs`
        WHERE MATCH (`question`, `answer`) AGAINST (? IN NATURAL LANGUAGE MODE) >= ?
        ORDER BY `score` DESC, `id` ASC
        LIMIT ?
    ';

    $stmt = $pdo->prepare($ftSql);
    $stmt->bindValue(1, $cleanQuery, PDO::PARAM_STR);
    $stmt->bindValue(2, $cleanQuery, PDO::PARAM_STR);
    $stmt->bindValue(3, (string) KB_MIN_SCORE, PDO::PARAM_STR);
    $stmt->bindValue(4, $limit, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll();
    if ($rows !== []) {
        return array_map(static function (array $row): array {
            return [
                'id'       => (int) $row['id'],
                'question' => (string) $row['question'],
                'answer'   => (string) $row['answer'],
                'category' => (string) $row['category'],
                'score'    => round((float) $row['score'], 4),
            ];
        }, $rows);
    }

    // Step 2: Tokenized LIKE fallback when FULLTEXT returns nothing
    $stopWords = [
        'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'can', 'had',
        'her', 'was', 'one', 'our', 'out', 'has', 'his', 'how', 'its', 'may',
        'new', 'now', 'old', 'see', 'two', 'way', 'who', 'did', 'get', 'let',
        'put', 'say', 'she', 'too', 'use', 'with', 'this', 'that', 'from',
        'they', 'have', 'been', 'what', 'when', 'where', 'which', 'will',
        'would', 'could', 'should', 'there', 'their', 'about', 'does', 'into',
        'more', 'some', 'than', 'them', 'then', 'very', 'your', 'just', 'like',
        'want', 'need', 'help', 'please', 'tell', 'know', 'much', 'many',
    ];

    $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($cleanQuery, 'UTF-8')) ?: [];
    $words = [];
    foreach ($tokens as $token) {
        if (mb_strlen($token, 'UTF-8') >= 3 && !in_array($token, $stopWords, true)) {
            $words[$token] = true;
        }
    }
    $words = array_keys($words);
    $totalWords = count($words);

    if ($totalWords === 0) {
        return [];
    }

    // Cap token fan-out to keep query bounded
    if ($totalWords > 10) {
        $words = array_slice($words, 0, 10);
        $totalWords = 10;
    }

    $clauses = [];
    $params = [];
    foreach ($words as $word) {
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word);
        $pattern = '%' . $escaped . '%';
        $clauses[] = "(`question` LIKE ? ESCAPE '\\\\' OR `answer` LIKE ? ESCAPE '\\\\')";
        $params[] = $pattern;
        $params[] = $pattern;
    }

    $likeSql = '
        SELECT `id`, `question`, `answer`, `category`
        FROM `faqs`
        WHERE ' . implode(' OR ', $clauses) . '
        ORDER BY `id` ASC
    ';

    $likeStmt = $pdo->prepare($likeSql);
    $likeStmt->execute($params);
    $candidates = $likeStmt->fetchAll();

    $minMatches = $totalWords === 1 ? 1 : 2;
    $scored = [];

    foreach ($candidates as $row) {
        $haystack = mb_strtolower($row['question'] . ' ' . $row['answer'], 'UTF-8');
        $matched = 0;
        foreach ($words as $word) {
            if (mb_strpos($haystack, $word, 0, 'UTF-8') !== false) {
                $matched++;
            }
        }

        if ($matched >= $minMatches) {
            $scored[] = [
                'id'       => (int) $row['id'],
                'question' => (string) $row['question'],
                'answer'   => (string) $row['answer'],
                'category' => (string) $row['category'],
                'score'    => round($matched / $totalWords, 4),
            ];
        }
    }

    usort($scored, static function (array $a, array $b): int {
        if ($a['score'] === $b['score']) {
            return $a['id'] <=> $b['id'];
        }
        return $b['score'] <=> $a['score'];
    });

    return array_slice($scored, 0, $limit);
}

// Direct endpoint execution (skipped when included by chat.php)
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        cors_headers();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            json_error('METHOD_NOT_ALLOWED', 'Only GET requests are allowed.', 405);
        }

        if (!rate_limit('kb:' . client_ip(), 60, 60)) {
            json_error('RATE_LIMITED', 'Too many search requests. Please try again shortly.', 429);
        }

        $query = clean_text($_GET['q'] ?? '', MAX_MESSAGE_LEN);
        if ($query === '') {
            json_error('BAD_REQUEST', 'Query parameter q is required.', 400);
        }

        $results = search_faqs(get_pdo(), $query, KB_MAX_RESULTS);
        json_response(['results' => $results]);
    } catch (Throwable $e) {
        error_log('search_kb error: ' . $e->getMessage());
        json_error('SERVER_ERROR', 'Something went wrong', 500);
    }
}
