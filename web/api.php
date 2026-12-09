<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib.php';

$user = current_user();
if ($user === null) {
    json_response(['error' => 'Session expirée. Reconnectez-vous.'], 401);
}

try {
    $db = app_db();
    $userId = (int) $user['id'];
    mark_user_active($db, $userId);
} catch (Throwable $error) {
    error_log('Olive Keys API database error: ' . $error->getMessage());
    json_response(['error' => 'Connexion à la base indisponible. Réessayez plus tard.'], 503);
}
$action = (string) ($_GET['action'] ?? '');

if ($action === 'messages' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $conversation = parse_conversation((string) ($_GET['conversation'] ?? ''));
        assert_conversation_access($db, $conversation, $userId);
    } catch (InvalidArgumentException $error) {
        json_response(['error' => $error->getMessage()], 400);
    }

    $after = filter_var($_GET['after'] ?? '0', FILTER_VALIDATE_INT);
    if ($after === false || $after < 0) {
        json_response(['error' => 'Identifiant de message invalide.'], 400);
    }

    if ($conversation['type'] === 'user') {
        $order = $after === 0 ? 'DESC' : 'ASC';
        $sql = 'SELECT m.id, m.sender_id, u.username AS sender, m.body, '
            . 'm.attachment_name, m.created_at FROM messages m '
            . 'JOIN users u ON u.id = m.sender_id '
            . 'WHERE m.group_id IS NULL AND '
            . '((m.sender_id = :self_sender AND m.recipient_id = :peer_recipient) '
            . 'OR (m.sender_id = :peer_sender AND m.recipient_id = :self_recipient)) '
            . 'AND m.id > :after ORDER BY m.id ' . $order . ' LIMIT 100';
        $params = [
            'self_sender' => $userId,
            'peer_recipient' => $conversation['id'],
            'peer_sender' => $conversation['id'],
            'self_recipient' => $userId,
            'after' => $after,
        ];
    } else {
        $order = $after === 0 ? 'DESC' : 'ASC';
        $sql = 'SELECT m.id, m.sender_id, u.username AS sender, m.body, '
            . 'm.attachment_name, m.created_at FROM messages m '
            . 'JOIN users u ON u.id = m.sender_id '
            . 'WHERE m.group_id = :group_id AND m.id > :after '
            . 'ORDER BY m.id ' . $order . ' LIMIT 100';
        $params = ['group_id' => $conversation['id'], 'after' => $after];
    }

    $query = $db->prepare($sql);
    $query->execute($params);
    $messages = $query->fetchAll();
    if ($after === 0) {
        $messages = array_reverse($messages);
    }
    json_response(['messages' => $messages]);
}

if ($action === 'updates' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $after = filter_var($_GET['after'] ?? '0', FILTER_VALIDATE_INT);
    if ($after === false || $after < 0) {
        json_response(['error' => 'Identifiant de message invalide.'], 400);
    }

    $query = $db->prepare(
        'SELECT m.id, m.sender_id, u.username AS sender, m.body, m.attachment_name, '
        . 'm.created_at, m.group_id, m.sender_id AS direct_sender_id '
        . 'FROM messages m JOIN users u ON u.id = m.sender_id '
        . 'WHERE m.id > :after AND m.sender_id <> :self_sender '
        . 'AND (m.recipient_id = :self_recipient OR m.group_id IN '
        . '(SELECT gm.group_id FROM group_members gm WHERE gm.user_id = :self_member)) '
        . 'ORDER BY m.id ASC LIMIT 100'
    );
    $query->execute([
        'after' => $after,
        'self_sender' => $userId,
        'self_recipient' => $userId,
        'self_member' => $userId,
    ]);

    $updates = [];
    foreach ($query->fetchAll() as $message) {
        $message['conversation'] = $message['group_id'] !== null
            ? 'group-' . $message['group_id']
            : 'user-' . $message['direct_sender_id'];
        $updates[] = $message;
    }
    json_response(['updates' => $updates]);
}

if ($action === 'send') {
    require_post();
    verify_csrf($_POST['csrf_token'] ?? null);
    try {
        $conversation = parse_conversation((string) ($_POST['conversation'] ?? ''));
        assert_conversation_access($db, $conversation, $userId);
    } catch (InvalidArgumentException $error) {
        json_response(['error' => $error->getMessage()], 400);
    }

    $body = trim((string) ($_POST['body'] ?? ''));
    if (mb_strlen($body, 'UTF-8') > 4000) {
        json_response(['error' => 'Le message dépasse 4 000 caractères.'], 400);
    }

    $attachmentName = null;
    $attachmentPath = null;
    $attachmentSize = null;
    if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] !== UPLOAD_ERR_NO_FILE) {
        $upload = $_FILES['attachment'];
        if ($upload['error'] !== UPLOAD_ERR_OK) {
            json_response(['error' => 'Le téléversement du fichier a échoué.'], 400);
        }
        if ($upload['size'] > 25 * 1024 * 1024) {
            json_response(['error' => 'La taille maximale d’un fichier est de 25 Mo.'], 400);
        }
        if (!is_uploaded_file($upload['tmp_name'])) {
            json_response(['error' => 'Le fichier reçu est invalide.'], 400);
        }

        $attachmentName = basename((string) $upload['name']);
        $attachmentName = mb_substr($attachmentName, 0, 255, 'UTF-8');
        $attachmentPath = bin2hex(random_bytes(24));
        $attachmentSize = (int) $upload['size'];
        $storage = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'uploads';
        if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
            json_response(['error' => 'Le dossier de stockage des fichiers ne peut pas être créé.'], 500);
        }
        if (!move_uploaded_file($upload['tmp_name'], $storage . DIRECTORY_SEPARATOR . $attachmentPath)) {
            json_response(['error' => 'Le fichier reçu ne peut pas être enregistré.'], 500);
        }
    }

    if ($body === '' && $attachmentPath === null) {
        json_response(['error' => 'Saisissez un message ou choisissez un fichier.'], 400);
    }

    $query = $db->prepare(
        'INSERT INTO messages '
        . '(sender_id, recipient_id, group_id, body, attachment_name, attachment_path, attachment_size) '
        . 'VALUES (:sender, :recipient, :group_id, :body, :attachment_name, :attachment_path, :attachment_size)'
    );
    try {
        $query->execute([
            'sender' => $userId,
            'recipient' => $conversation['type'] === 'user' ? $conversation['id'] : null,
            'group_id' => $conversation['type'] === 'group' ? $conversation['id'] : null,
            'body' => $body,
            'attachment_name' => $attachmentName,
            'attachment_path' => $attachmentPath,
            'attachment_size' => $attachmentSize,
        ]);
    } catch (Throwable $error) {
        if ($attachmentPath !== null) {
            $storedFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage'
                . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $attachmentPath;
            if (is_file($storedFile) && !unlink($storedFile)) {
                error_log('Olive Keys could not remove an orphaned uploaded file.');
            }
        }
        error_log('Olive Keys message insert error: ' . $error->getMessage());
        json_response(['error' => 'Le message n’a pas pu être enregistré.'], 500);
    }

    json_response(['status' => 'ok', 'id' => (int) $db->lastInsertId()], 201);
}

json_response(['error' => 'Action inconnue.'], 404);
