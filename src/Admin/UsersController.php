<?php
declare(strict_types=1);

namespace Hip\Admin;

use Hip\Auth\TokenService;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Admin-only user management: app participants (6-digit username + 4-digit PIN) and staff (email + password). */
final class UsersController
{
    private const PER_PAGE = 25;
    private const MIN_PASSWORD = 12;

    public function __construct(private PDO $db, private View $view, private TokenService $tokens, private Audit $audit) {}

    /** @param int|string $target a user id, or a short label such as "participant 123456" */
    private function log(Request $request, string $action, int|string $target): void
    {
        $this->audit->record((int) $request->getAttribute('staff')['id'], $action, is_int($target) ? 'user_id=' . $target : $target);
    }

    public function index(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $role = in_array($q['role'] ?? '', ['admin', 'researcher', 'user'], true) ? $q['role'] : '';
        $status = in_array($q['status'] ?? '', ['active', 'inactive', 'locked'], true) ? $q['status'] : '';
        $search = is_string($q['q'] ?? null) ? trim($q['q']) : '';
        $page = max(1, (int) ($q['page'] ?? 1));

        $where = ['1 = 1'];
        $params = [];
        if ($role) { $where[] = 'role = ?'; $params[] = $role; }
        if ($status === 'active') { $where[] = 'is_active = 1'; }
        if ($status === 'inactive') { $where[] = 'is_active = 0'; }
        if ($status === 'locked') { $where[] = 'locked_until > UTC_TIMESTAMP()'; }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(name LIKE ? OR username LIKE ? OR email LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        $w = implode(' AND ', $where);

        $count = $this->db->prepare("SELECT COUNT(*) FROM users WHERE $w");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $st = $this->db->prepare("SELECT * FROM users WHERE $w ORDER BY id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE));
        $st->execute($params);

        $ctx = [
            'users' => array_map($this->present(...), $st->fetchAll()),
            'filters' => ['role' => $role, 'status' => $status, 'q' => $search],
            'page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE)), 'total' => $total,
        ];
        // htmx filter/typing requests swap only the table; a normal visit gets the full page.
        $tpl = $request->getHeaderLine('HX-Request') === 'true' && $request->getHeaderLine('HX-Boosted') !== 'true' ? 'users/_table.twig' : 'users/index.twig';

        return $this->view->render($request, $tpl, $ctx);
    }

    public function newForm(Request $request, Response $response): Response
    {
        return $this->view->render($request, 'users/new.twig', ['type' => ($request->getQueryParams()['type'] ?? '') === 'staff' ? 'staff' : 'app', 'errors' => [], 'old' => []]);
    }

    public function create(Request $request, Response $response): Response
    {
        $b = (array) $request->getParsedBody();
        $type = ($b['type'] ?? '') === 'staff' ? 'staff' : 'app';
        $name = is_string($b['name'] ?? null) ? trim($b['name']) : '';
        $errors = [];
        if ($name === '' || mb_strlen($name) > 255) {
            $errors['name'] = 'Enter a name (up to 255 characters).';
        }

        if ($type === 'app') {
            if ($errors) {
                return $this->view->render($request, 'users/new.twig', ['type' => $type, 'errors' => $errors, 'old' => ['name' => $name]], 422);
            }
            $username = $this->freeUsername();
            $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            $this->db->prepare("INSERT INTO users (name, username, password, role) VALUES (?, ?, ?, 'user')")
                ->execute([$name, $username, password_hash($pin, PASSWORD_ARGON2ID)]);

            $this->log($request, 'user.create', 'participant ' . $username);

            return $this->view->render($request, 'users/credentials.twig', ['name' => $name, 'username' => $username, 'pin' => $pin, 'what' => 'created']);
        }

        $email = is_string($b['email'] ?? null) ? strtolower(trim($b['email'])) : '';
        $role = in_array($b['role'] ?? '', ['admin', 'researcher'], true) ? $b['role'] : '';
        $password = is_string($b['password'] ?? null) ? $b['password'] : '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors['email'] = 'Enter a valid email address.'; }
        elseif ($this->exists('email', $email)) { $errors['email'] = 'That email is already in use.'; }
        if ($role === '') { $errors['role'] = 'Choose a role.'; }
        if (mb_strlen($password) < self::MIN_PASSWORD) { $errors['password'] = 'Use at least ' . self::MIN_PASSWORD . ' characters.'; }
        if ($errors) {
            return $this->view->render($request, 'users/new.twig', ['type' => $type, 'errors' => $errors, 'old' => ['name' => $name, 'email' => $email, 'role' => $role]], 422);
        }
        $this->db->prepare('INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, ?)')
            ->execute([$name, $email, password_hash($password, PASSWORD_ARGON2ID), $role]);
        $this->log($request, 'user.create', 'staff user_id=' . $this->db->lastInsertId());
        $request->getAttribute('session')->flash('success', "Staff account created for $email.");

        return View::redirect('/admin/users');
    }

    public function editForm(Request $request, Response $response, array $args): Response
    {
        $u = $this->find((int) $args['id']);

        return $u ? $this->view->render($request, 'users/edit.twig', $this->editCtx($request, $u, [])) : $this->notFound($request);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $u = $this->find((int) $args['id']);
        if (!$u) {
            return $this->notFound($request);
        }
        $self = (int) $request->getAttribute('staff')['id'] === (int) $u['id'];
        $b = (array) $request->getParsedBody();
        $name = is_string($b['name'] ?? null) ? trim($b['name']) : '';
        $active = ($b['is_active'] ?? '') === '1';
        $isStaff = $u['role'] !== 'user';
        $role = $isStaff && in_array($b['role'] ?? '', ['admin', 'researcher'], true) ? $b['role'] : $u['role'];
        $password = is_string($b['password'] ?? null) ? $b['password'] : '';

        $errors = [];
        if ($name === '' || mb_strlen($name) > 255) { $errors['name'] = 'Enter a name (up to 255 characters).'; }
        // An administrator cannot lock themselves out or remove their own admin role (so an active admin always remains).
        if ($self && !$active) { $errors['is_active'] = 'You cannot deactivate your own account.'; }
        if ($self && $role !== $u['role']) { $errors['role'] = 'You cannot change your own role.'; }
        if ($isStaff && $password !== '' && mb_strlen($password) < self::MIN_PASSWORD) { $errors['password'] = 'Use at least ' . self::MIN_PASSWORD . ' characters.'; }
        if ($errors) {
            return $this->view->render($request, 'users/edit.twig', $this->editCtx($request, $u, $errors, ['name' => $name]), 422);
        }

        $this->db->prepare('UPDATE users SET name = ?, role = ?, is_active = ? WHERE id = ?')->execute([$name, $role, $active ? 1 : 0, $u['id']]);
        if ($isStaff && $password !== '') {
            $this->db->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_ARGON2ID), $u['id']]);
        }
        if (!$active || ($isStaff && $password !== '')) {
            $this->tokens->revokeAllFor((int) $u['id']);
        }
        $this->log($request, 'user.update', (int) $u['id']);
        $request->getAttribute('session')->flash('success', 'Changes saved.');

