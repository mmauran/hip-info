<?php
declare(strict_types=1);

namespace Hip\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/** Rejects unsafe methods without the session's token, from a form field "csrf_token" or the "X-CSRF-Token" header (htmx). */
final class CsrfMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): Response
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            /** @var Session $session */
            $session = $request->getAttribute('session');
            $sent = $request->getHeaderLine('X-CSRF-Token') ?: ((array) $request->getParsedBody())['csrf_token'] ?? '';
            $expected = $session->get('_csrf');
            if (!is_string($sent) || !is_string($expected) || !hash_equals($expected, $sent)) {
                $r = new SlimResponse(419);
                $r->getBody()->write('Page expired. Go back, reload the page and try again.');

                return $r->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
        }

        return $handler->handle($request);
    }
}
