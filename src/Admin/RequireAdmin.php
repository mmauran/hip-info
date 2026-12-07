<?php
declare(strict_types=1);

namespace Hip\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/** Researchers may enter the panel but only administrators manage users and content. */
final class RequireAdmin implements MiddlewareInterface
{
    public function __construct(private View $view) {}

    public function process(Request $request, Handler $handler): Response
    {
        if (($request->getAttribute('staff')['role'] ?? '') !== 'admin') {
            return $this->view->render($request, 'error.twig', ['code' => 403, 'message' => 'You do not have access to this page.'], 403);
        }

        return $handler->handle($request);
    }
}
