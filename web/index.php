<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib.php';

function redirect_to(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function valid_username(string $username): bool
{
    return preg_match('/^[\p{L}\p{N}_. -]{1,80}$/u', $username) === 1;
}

function store_report_upload(array $upload): array
{
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Le téléversement du rapport a échoué.');
    }
    if (($upload['size'] ?? 0) > 25 * 1024 * 1024) {
        throw new RuntimeException('La taille maximale d’un rapport est de 25 Mo.');
    }
    if (!is_uploaded_file($upload['tmp_name'])) {
        throw new RuntimeException('Le fichier reçu est invalide.');
    }

    $originalName = basename((string) $upload['name']);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowedMimeTypes = [
        'csv' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'],
        'pdf' => ['application/pdf'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'doc' => ['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office', 'application/octet-stream'],
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
    ];
    if (!isset($allowedMimeTypes[$extension])) {
        throw new RuntimeException('Formats acceptés : CSV, PDF, Excel, Word et images JPG/PNG.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($upload['tmp_name']);
    if (!is_string($mimeType) || !in_array($mimeType, $allowedMimeTypes[$extension], true)) {
        throw new RuntimeException('Le type réel du fichier ne correspond pas à son extension.');
    }

    $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'reports';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Le dossier de stockage des rapports ne peut pas être créé.');
    }
    $storedName = bin2hex(random_bytes(24));
    $path = $directory . DIRECTORY_SEPARATOR . $storedName;
    if (!move_uploaded_file($upload['tmp_name'], $path)) {
        throw new RuntimeException('Le rapport ne peut pas être enregistré.');
    }
    chmod($path, 0600);

    return [
        'name' => mb_substr($originalName, 0, 255, 'UTF-8'),
        'extension' => $extension,
        'mime_type' => $mimeType,
        'size' => (int) $upload['size'],
        'stored_name' => $storedName,
        'path' => $path,
    ];
}

function import_csv_report(PDO $db, int $userId, array $file): int
{
    $handle = fopen($file['path'], 'rb');
    if ($handle === false) {
        throw new RuntimeException('Le fichier CSV enregistré ne peut pas être lu.');
    }

    $sample = fgets($handle);
    if ($sample === false) {
        fclose($handle);
        throw new RuntimeException('Le fichier CSV est vide.');
    }
    $delimiters = [',', ';', "\t"];
    $delimiter = ',';
    $bestColumns = 0;
    foreach ($delimiters as $candidate) {
        $columns = str_getcsv($sample, $candidate, '"', '');
        if (count($columns) > $bestColumns) {
            $bestColumns = count($columns);
            $delimiter = $candidate;
        }
    }
    rewind($handle);
    $headers = fgetcsv($handle, null, $delimiter, '"', '');
    if ($headers === false) {
        fclose($handle);
        throw new RuntimeException('Le fichier ne contient pas d’en-tête lisible.');
    }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
    $headers = array_map(static fn ($header): string => trim((string) $header), $headers);
    if (count($headers) > 200 || count(array_filter($headers, static fn ($value): bool => $value !== '')) === 0) {
        fclose($handle);
        throw new RuntimeException('L’en-tête CSV est vide ou contient trop de colonnes.');
    }
    foreach ($headers as $index => $header) {
        if ($header === '') {
            $headers[$index] = 'Colonne ' . ($index + 1);
        }
    }

    $db->beginTransaction();
    try {
        $reportQuery = $db->prepare(
            'INSERT INTO reports (original_name, imported_by, file_path, file_size, mime_type) '
            . 'VALUES (:name, :user_id, :file_path, :file_size, :mime_type)'
        );
        $reportQuery->execute([
            'name' => $file['name'],
            'user_id' => $userId,
            'file_path' => $file['stored_name'],
            'file_size' => $file['size'],
            'mime_type' => $file['mime_type'],
        ]);
        $reportId = (int) $db->lastInsertId();
        $rowQuery = $db->prepare(
            'INSERT INTO report_rows (report_id, row_number, row_data, search_text) '
            . 'VALUES (:report_id, :row_number, :row_data, :search_text)'
        );

        $rowNumber = 0;
        while (($values = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if ($values === [null] || $values === []) {
                continue;
            }
            $values = array_slice(array_pad($values, count($headers), ''), 0, count($headers));
            $row = [];
            foreach ($headers as $index => $header) {
                $row[$header] = trim((string) ($values[$index] ?? ''));
            }
            if (count(array_filter($row, static fn ($value): bool => $value !== '')) === 0) {
                continue;
            }

            $rowNumber++;
            $rowQuery->execute([
                'report_id' => $reportId,
                'row_number' => $rowNumber,
                'row_data' => json_encode(
                    $row,
                    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
                ),
                'search_text' => mb_substr(implode(' ', $row), 0, 60000, 'UTF-8'),
            ]);
        }
        fclose($handle);
        if ($rowNumber === 0) {
            throw new RuntimeException('Le fichier ne contient aucune ligne de données.');
        }
        $update = $db->prepare('UPDATE reports SET row_count = :count WHERE id = :id');
        $update->execute(['count' => $rowNumber, 'id' => $reportId]);
        $db->commit();
        return $rowNumber;
    } catch (Throwable $error) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function save_document_report(PDO $db, int $userId, array $file): void
{
    $query = $db->prepare(
        'INSERT INTO reports (original_name, imported_by, file_path, file_size, mime_type) '
        . 'VALUES (:name, :user_id, :file_path, :file_size, :mime_type)'
    );
    $query->execute([
        'name' => $file['name'],
        'user_id' => $userId,
        'file_path' => $file['stored_name'],
        'file_size' => $file['size'],
        'mime_type' => $file['mime_type'],
    ]);
}

try {
    $db = app_db();
    $userCount = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();
} catch (Throwable $error) {
    error_log('Olive Keys startup error: ' . $error->getMessage());
    http_response_code(503);
    $title = h(app_env('APP_NAME', 'Olive Keys') ?? 'Olive Keys');
    echo '<!doctype html><html lang="fr"><meta charset="utf-8"><title>' . $title
        . '</title><body style="font:16px Segoe UI, sans-serif;max-width:760px;margin:10vh auto">'
        . '<h1>' . $title . '</h1><h2>Connexion au serveur indisponible</h2>'
        . '<p>Vérifiez la configuration de la base de données dans .env, les droits d’accès et la présence '
        . 'du schéma requis. Le détail technique est enregistré dans le journal PHP du serveur.</p>'
        . '</body></html>';
    exit;
}

$errorMessage = '';
$successMessage = '';
$user = current_user();

if (isset($_GET['report_download'])) {
    $user = require_login();
    $reportId = filter_var($_GET['report_download'], FILTER_VALIDATE_INT);
    if ($reportId === false || $reportId < 1) {
        http_response_code(400);
        exit('Rapport invalide.');
    }
    $download = $db->prepare(
        'SELECT original_name, file_path FROM reports WHERE id = :id AND file_path IS NOT NULL'
    );
    $download->execute(['id' => $reportId]);
    $file = $download->fetch();
    if (!$file || !preg_match('/^[a-f0-9]{48}$/', (string) $file['file_path'])) {
        http_response_code(404);
        exit('Rapport introuvable.');
    }
    $filePath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . 'reports' . DIRECTORY_SEPARATOR . $file['file_path'];
    if (!is_file($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        exit('Rapport introuvable.');
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) filesize($filePath));
    header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode($file['original_name']));
    readfile($filePath);
    exit;
}

if (isset($_GET['download'])) {
    $user = require_login();
    $downloadId = filter_var($_GET['download'], FILTER_VALIDATE_INT);
    if ($downloadId === false || $downloadId < 1) {
        http_response_code(400);
        exit('Fichier invalide.');
    }
    $download = $db->prepare(
        'SELECT m.attachment_name, m.attachment_path FROM messages m '
        . 'WHERE m.id = :message_id AND m.attachment_path IS NOT NULL AND '
        . '(m.sender_id = :sender_user OR m.recipient_id = :recipient_user OR m.group_id IN '
        . '(SELECT gm.group_id FROM group_members gm WHERE gm.user_id = :group_user))'
    );
    $download->execute([
        'message_id' => $downloadId,
        'sender_user' => (int) $user['id'],
        'recipient_user' => (int) $user['id'],
        'group_user' => (int) $user['id'],
    ]);
    $file = $download->fetch();
    if (!$file || !preg_match('/^[a-f0-9]{48}$/', $file['attachment_path'])) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    $filePath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $file['attachment_path'];
    if (!is_file($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) filesize($filePath));
    header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode($file['attachment_name']));
    readfile($filePath);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf($_POST['csrf_token'] ?? null);
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'setup' && $userCount === 0) {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if (!valid_username($username)) {
            $errorMessage = 'Choisissez un identifiant valide (lettres, chiffres, espace, point, tiret ou souligné).';
        } elseif (strlen($password) < 12) {
            $errorMessage = 'Le mot de passe administrateur doit contenir au moins 12 caractères.';
        } else {
            try {
                $db->beginTransaction();
                $lock = app_db_driver() === 'mysql' ? ' FOR UPDATE' : '';
                $setupQuery = $db->query(
                    'SELECT setup_complete FROM app_settings WHERE id = 1' . $lock
                );
                if ((bool) $setupQuery->fetchColumn()) {
                    $db->rollBack();
                    $errorMessage = 'Le compte administrateur initial a déjà été créé.';
                } else {
                    $insert = $db->prepare(
                        'INSERT INTO users (username, password_hash, role) '
                        . 'VALUES (:username, :password_hash, \'admin\')'
                    );
                    $insert->execute([
                        'username' => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    ]);
                    $newUserId = (int) $db->lastInsertId();
                    $db->exec('UPDATE app_settings SET setup_complete = TRUE WHERE id = 1');
                    $db->commit();
                    session_regenerate_id(true);
                    $_SESSION['user'] = [
                        'id' => $newUserId,
                        'username' => $username,
                        'role' => 'admin',
                    ];
                    redirect_to('index.php');
                }
            } catch (PDOException $error) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log('Olive Keys initial account error: ' . $error->getMessage());
                $errorMessage = 'La création du compte initial a échoué. Vérifiez la base de données.';
            }
        }
    } elseif ($action === 'login' && $userCount > 0) {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $attempts = (int) ($_SESSION['login_attempts'] ?? 0);
        $lastAttempt = (int) ($_SESSION['last_login_attempt'] ?? 0);
        if (time() - $lastAttempt >= 60) {
            $attempts = 0;
        }
        if ($attempts >= 5 && time() - $lastAttempt < 60) {
            $errorMessage = 'Trop de tentatives. Attendez une minute puis réessayez.';
        } else {
            $query = $db->prepare(
                'SELECT id, username, password_hash, role FROM users WHERE username = :username'
            );
            $query->execute(['username' => $username]);
            $account = $query->fetch();
            if ($account && password_verify($password, $account['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'id' => (int) $account['id'],
                    'username' => $account['username'],
                    'role' => $account['role'],
                ];
                unset($_SESSION['login_attempts'], $_SESSION['last_login_attempt']);
                mark_user_active($db, (int) $account['id']);
                redirect_to('index.php');
            }
            $_SESSION['login_attempts'] = $attempts + 1;
            $_SESSION['last_login_attempt'] = time();
            $errorMessage = 'Identifiant ou mot de passe incorrect.';
        }
    } elseif ($action === 'logout') {
        require_login();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], '', $params['secure'], $params['httponly']);
        }
        session_destroy();
        redirect_to('index.php');
    } else {
        $user = require_login();
        $userId = (int) $user['id'];

        if ($action === 'create_user') {
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                exit('Action réservée à l’administrateur.');
            }
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $role = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
            if (!valid_username($username)) {
                $errorMessage = 'Identifiant invalide.';
            } elseif (strlen($password) < 12) {
                $errorMessage = 'Le mot de passe doit contenir au moins 12 caractères.';
            } else {
                try {
                    $insert = $db->prepare(
                        'INSERT INTO users (username, password_hash, role) '
                        . 'VALUES (:username, :password_hash, :role)'
                    );
                    $insert->execute([
                        'username' => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'role' => $role,
                    ]);
                    $successMessage = 'Le compte a été créé.';
                } catch (PDOException $error) {
                    if ($error->getCode() === '23000') {
                        $errorMessage = 'Cet identifiant existe déjà.';
                    } else {
                        error_log('Olive Keys account creation error: ' . $error->getMessage());
                        $errorMessage = 'La création du compte a échoué.';
                    }
                }
            }
        } elseif ($action === 'create_group') {
            $name = trim((string) ($_POST['group_name'] ?? ''));
            $memberIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['members'] ?? [])),
                static fn (int $id): bool => $id > 0 && $id !== $userId
            )));
            if ($name === '' || mb_strlen($name, 'UTF-8') > 60 || count($memberIds) === 0) {
                $errorMessage = 'Saisissez un nom et choisissez au moins un autre membre.';
            } else {
                try {
                    $db->beginTransaction();
                    $create = $db->prepare(
                        'INSERT INTO chat_groups (name, creator_id) VALUES (:name, :creator)'
                    );
                    $create->execute(['name' => $name, 'creator' => $userId]);
                    $groupId = (int) $db->lastInsertId();
                    $addMember = $db->prepare(
                        'INSERT INTO group_members (group_id, user_id) VALUES (:group_id, :user_id)'
                    );
                    $addMember->execute(['group_id' => $groupId, 'user_id' => $userId]);
                    $checkUser = $db->prepare('SELECT id FROM users WHERE id = :id');
                    foreach ($memberIds as $memberId) {
                        $checkUser->execute(['id' => $memberId]);
                        if ($checkUser->fetchColumn() === false) {
                            throw new RuntimeException('Un membre sélectionné n’existe plus.');
                        }
                        $addMember->execute(['group_id' => $groupId, 'user_id' => $memberId]);
                    }
                    $db->commit();
                    $successMessage = 'Le groupe a été créé.';
                } catch (PDOException $error) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $errorMessage = $error->getCode() === '23000'
                        ? 'Un groupe porte déjà ce nom.'
                        : 'La création du groupe a échoué.';
                    error_log('Olive Keys group creation error: ' . $error->getMessage());
                } catch (RuntimeException $error) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $errorMessage = $error->getMessage();
                }
            }
        } elseif ($action === 'upload_report') {
            if ($user['role'] !== 'admin') {
                http_response_code(403);
                exit('Action réservée à l’administrateur.');
            }
            $storedFile = null;
            try {
                $storedFile = store_report_upload($_FILES['report'] ?? []);
                if ($storedFile['extension'] === 'csv') {
                    $rowCount = import_csv_report($db, $userId, $storedFile);
                    $successMessage = "Le rapport CSV a été importé ({$rowCount} lignes).";
                } else {
                    save_document_report($db, $userId, $storedFile);
                    $successMessage = 'Le document a été ajouté aux rapports.';
                }
            } catch (RuntimeException $error) {
                if ($storedFile !== null && is_file($storedFile['path'])) {
                    unlink($storedFile['path']);
                }
                $errorMessage = $error->getMessage();
            } catch (Throwable $error) {
                if ($storedFile !== null && is_file($storedFile['path'])) {
                    unlink($storedFile['path']);
                }
                error_log('Olive Keys report import error: ' . $error->getMessage());
                $errorMessage = 'L’importation a échoué. Vérifiez le fichier et la base de données.';
            }
        } else {
            http_response_code(400);
            exit('Action inconnue.');
        }
        $user = current_user();
    }
}

