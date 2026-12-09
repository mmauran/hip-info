<?php
declare(strict_types=1);

namespace Hip\Admin;

use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * DB-backed sessions kept out of PHP's global session machinery (testable, no "headers already sent").
 * Cookie: random 256-bit id, HttpOnly, SameSite=Strict, Secure on HTTPS, scoped to /admin.
 */
final class SessionMiddleware implements MiddlewareInterface
{
    public const COOKIE = 'hip_admin';
    private const IDLE_SECONDS = 2 * 3600;
    private const ABSOLUTE_SECONDS = 12 * 3600;

    public function __construct(private PDO $db, private bool $forceSecure = false, private string $basePath = '') {}

    public function process(Request $request, Handler $handler): Response
    {
        $session = $this->load($this->cookie($request));
        $response = $handler->handle($request->withAttribute('session', $session));

        $secure = $this->forceSecure || $request->getUri()->getScheme() === 'https'
            || strtolower($request->getHeaderLine('X-Forwarded-Proto')) === 'https';

        if ($session->destroyed) {
            $session->id && $this->delete($session->id);

            return $response->withAddedHeader('Set-Cookie', $this->cookieHeader('', 0, $secure));
        }
        if ($session->regenerate) {
            $session->id && $this->delete($session->id);
            $session->id = null;
        }

        $isNew = $session->id === null;
        if ($isNew && !$session->all()) {
            return $response; // nothing worth a cookie
        }
        if ($isNew) {
            $session->id = bin2hex(random_bytes(32));
            $this->db->prepare('INSERT INTO sessions (id, data, created_at, last_active) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
                ->execute([hash('sha256', $session->id), json_encode($session->all())]);
            $response = $response->withAddedHeader('Set-Cookie', $this->cookieHeader($session->id, 0, $secure));
        } else {
            $this->db->prepare('UPDATE sessions SET data = ?, last_active = UTC_TIMESTAMP() WHERE id = ?')
                ->execute([json_encode($session->all()), hash('sha256', $session->id)]);
        }
        if (random_int(1, 100) === 1) {
            $this->db->prepare('DELETE FROM sessions WHERE last_active < UTC_TIMESTAMP() - INTERVAL ? SECOND')->execute([self::IDLE_SECONDS]);
        }

        return $response;
    }

    private function load(?string $id): Session
    {
        if ($id !== null && preg_match('/^[0-9a-f]{64}$/', $id)) {
            $st = $this->db->prepare(
                'SELECT data FROM sessions WHERE id = ?
                   AND last_active > UTC_TIMESTAMP() - INTERVAL ? SECOND AND created_at > UTC_TIMESTAMP() - INTERVAL ? SECOND'
            );
            $st->execute([hash('sha256', $id), self::IDLE_SECONDS, self::ABSOLUTE_SECONDS]);
            $row = $st->fetch();
            if ($row) {
                return new Session($id, json_decode($row['data'], true) ?: []);
            }
        }

        return new Session(null);
    }

    private function delete(string $id): void
    {
        $this->db->prepare('DELETE FROM sessions WHERE id = ?')->execute([hash('sha256', $id)]);
    }

    private function cookie(Request $r): ?string
    {
        foreach (explode(';', $r->getHeaderLine('Cookie')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === self::COOKIE) {
                return $v;
            }
        }

        return null;
    }

    private function cookieHeader(string $value, int $expires, bool $secure): string
    {
        return self::COOKIE . '=' . $value . '; Path=' . $this->basePath . '/admin; HttpOnly; SameSite=Strict'
            . ($secure ? '; Secure' : '') . ($expires === 0 && $value === '' ? '; Max-Age=0' : '');
    }
}
