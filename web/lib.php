<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function current_user(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user'])
        ? $_SESSION['user']
        : null;
}

function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        header('Location: index.php');
        exit;
    }

    return $user;
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf($token): void
{
    if (
        !is_string($token)
        || !isset($_SESSION['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        http_response_code(400);
        exit('Jeton de sécurité invalide. Rechargez la page et réessayez.');
    }
}

function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit('Méthode non autorisée.');
    }
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
    exit;
}

function require_group_member(PDO $db, int $groupId, int $userId): void
{
    $query = $db->prepare(
        'SELECT 1 FROM group_members WHERE group_id = :group_id AND user_id = :user_id'
    );
    $query->execute(['group_id' => $groupId, 'user_id' => $userId]);
    if ($query->fetchColumn() === false) {
        http_response_code(403);
        exit('Vous ne faites pas partie de ce groupe.');
    }
}

function parse_conversation(string $key): array
{
    if (preg_match('/^user-([1-9][0-9]*)$/', $key, $matches)) {
        return ['type' => 'user', 'id' => (int) $matches[1]];
    }
    if (preg_match('/^group-([1-9][0-9]*)$/', $key, $matches)) {
        return ['type' => 'group', 'id' => (int) $matches[1]];
    }

    throw new InvalidArgumentException('Conversation invalide.');
}

function assert_conversation_access(PDO $db, array $conversation, int $userId): void
{
    if ($conversation['type'] === 'group') {
        require_group_member($db, $conversation['id'], $userId);
        return;
    }

    if ($conversation['id'] === $userId) {
        http_response_code(400);
        exit('Vous ne pouvez pas vous envoyer un message.');
    }

    $query = $db->prepare('SELECT 1 FROM users WHERE id = :id');
    $query->execute(['id' => $conversation['id']]);
    if ($query->fetchColumn() === false) {
        http_response_code(404);
        exit('Utilisateur introuvable.');
    }
}

function mark_user_active(PDO $db, int $userId): void
{
    $cutoff = app_db_driver() === 'sqlite'
        ? "datetime('now', '-30 seconds')"
        : 'CURRENT_TIMESTAMP - INTERVAL 30 SECOND';
    $query = $db->prepare(
        'UPDATE users SET last_seen_at = CURRENT_TIMESTAMP WHERE id = :id '
        . "AND (last_seen_at IS NULL OR last_seen_at < {$cutoff})"
    );
    $query->execute(['id' => $userId]);
}
