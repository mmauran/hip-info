<?php
declare(strict_types=1);

namespace Hip\Admin;

use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/** Requires a logged-in, active staff member. Re-reads the account every request so deactivation takes effect at once. */
final class AdminAuth implements MiddlewareInterface
{
    public function __construct(private PDO $db) {}

    public function process(Request $request, Handler $handler): Response
    {
        /** @var Session $session */
        $session = $request->getAttribute('session');
        $uid = $session->get('uid');
        $staff = null;
        if ($uid) {
            $st = $this->db->prepare("SELECT id, name, email, role FROM users WHERE id = ? AND is_active = 1 AND role IN ('admin','researcher')");
            $st->execute([$uid]);
            $staff = $st->fetch() ?: null;
        }
        if (!$staff) {
            $session->destroy();

            return $this->isHtmx($request)
                ? View::redirect('/admin/login', 200)->withHeader('HX-Redirect', View::url('/admin/login'))
                : View::redirect('/admin/login');
        }

        return $handler->handle($request->withAttribute('staff', $staff));
    }

    private function isHtmx(Request $r): bool { return $r->getHeaderLine('HX-Request') === 'true'; }
}
