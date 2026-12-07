<?php
declare(strict_types=1);

namespace Hip\Http;

use Psr\Http\Message\ResponseInterface as Response;

final class Json
{
    public static function send(Response $r, mixed $data, int $status = 200): Response
    {
        $r->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $r->withStatus($status)->withHeader('Content-Type', 'application/json');
    }

    public static function error(Response $r, string $message, int $status, array $errors = []): Response
    {
        return self::send($r, $errors ? ['message' => $message, 'errors' => $errors] : ['message' => $message], $status);
    }
}
