<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

start_admin_session();

// Handle logout
if (isset($_GET['logout']) && $_GET['logout'] === '1') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool) $params['secure'],
            (bool) $params['httponly']
        );
    }
    session_destroy();
    header('Location: login.php');
    exit;
}

// Redirect already-logged-in agents
if (!empty($_SESSION['agent_id'])) {
    header('Location: tickets.php');
    exit;
}

$error = '';
$emailValue = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verify_csrf()) {
        http_response_code(403);
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $email = clean_text($_POST['email'] ?? '', 190);
        $password = (string) ($_POST['password'] ?? '');
        $emailValue = $email;

        $ip = client_ip();
        $failBucket = substr('login_fail:' . $ip, 0, 120);

        try {
            $pdo = get_pdo();

            // Check failure throttle: 5 failures per 15 minutes (900 seconds) per IP
            $throttleStmt = $pdo->prepare('
                SELECT `hits`, TIMESTAMPDIFF(SECOND, `window_start`, UTC_TIMESTAMP()) AS `elapsed`
                FROM `rate_limits`
                WHERE `bucket` = ?
            ');
            $throttleStmt->execute([$failBucket]);
            $throttleRow = $throttleStmt->fetch();

            $isThrottled = $throttleRow
                && (int) $throttleRow['elapsed'] < 900
                && (int) $throttleRow['hits'] >= 5;

            if ($isThrottled) {
                http_response_code(429);
                $error = 'Too many failed login attempts. Please try again in 15 minutes.';
            } elseif (!valid_email($email) || $password === '') {
                rate_limit($failBucket, 5, 900);
                http_response_code(401);
                $error = 'Invalid email or password.';
            } else {
                $stmt = $pdo->prepare('
                    SELECT `id`, `name`, `email`, `password_hash`
                    FROM `agents`
                    WHERE `email` = ?
                    LIMIT 1
                ');
                $stmt->execute([$email]);
                $agent = $stmt->fetch();

                if ($agent && password_verify($password, (string) $agent['password_hash'])) {
                    session_regenerate_id(true);
                    $_SESSION['agent_id'] = (int) $agent['id'];
                    $_SESSION['agent_name'] = (string) $agent['name'];
                    $_SESSION['agent_email'] = (string) $agent['email'];
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    header('Location: tickets.php');
                    exit;
                }

                rate_limit($failBucket, 5, 900);
                http_response_code(401);
                $error = 'Invalid email or password.';
            }
        } catch (Throwable $e) {
            error_log('Admin login error: ' . $e->getMessage());
            http_response_code(500);
            $error = 'Unable to sign in right now. Please try again.';
        }
    }
}

$token = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Agent Login — SmartFAQ Admin</title>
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
      display: grid;
      min-height: 100vh;
      margin: 0;
      padding: 24px;
      place-items: center;
      background:
        radial-gradient(ellipse at 12% 10%, rgba(255, 255, 255, 0.8), transparent 38%),
        #FFE7EA;
    }

    main {
      width: min(100%, 420px);
      padding: 36px;
      border: 1px solid #F4D9B6;
      border-radius: 20px;
      background: #FFFFFF;
      box-shadow: 0 20px 60px rgba(31, 51, 71, 0.12);
    }

    h1 {
      margin: 0 0 8px;
      font-size: clamp(1.6rem, 5vw, 2rem);
      line-height: 1.2;
    }

    form {
      margin-top: 28px;
    }

    form > div {
      margin-bottom: 18px;
    }

    label {
      display: block;
      margin-bottom: 7px;
      font-size: 0.9rem;
      font-weight: 600;
    }

    input[type="email"],
    input[type="password"] {
      width: 100%;
      min-height: 46px;
      padding: 10px 12px;
      border: 1px solid #D3DCE4;
      border-radius: 10px;
      background: #FFFFFF;
      color: #1F3347;
      font: inherit;
      transition: border-color 160ms ease, box-shadow 160ms ease;
    }

    input[type="email"]:focus,
    input[type="password"]:focus {
      border-color: #5BAFF9;
      outline: none;
      box-shadow: 0 0 0 3px rgba(91, 175, 249, 0.22);
    }

    button {
      width: 100%;
      min-height: 46px;
      margin-top: 4px;
      border: 1px solid #4898DF;
      border-radius: 10px;
      background: #5BAFF9;
      color: #1F3347;
      font: inherit;
      font-weight: 700;
      cursor: pointer;
      transition: background-color 160ms ease, transform 160ms ease;
    }

    button:hover {
      background: #78BEFA;
    }

    button:active {
      transform: scale(0.99);
    }

    [role="alert"] {
      margin: 20px 0 0;
      padding: 12px 14px;
      border: 1px solid #E8A6A6;
      border-radius: 10px;
      background: #FFF1F1;
      color: #8A2929;
      font-size: 0.9rem;
    }

    @media (max-width: 480px) {
      main {
        padding: 28px 22px;
      }
    }
  </style>
</head>
<body>
  <main>
    <h1>Support Agent Login</h1>

    <?php if ($error !== ''): ?>
      <p role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="login.php">
      <input type="hidden" name="csrf_token" value="<?= e($token) ?>" />

      <div>
        <label for="email">Email</label>
        <input id="email" name="email" type="email" required autocomplete="email" value="<?= e($emailValue) ?>" />
      </div>

      <div>
        <label for="password">Password</label>
        <input id="password" name="password" type="password" required autocomplete="current-password" />
      </div>

      <button type="submit">Sign in</button>
    </form>
  </main>
</body>
</html>
