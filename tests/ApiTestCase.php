<?php
declare(strict_types=1);

namespace Hip\Tests;

use Hip\App;
use Hip\Schema;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Black-box HTTP tests; need MySQL in TEST_DB_DSN (schema is applied and ALL tables are wiped per test). */
abstract class ApiTestCase extends TestCase
{
    protected PDO $db;
    protected \Slim\App $app;
    /** @var array<string,string> cookie jar for admin-panel tests */
    protected array $cookies = [];

    protected function setUp(): void
    {
        $env = [
            'DB_DSN' => getenv('TEST_DB_DSN'), 'DB_USER' => getenv('TEST_DB_USER') ?: null, 'DB_PASS' => getenv('TEST_DB_PASS') ?: null,
            'APP_ENV' => 'testing', 'LOCALES' => 'en', 'APP_KEY' => base64_encode(str_repeat('k', 32)),
        ];
        $this->db = new PDO($env['DB_DSN'], $env['DB_USER'], $env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        foreach (Schema::statements(__DIR__ . '/../db/schema.sql') as $sql) {
            $this->db->exec($sql);
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach (['api_tokens', 'users', 'topics', 'faqs', 'app_messages', 'sugar_targets', 'diet_servings', 'diet_plans', 'menus', 'profiles', 'profile_details', 'activity_days', 'weight_entries', 'sugar_readings', 'sessions', 'audit_log'] as $t) {
            $this->db->exec("TRUNCATE $t");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS=1');

        $var = sys_get_temp_dir() . '/hip-test-' . bin2hex(random_bytes(4)); // fresh rate-limit store per test
        mkdir($var);
        $this->app = App::create($env, $var);

        $this->makeUser('Test Mother', '123456', '1234');
    }

    protected function makeUser(string $name, string $username, string $pin): void
    {
        $this->db->prepare('INSERT INTO users (name, username, password) VALUES (?, ?, ?)')
            ->execute([$name, $username, password_hash($pin, PASSWORD_ARGON2ID)]);
    }

    protected function call(string $method, string $uri, ?array $json = null, array $headers = [], string $ip = '10.0.0.1'): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest($method, $uri, ['REMOTE_ADDR' => $ip]);
        foreach ($headers as $k => $v) {
            $req = $req->withHeader($k, $v);
        }
        if ($json !== null) {
            $req = $req->withHeader('Content-Type', 'application/json');
            $req->getBody()->write(json_encode($json));
            $req->getBody()->rewind();
        }

        if ($this->cookies) {
            $req = $req->withHeader('Cookie', implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies)));
        }
        $res = $this->app->handle($req);
        foreach ($res->getHeader('Set-Cookie') as $c) {
            [$pair] = explode(';', $c, 2);
            [$k, $v] = explode('=', $pair, 2);
            if (str_contains($c, 'Max-Age=0')) { unset($this->cookies[$k]); } else { $this->cookies[$k] = $v; }
        }

        return $res;
    }

    /** urlencoded form post, like a browser */
    protected function form(string $uri, array $fields, array $headers = []): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', $uri, ['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        foreach ($headers as $k => $v) {
            $req = $req->withHeader($k, $v);
        }
        if ($this->cookies) {
            $req = $req->withHeader('Cookie', implode('; ', array_map(fn ($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies)));
        }
        $req->getBody()->write(http_build_query($fields));
        $req->getBody()->rewind();
        $res = $this->app->handle($req);
        foreach ($res->getHeader('Set-Cookie') as $c) {
            [$pair] = explode(';', $c, 2);
            [$k, $v] = explode('=', $pair, 2);
            if (str_contains($c, 'Max-Age=0')) { unset($this->cookies[$k]); } else { $this->cookies[$k] = $v; }
        }

        return $res;
    }

    protected function body(ResponseInterface $r): array
    {
        return json_decode((string) $r->getBody(), true);
    }

    protected function token(string $username = '123456', string $pin = '1234'): string
    {
        return $this->body($this->call('POST', '/api/v1/login', ['username' => $username, 'pin' => $pin], ip: '10.9.' . random_int(0, 255) . '.' . random_int(0, 255)))['token'];
    }

    protected function auth(string $username = '123456', string $pin = '1234'): array
    {
        return ['Authorization' => 'Bearer ' . $this->token($username, $pin)];
    }
}
