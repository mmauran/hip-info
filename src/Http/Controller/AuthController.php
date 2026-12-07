<?php
declare(strict_types=1);

namespace Hip\Http\Controller;

use Hip\Auth\LoginService;
use Hip\Auth\TokenService;
use Hip\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Same behaviour and status codes as the Laravel AuthController (see docs/API.md). */
final class AuthController
{
    public function __construct(private LoginService $login, private TokenService $tokens) {}

    public function login(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $username = $body['username'] ?? null;
        $pin = $body['pin'] ?? null;

        $errors = [];
        if (!is_string($username) || !preg_match('/^\d{6}$/', $username)) {
            $errors['username'] = ['The username field must be 6 digits.'];
        }
        if (!is_string($pin) || !preg_match('/^\d{4}$/', $pin)) {
            $errors['pin'] = ['The pin field must be 4 digits.'];
        }
        if ($errors) {
            return Json::error($response, 'The given data was invalid.', 422, $errors);
        }

        $res = $this->login->attempt('username', $username, $pin);
        if ($res['status'] === 423) {
            return Json::error($response, 'Account temporarily locked. Try again later.', 423);
        }
        if ($res['status'] !== 200) {
            return Json::error($response, 'Invalid username or PIN.', 401); // same for unknown user and wrong PIN
        }
        $user = $res['user'];

        return Json::send($response, [
            'token' => $this->tokens->issue((int) $user['id']),
            'user' => ['id' => (int) $user['id'], 'name' => $user['name']],
        ]);
    }

    public function me(Request $request, Response $response): Response
    {
        $a = $request->getAttribute('auth');

        return Json::send($response, ['id' => $a['user_id'], 'name' => $a['name'], 'username' => $a['username']]);
    }

    public function logout(Request $request, Response $response): Response
    {
        $this->tokens->revoke($request->getAttribute('auth')['id']);

        return Json::send($response, ['message' => 'Logged out.']);
    }
}