$user = current_user();
$page = (string) ($_GET['page'] ?? 'chat');
$csrf = csrf_token();
$appName = app_env('APP_NAME', 'Olive Keys') ?? 'Olive Keys';
$isSetup = $userCount === 0;
if ($user === null) {
    ?>
    <!doctype html>
    <html lang="fr">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title><?= h($appName) ?> — Connexion</title>
      <link rel="stylesheet" href="assets/app.css">
    </head>
    <body class="login-page">
      <main class="login-card">
        <p class="eyebrow">Espace de travail</p>
        <h1><?= h($appName) ?></h1>
        <p class="muted"><?= $isSetup ? 'Créez le compte administrateur initial.' : 'Connectez-vous à votre espace.' ?></p>
        <?php if ($errorMessage !== ''): ?><div class="notice error"><?= h($errorMessage) ?></div><?php endif; ?>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="<?= $isSetup ? 'setup' : 'login' ?>">
          <label>Identifiant<input name="username" required maxlength="80" autocomplete="username"></label>
          <label>Mot de passe<input name="password" type="password" required autocomplete="<?= $isSetup ? 'new-password' : 'current-password' ?>"></label>
          <?php if ($isSetup): ?><small>Utilisez au moins 12 caractères. Cet identifiant deviendra administrateur.</small><?php endif; ?>
          <button type="submit"><?= $isSetup ? 'Créer l’administrateur' : 'Se connecter' ?></button>
        </form>
      </main>
    </body>
    </html>
    <?php
    exit;
}

