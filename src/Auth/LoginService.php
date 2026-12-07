<?php
declare(strict_types=1);

namespace Hip\Auth;

use PDO;

/** Credential check with lockout, shared by the mobile API (username + PIN) and the admin panel (email + password). */
final class LoginService
{
    public const MAX_ATTEMPTS = 5;
    public const LOCK_MINUTES = 15;

    public function __construct(private PDO $db) {}

    /**
     * @param 'username'|'email' $column
     * @param list<string>|null $roles only these roles may log in this way (null = any)
     * @return array{user:?array,status:int} status 200, 401 (same for unknown user / wrong secret / inactive / wrong role) or 423 (locked)
     */
    public function attempt(string $column, string $identifier, string $secret, ?array $roles = null): array
    {
        $st = $this->db->prepare("SELECT * FROM users WHERE $column = ?"); // $column is one of two internal constants
        $st->execute([$identifier]);
        $user = $st->fetch() ?: null;

        if ($user && $user['locked_until'] !== null && strtotime($user['locked_until'] . ' UTC') > time()) {
            return ['user' => null, 'status' => 423];
        }

        // Verify even when the user is unknown so response time does not reveal which accounts exist.
        $hash = $user['password'] ?? password_hash('dummy', PASSWORD_ARGON2ID);
        $ok = password_verify($secret, $hash) && $user && (int) $user['is_active'] === 1
            && ($roles === null || in_array($user['role'], $roles, true));

        if (!$ok) {
            if ($user) {
                $failed = (int) $user['failed_logins'] + 1;
                $lock = $failed >= self::MAX_ATTEMPTS ? gmdate('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null;
                $this->db->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
                    ->execute([$lock ? 0 : $failed, $lock, $user['id']]);
            }

            return ['user' => null, 'status' => 401];
        }

        $this->db->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$user['id']]);

        return ['user' => $user, 'status' => 200];
    }
}
