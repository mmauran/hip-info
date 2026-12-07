<?php
declare(strict_types=1);

namespace Hip\Http\Middleware;

use Hip\Auth\TokenService;
use Hip\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/** Requires "Authorization: Bearer <id|secret>"; puts the principal on the request as attribute "auth". */
final class TokenAuth implements MiddlewareInterface
{
    public function __construct(private TokenService $tokens) {}

    public function process(Request $request, Handler $handler): Response
    {
        $header = $request->getHeaderLine('Authorization');
        $auth = str_starts_with($header, 'Bearer ') ? $this->tokens->authenticate(substr($header, 7)) : null;
        if ($auth === null) {
            return Json::error(new SlimResponse(), 'Unauthenticated.', 401);
        }

        return $handler->handle($request->withAttribute('auth', $auth));
    }
}
