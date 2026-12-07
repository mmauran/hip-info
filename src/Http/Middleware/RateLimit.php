<?php
declare(strict_types=1);

namespace Hip\Http\Middleware;

use Hip\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Per-client-IP limit (login: 10/min). Behind a reverse proxy, REMOTE_ADDR is the proxy: put
 * a trusted-proxy IP resolver (e.g. akrabat/ip-address-middleware) in front or every client shares one bucket.
 */
final class RateLimit implements MiddlewareInterface
{
    /** @param bool $perUser key by the authenticated user (needs TokenAuth to run first) instead of the client IP */
    public function __construct(private RateLimiterFactory $factory, private bool $perUser = false) {}

    public function process(Request $request, Handler $handler): Response
    {
        $key = $this->perUser
            ? 'u' . ($request->getAttribute('auth')['user_id'] ?? 0)
            : ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
        $limit = $this->factory->create($key)->consume();
        if (!$limit->isAccepted()) {
            $retry = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return Json::error(new SlimResponse(), 'Too Many Attempts.', 429)->withHeader('Retry-After', (string) $retry);
        }

        return $handler->handle($request);
    }
}
