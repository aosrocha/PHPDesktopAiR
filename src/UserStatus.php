<?php
declare(strict_types=1);

final class UserStatus
{
    public static function init(PDO $db): void
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS user_status (
                    user_id INTEGER PRIMARY KEY, deleted_at TEXT NULL,
                    session_version INTEGER NOT NULL DEFAULT 0
                )'
            );
        }
    }

    public static function deleted(PDO $db, int $userId): bool
    {
        $st = $db->prepare('SELECT user_id FROM user_status WHERE user_id = ? AND deleted_at IS NOT NULL');
        $st->execute([$userId]);
        return $st->fetchColumn() !== false;
    }

    public static function deletedIds(PDO $db): array
    {
        $ids = $db->query('SELECT user_id FROM user_status WHERE deleted_at IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
        return array_fill_keys($ids, true);
    }

    public static function setDeleted(PDO $db, int $id, bool $deleted): void
    {
        $find = $db->prepare('SELECT deleted_at FROM user_status WHERE user_id = ?');
        $find->execute([$id]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        $timestamp = $deleted ? gmdate('Y-m-d H:i:s') : null;
        if ($row === false) {
            if ($deleted) {
                $db->prepare('INSERT INTO user_status (user_id, deleted_at, session_version) VALUES (?, ?, 1)')
                    ->execute([$id, $timestamp]);
            }
        } elseif (($row['deleted_at'] !== null) !== $deleted) {
            $db->prepare('UPDATE user_status SET deleted_at = ?, session_version = session_version + 1 WHERE user_id = ?')
                ->execute([$timestamp, $id]);
        }
    }
}