        return View::redirect('/admin/users');
    }

    /** htmx: flips the active flag and returns the refreshed table row. */
    public function toggle(Request $request, Response $response, array $args): Response
    {
        $u = $this->find((int) $args['id']);
        if (!$u) {
            return $this->notFound($request);
        }
        if ((int) $request->getAttribute('staff')['id'] === (int) $u['id']) {
            return $this->view->render($request, 'error.twig', ['code' => 422, 'message' => 'You cannot deactivate your own account.'], 422);
        }
        $new = (int) $u['is_active'] === 1 ? 0 : 1;
        $this->db->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$new, $u['id']]);
        if ($new === 0) {
            $this->tokens->revokeAllFor((int) $u['id']); // withdrawn participants lose access at once
        }
        $this->log($request, $new === 1 ? 'user.activate' : 'user.deactivate', (int) $u['id']);

        return $this->view->render($request, 'users/_row.twig', ['u' => $this->present($this->find((int) $u['id']))]);
    }

    public function unlock(Request $request, Response $response, array $args): Response
    {
        $u = $this->find((int) $args['id']);
        if (!$u) {
            return $this->notFound($request);
        }
        $this->db->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$u['id']]);
        $this->log($request, 'user.unlock', (int) $u['id']);

        return $this->view->render($request, 'users/_row.twig', ['u' => $this->present($this->find((int) $u['id']))]);
    }

    /** Participants only: new random PIN, shown once. Revokes their tokens and clears any lock. */
    public function resetPin(Request $request, Response $response, array $args): Response
    {
        $u = $this->find((int) $args['id']);
        if (!$u || $u['role'] !== 'user') {
            return $this->notFound($request);
        }
        $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $this->db->prepare('UPDATE users SET password = ?, failed_logins = 0, locked_until = NULL WHERE id = ?')
            ->execute([password_hash($pin, PASSWORD_ARGON2ID), $u['id']]);
        $this->tokens->revokeAllFor((int) $u['id']);
        $this->log($request, 'user.reset_pin', (int) $u['id']);

        return $this->view->render($request, 'users/credentials.twig', ['name' => $u['name'], 'username' => $u['username'], 'pin' => $pin, 'what' => 'reset']);
    }

    private function editCtx(Request $request, array $u, array $errors, array $old = []): array
    {
        return ['u' => $this->present($u), 'errors' => $errors, 'old' => $old,
            'self' => (int) $request->getAttribute('staff')['id'] === (int) $u['id']];
    }

    private function present(array $u): array
    {
        $locked = $u['locked_until'] !== null && strtotime($u['locked_until'] . ' UTC') > time();

        return [
            'id' => (int) $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'email' => $u['email'], 'role' => $u['role'],
            'active' => (int) $u['is_active'] === 1, 'locked' => $locked,
        ];
    }

    private function find(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$id]);

        return $st->fetch() ?: null;
    }

    private function exists(string $col, string $val): bool
    {
        $st = $this->db->prepare("SELECT 1 FROM users WHERE $col = ?");
        $st->execute([$val]);

        return (bool) $st->fetchColumn();
    }

    private function freeUsername(): string
    {
        do {
            $n = (string) random_int(100000, 999999);
        } while ($this->exists('username', $n));

        return $n;
    }

    private function notFound(Request $request): Response
    {
        return $this->view->render($request, 'error.twig', ['code' => 404, 'message' => 'Not found.'], 404);
    }
}
