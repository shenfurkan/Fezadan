<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Synchronizes PHP /yonetim admin profile, password, role, and logout events directly
 * into the Node ecosystem's shared auth.sqlite via pdo_sqlite (zero process-spawn overhead).
 * Safely no-ops when AUTH_DB_PATH is not configured or the file does not exist (e.g. public mirror).
 */
class AdminEcosystemSync
{
    private static function openAuthSqlite(): ?\PDO
    {
        if (!extension_loaded('pdo_sqlite')) {
            return null;
        }
        $dbPath = trim(env_value('AUTH_DB_PATH', ''));
        if ($dbPath === '' || !is_file($dbPath) || !is_writable($dbPath)) {
            return null;
        }
        try {
            $sqlite = new \PDO('sqlite:' . $dbPath, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $sqlite->exec('PRAGMA busy_timeout = 5000');
            $sqlite->exec('PRAGMA foreign_keys = ON');
            return $sqlite;
        } catch (\Throwable $e) {
            error_log('AdminEcosystemSync open failed: ' . $e->getMessage());
            return null;
        }
    }

    public static function syncAdmin(
        int $adminId,
        string $username,
        ?string $email,
        string $credFp,
        bool $revokeSessions = false
    ): void {
        if ($adminId <= 0) {
            return;
        }
        $sqlite = self::openAuthSqlite();
        if ($sqlite === null) {
            return;
        }
        try {
            $sqlite->beginTransaction();
            $stmt = $sqlite->prepare('SELECT id FROM users WHERE admin_id = ? LIMIT 1');
            $stmt->execute([$adminId]);
            $userId = $stmt->fetchColumn();
            if (!is_string($userId) || $userId === '') {
                $sqlite->rollBack();
                return;
            }

            $normalizedUser = strtolower(trim($username));
            $normalizedEmail = $email !== null ? strtolower(trim($email)) : null;

            if ($normalizedEmail !== null && $normalizedEmail !== '') {
                $sqlite->prepare(
                    'UPDATE users SET username = ?, email = ?, admin_credential_hash = ? WHERE id = ?'
                )->execute([$normalizedUser, $normalizedEmail, strtolower($credFp), $userId]);
            } else {
                $sqlite->prepare(
                    'UPDATE users SET username = ?, admin_credential_hash = ? WHERE id = ?'
                )->execute([$normalizedUser, strtolower($credFp), $userId]);
            }

            if ($revokeSessions) {
                $sqlite->prepare('DELETE FROM app_browser_sessions WHERE user_id = ?')->execute([$userId]);
            }

            $sqlite->commit();
        } catch (\Throwable $e) {
            if ($sqlite->inTransaction()) {
                $sqlite->rollBack();
            }
            error_log('AdminEcosystemSync::syncAdmin failed: ' . $e->getMessage());
        }
    }

    public static function revokeEcosystemSessions(int $adminId): void
    {
        if ($adminId <= 0) {
            return;
        }
        $sqlite = self::openAuthSqlite();
        if ($sqlite === null) {
            return;
        }
        try {
            $sqlite->prepare(
                'DELETE FROM app_browser_sessions WHERE user_id IN (SELECT id FROM users WHERE admin_id = ?)'
            )->execute([$adminId]);
        } catch (\Throwable $e) {
            error_log('AdminEcosystemSync::revokeEcosystemSessions failed: ' . $e->getMessage());
        }
    }

    public static function disableAdmin(int $adminId): void
    {
        if ($adminId <= 0) {
            return;
        }
        $sqlite = self::openAuthSqlite();
        if ($sqlite === null) {
            return;
        }
        try {
            $sqlite->beginTransaction();
            $stmt = $sqlite->prepare('SELECT id FROM users WHERE admin_id = ? LIMIT 1');
            $stmt->execute([$adminId]);
            $userId = $stmt->fetchColumn();
            if (!is_string($userId) || $userId === '') {
                $sqlite->rollBack();
                return;
            }
            $nowMs = (int)round(microtime(true) * 1000);
            $sqlite->prepare("UPDATE users SET status = 'disabled' WHERE id = ?")->execute([$userId]);
            $sqlite->prepare('DELETE FROM app_browser_sessions WHERE user_id = ?')->execute([$userId]);
            $sqlite->prepare('UPDATE app_passwords SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL')
                ->execute([$nowMs, $userId]);
            $sqlite->commit();
        } catch (\Throwable $e) {
            if ($sqlite->inTransaction()) {
                $sqlite->rollBack();
            }
            error_log('AdminEcosystemSync::disableAdmin failed: ' . $e->getMessage());
        }
    }
}
