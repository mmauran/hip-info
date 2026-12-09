<?php
declare(strict_types=1);

namespace Hip\Admin;

use PDO;

/**
 * Who did what, in the admin panel. Records the action and a short non-identifying detail (filters, ids, content type),
 * never health values, names or PINs.
 */
final class Audit
{
    public function __construct(private PDO $db) {}

    public function record(?int $staffId, string $action, string $detail = ''): void
    {
        $this->db->prepare('INSERT INTO audit_log (user_id, action, detail, created_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$staffId, mb_substr($action, 0, 64), mb_substr($detail, 0, 500)]);
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 200): array
    {
        return $this->db->query('SELECT a.id, a.action, a.detail, a.created_at, u.name AS staff_name, u.email AS staff_email
            FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT ' . $limit)->fetchAll();
    }
}
