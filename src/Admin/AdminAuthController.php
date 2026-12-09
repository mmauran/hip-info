<?php
declare(strict_types=1);

namespace Hip\Admin;

use Hip\Auth\LoginService;
use Hip\Research\DashboardStats;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AdminAuthController
{
    public function __construct(private View $view, private LoginService $login, private DashboardStats $stats) {}

    public function form(Request $request, Response $response): Response
    {
        return $this->view->render($request, 'login.twig', ['error' => null, 'email' => '']);
    }

    public function login(Request $request, Response $response): Response
    {
        $b = (array) $request->getParsedBody();
        $email = is_string($b['email'] ?? null) ? trim($b['email']) : '';
        $password = is_string($b['password'] ?? null) ? $b['password'] : '';

        $res = $this->login->attempt('email', $email, $password, ['admin', 'researcher']);
        if ($res['status'] !== 200) {
            $msg = $res['status'] === 423 ? 'Account temporarily locked. Try again later.' : 'Invalid email or password.';

            return $this->view->render($request, 'login.twig', ['error' => $msg, 'email' => $email], $res['status'] === 423 ? 423 : 401);
        }

        /** @var Session $session */
        $session = $request->getAttribute('session');
        $session->regenerate();
        $session->set('uid', (int) $res['user']['id']);

        return View::redirect('/admin');
    }

    public function logout(Request $request, Response $response): Response
    {
        $request->getAttribute('session')->destroy();

        return View::redirect('/admin/login');
    }

    public function home(Request $request, Response $response): Response
    {
        return $this->view->render($request, 'dashboard.twig', ['s' => $this->stats->compute(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))]);
    }
}
