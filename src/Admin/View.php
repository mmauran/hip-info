<?php
declare(strict_types=1);

namespace Hip\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as SlimResponse;
use Twig\Environment;

final class View
{
    public function __construct(private Environment $twig) {}

    public function render(Request $request, string $template, array $ctx = [], int $status = 200, ?Response $response = null): Response
    {
        /** @var Session $session */
        $session = $request->getAttribute('session');
        $ctx += [
            'csrf' => $session->csrf(),
            'staff' => $request->getAttribute('staff'),
            'flash' => $session->pullFlash(),
            'path' => $request->getUri()->getPath(),
        ];
        $response ??= new SlimResponse();
        $response->getBody()->write($this->twig->render($template, $ctx));

        return $response->withStatus($status)->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public static function redirect(string $to, int $status = 303): Response
    {
        return (new SlimResponse($status))->withHeader('Location', $to);
    }
}