mark_user_active($db, (int) $user['id']);
$userId = (int) $user['id'];
$usersQuery = $db->prepare('SELECT id, username FROM users WHERE id <> :id ORDER BY username');
$usersQuery->execute(['id' => $userId]);
$users = $usersQuery->fetchAll();
$groupsQuery = $db->prepare(
    'SELECT g.id, g.name FROM chat_groups g '
    . 'JOIN group_members gm ON gm.group_id = g.id '
    . 'WHERE gm.user_id = :user_id ORDER BY g.name'
);
$groupsQuery->execute(['user_id' => $userId]);
$groups = $groupsQuery->fetchAll();
$maxMessageId = (int) $db->query('SELECT COALESCE(MAX(id), 0) FROM messages')->fetchColumn();

$reports = [];
$reportFiles = [];
$reportQueryText = trim((string) ($_GET['q'] ?? ''));
if ($page === 'reports') {
    if ($reportQueryText !== '') {
        $reportQuery = $db->prepare(
            'SELECT rr.id, rr.row_data, r.original_name, r.created_at '
            . 'FROM report_rows rr JOIN reports r ON r.id = rr.report_id '
            . 'WHERE rr.search_text LIKE :query ORDER BY rr.id DESC LIMIT 200'
        );
        $reportQuery->execute(['query' => '%' . mb_substr($reportQueryText, 0, 120, 'UTF-8') . '%']);
    } else {
        $reportQuery = $db->query(
            'SELECT rr.id, rr.row_data, r.original_name, r.created_at '
            . 'FROM report_rows rr JOIN reports r ON r.id = rr.report_id '
            . 'ORDER BY rr.id DESC LIMIT 200'
        );
    }
    $reports = $reportQuery->fetchAll();

    $fileQuery = $db->prepare(
        'SELECT id, original_name, file_size, created_at FROM reports '
        . 'WHERE file_path IS NOT NULL AND original_name LIKE :query '
        . 'ORDER BY id DESC LIMIT 200'
    );
    $fileQuery->execute(['query' => '%' . mb_substr($reportQueryText, 0, 120, 'UTF-8') . '%']);
    $reportFiles = $fileQuery->fetchAll();
}

