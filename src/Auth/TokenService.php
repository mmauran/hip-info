<?php
declare(strict_types=1);

namespace Hip\Auth;

use PDO;

/**
 * Bearer tokens in Sanctum's "id|secret" shape, so the Android client does not change.
 * The secret is 40 random hex chars, shown once; only its SHA-256 is stored.
 */
final class TokenService
{
    public function __construct(private PDO $db) {}

    public function issue(int $userId): string
    {
        $secret = bin2hex(random_bytes(20));
        $this->db->prepare('INSERT INTO api_tokens (user_id, token_hash) VALUES (?, ?)')
            ->execute([$userId, hash('sha256', $secret)]);

        return $this->db->lastInsertId() . '|' . $secret;
    }

    /**
     * @return array{id:int,user_id:int,name:string,username:?string,role:string}|null
     * Null for a malformed, unknown or revoked token, or an inactive account (so deactivation is immediate).
     */
    public function authenticate(string $bearer): ?array
    {
        if (!preg_match('/^(\d+)\|([0-9a-f]{40})$/', $bearer, $m)) {
            return null;
        }
        $st = $this->db->prepare(
            'SELECT t.id, t.token_hash, u.id AS user_id, u.name, u.username, u.role
               FROM api_tokens t JOIN users u ON u.id = t.user_id
              WHERE t.id = ? AND u.is_active = 1'
        );
        $st->execute([(int) $m[1]]);
        $row = $st->fetch();
        // hash_equals: constant-time compare
        if (!$row || !hash_equals($row['token_hash'], hash('sha256', $m[2]))) {
            return null;
        }
        $this->db->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?')->execute([$row['id']]);

        return [
            'id' => (int) $row['id'], 'user_id' => (int) $row['user_id'], 'name' => $row['name'],
            'username' => $row['username'], 'role' => $row['role'],
        ];
    }

    public function revoke(int $tokenId): void
    {
        $this->db->prepare('DELETE FROM api_tokens WHERE id = ?')->execute([$tokenId]);
    }

    public function revokeAllFor(int $userId): void
    {
        $this->db->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([$userId]);
    }
}