$pageTitle = $page === 'reports' ? 'Rapports' : 'Conversations';
?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= h($csrf) ?>">
  <title><?= h($pageTitle) ?> — <?= h($appName) ?></title>
  <link rel="stylesheet" href="assets/app.css">
  <script defer src="assets/app.js"></script>
</head>
<body data-user-id="<?= $userId ?>" data-max-message-id="<?= $maxMessageId ?>">
  <header class="topbar">
    <a class="brand" href="index.php"><span class="brand-mark">P</span><?= h($appName) ?></a>
    <nav>
      <a class="<?= $page !== 'reports' ? 'active' : '' ?>" href="index.php?page=chat">Messagerie</a>
      <a class="<?= $page === 'reports' ? 'active' : '' ?>" href="index.php?page=reports">Rapports</a>
    </nav>
    <div class="account">
      <span><?= h($user['username']) ?><?= $user['role'] === 'admin' ? ' · Admin' : '' ?></span>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="logout">
        <button class="button secondary small" type="submit">Déconnexion</button>
      </form>
    </div>
  </header>

  <main class="app-shell">
    <?php if ($errorMessage !== ''): ?><div class="notice error"><?= h($errorMessage) ?></div><?php endif; ?>
    <?php if ($successMessage !== ''): ?><div class="notice success"><?= h($successMessage) ?></div><?php endif; ?>

    <?php if ($page === 'reports'): ?>
      <section class="page-heading">
        <div><p class="eyebrow">Dossiers partagés</p><h1>Rapports</h1></div>
        <span class="muted"><?= count($reports) ?> résultat(s), maximum 200 affichés</span>
      </section>
      <section class="card">
        <form class="search-form" method="get">
          <input type="hidden" name="page" value="reports">
          <input name="q" value="<?= h($reportQueryText) ?>" placeholder="Rechercher un châssis ou une valeur…">
          <button class="button" type="submit">Rechercher</button>
        </form>
        <?php if ($user['role'] === 'admin'): ?>
          <form class="upload-form" method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="upload_report">
            <label>Importer un rapport ou document<input type="file" name="report" accept=".csv,.pdf,.xlsx,.xls,.docx,.doc,.png,.jpg,.jpeg" required></label>
            <button class="button secondary" type="submit">Importer</button>
            <small>CSV, PDF, Excel, Word, JPG ou PNG — 25 Mo maximum. Les CSV restent consultables et recherchables; les autres fichiers sont téléchargeables.</small>
          </form>
        <?php endif; ?>
      </section>
      <?php if ($reportFiles !== []): ?>
        <section class="report-grid">
          <?php foreach ($reportFiles as $reportFile): ?>
            <article class="card report-card">
              <div class="report-meta"><strong><?= h($reportFile['original_name']) ?></strong><time><?= h($reportFile['created_at']) ?></time></div>
              <p class="muted"><?= number_format((int) $reportFile['file_size'] / 1024, 1, ',', ' ') ?> Ko</p>
              <a class="button secondary small" href="index.php?report_download=<?= (int) $reportFile['id'] ?>">Télécharger le document</a>
            </article>
          <?php endforeach; ?>
        </section>
      <?php endif; ?>
      <section class="report-grid">
        <?php foreach ($reports as $report): $row = json_decode($report['row_data'], true) ?: []; ?>
          <article class="card report-card">
            <div class="report-meta"><strong><?= h($report['original_name']) ?></strong><time><?= h($report['created_at']) ?></time></div>
            <dl><?php foreach ($row as $key => $value): ?>
              <div><dt><?= h((string) $key) ?></dt><dd><?= h((string) $value) ?></dd></div>
            <?php endforeach; ?></dl>
          </article>
        <?php endforeach; ?>
        <?php if ($reports === []): ?><div class="empty-state card">Aucun rapport trouvé.</div><?php endif; ?>
      </section>
    <?php else: ?>
      <section class="chat-layout">
        <aside class="sidebar card">
          <div class="sidebar-title"><div><p class="eyebrow">Espace de travail</p><h1>Conversations</h1></div></div>
          <label class="search-box"><span>⌕</span><input id="conversation-search" placeholder="Rechercher"></label>
          <div class="list-heading">UTILISATEURS</div>
          <div id="conversation-list" class="conversation-list">
            <?php foreach ($users as $contact): ?>
              <button class="conversation-item" type="button" data-conversation="user-<?= (int) $contact['id'] ?>" data-name="<?= h($contact['username']) ?>">
                <span class="avatar"><?= h(mb_strtoupper(mb_substr($contact['username'], 0, 1, 'UTF-8'), 'UTF-8')) ?></span>
                <span class="conversation-label"><?= h($contact['username']) ?></span><span class="unread-badge" hidden></span>
              </button>
            <?php endforeach; ?>
            <?php if ($users === []): ?><p class="muted small-text">Aucun autre compte. Un administrateur peut en créer.</p><?php endif; ?>
            <?php if ($groups !== []): ?><div class="list-heading group-heading">GROUPES</div><?php endif; ?>
            <?php foreach ($groups as $group): ?>
              <button class="conversation-item" type="button" data-conversation="group-<?= (int) $group['id'] ?>" data-name="<?= h($group['name']) ?>">
                <span class="avatar group-avatar">#</span>
                <span class="conversation-label"><?= h($group['name']) ?></span><span class="unread-badge" hidden></span>
              </button>
            <?php endforeach; ?>
          </div>
          <details class="sidebar-action">
            <summary>＋ Créer un groupe</summary>
            <form method="post" class="stack-form">
              <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="create_group">
              <label>Nom du groupe<input name="group_name" maxlength="60" required></label>
              <label>Membres<select name="members[]" multiple size="4" required>
                <?php foreach ($users as $contact): ?><option value="<?= (int) $contact['id'] ?>"><?= h($contact['username']) ?></option><?php endforeach; ?>
              </select></label>
              <small>Sélectionnez au moins une autre personne. Vous serez ajouté automatiquement.</small>
              <button class="button" type="submit">Créer</button>
            </form>
          </details>
          <?php if ($user['role'] === 'admin'): ?>
            <details class="sidebar-action">
              <summary>＋ Ajouter un utilisateur</summary>
              <form method="post" class="stack-form">
                <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="create_user">
                <label>Identifiant<input name="username" maxlength="80" required></label>
                <label>Mot de passe<input name="password" type="password" minlength="12" required></label>
                <label>Rôle<select name="role"><option value="user">Utilisateur</option><option value="admin">Administrateur</option></select></label>
                <button class="button secondary" type="submit">Créer le compte</button>
              </form>
            </details>
          <?php endif; ?>
        </aside>
        <section class="chat-panel card">
          <header class="chat-header">
            <div><p class="eyebrow">Discussion</p><h2 id="active-conversation">Choisissez une conversation</h2></div>
            <span id="connection-indicator" class="connection-indicator">Connecté</span>
          </header>
          <div id="chat-messages" class="messages">
            <div class="empty-state"><div class="empty-icon">✉</div><strong>Vos conversations apparaîtront ici</strong><span>Choisissez une personne ou un groupe dans la liste.</span></div>
          </div>
          <form id="send-form" class="composer" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
            <label class="file-button" title="Joindre un fichier">＋<input type="file" name="attachment"></label>
            <input id="message-input" name="body" maxlength="4000" placeholder="Écrire un message…" autocomplete="off" disabled>
            <button class="button" type="submit" disabled>Envoyer</button>
          </form>
          <div id="send-error" class="form-error" role="status"></div>
        </section>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>
