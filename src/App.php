<?php
declare(strict_types=1);

namespace Hip;

use DI\ContainerBuilder;
use Hip\Auth\TokenService;
use Hip\Content\ContentRepository;
use Hip\Http\Controller\AuthController;
use Hip\Admin\AdminAuth;
use Hip\Admin\AdminAuthController;
use Hip\Admin\CsrfMiddleware;
use Hip\Admin\RequireAdmin;
use Hip\Admin\SecurityHeaders;
use Hip\Admin\SessionMiddleware;
use Hip\Admin\UsersController;
use Hip\Admin\View;
use Hip\Crypto\Cipher;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Hip\Http\Controller\ContentController;
use Hip\Http\Controller\SyncController;
use Hip\Http\Json;
use Hip\Http\Middleware\RateLimit;
use Hip\Http\Middleware\TokenAuth;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App as SlimApp;
use Slim\Factory\AppFactory;
use Slim\Exception\HttpException;
use Slim\Routing\RouteCollectorProxy;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Throwable;

final class App
{
    /** @param array<string,string> $env  normally $_ENV; injectable so tests can point at another DB */
    public static function create(array $env, string $varDir): SlimApp
    {
        // Optional mount point, e.g. APP_BASE_PATH=/hip-info when served at https://host/hip-info/. Empty = domain root.
        $base = trim($env['APP_BASE_PATH'] ?? '', " \t\n\r/");
        $base = $base === '' ? '' : '/' . $base;
        View::$basePath = $base;

        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            PDO::class => fn () => new PDO($env['DB_DSN'], $env['DB_USER'] ?? null, $env['DB_PASS'] ?? null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]),
            'locales' => explode(',', $env['LOCALES'] ?? 'en'),
            ContentController::class => fn ($c) => new ContentController($c->get(ContentRepository::class), $c->get('locales')),
            'limiter.login' => fn () => new RateLimiterFactory(
                ['id' => 'login', 'policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 minute'],
                new CacheStorage(new FilesystemAdapter('ratelimit', 0, $varDir)),
            ),
            RateLimit::class => fn ($c) => new RateLimit($c->get('limiter.login')),
            'limiter.sync' => fn () => new RateLimiterFactory(
                ['id' => 'sync', 'policy' => 'fixed_window', 'limit' => 60, 'interval' => '1 minute'],
                new CacheStorage(new FilesystemAdapter('ratelimit-sync', 0, $varDir)),
            ),
            'ratelimit.sync' => fn ($c) => new RateLimit($c->get('limiter.sync'), perUser: true),
            'limiter.adminlogin' => fn () => new RateLimiterFactory(
                ['id' => 'adminlogin', 'policy' => 'fixed_window', 'limit' => 10, 'interval' => '1 minute'],
                new CacheStorage(new FilesystemAdapter('ratelimit-admin', 0, $varDir)),
            ),
            'ratelimit.adminlogin' => fn ($c) => new RateLimit($c->get('limiter.adminlogin')),
            Environment::class => function () use ($env, $varDir, $base) {
                $twig = new Environment(new FilesystemLoader(__DIR__ . '/../templates'), [
                    'autoescape' => 'html',
                    'cache' => ($env['APP_ENV'] ?? 'production') === 'production' ? $varDir . '/twig' : false,
                    'strict_variables' => ($env['APP_ENV'] ?? 'production') !== 'production',
                ]);
                $twig->addGlobal('base', $base);

                return $twig;
            },
            SessionMiddleware::class => fn ($c) => new SessionMiddleware($c->get(PDO::class), ($env['COOKIE_SECURE'] ?? '') === 'true', $base),
            Cipher::class => fn () => Cipher::fromBase64($env['APP_KEY'] ?? ''),
        ]);

        $app = AppFactory::createFromContainer($builder->build());
        $base !== '' && $app->setBasePath($base);
        $app->addBodyParsingMiddleware(); // JSON body -> getParsedBody()
        $app->addRoutingMiddleware();

        $app->group('/api/v1', function (RouteCollectorProxy $g) {
            $g->post('/login', [AuthController::class, 'login'])->add(RateLimit::class);

            $g->group('', function (RouteCollectorProxy $a) {
                $a->post('/logout', [AuthController::class, 'logout']);
                $a->get('/me', [AuthController::class, 'me']);
                $a->get('/content', [ContentController::class, 'show']);
                $a->post('/sync', [SyncController::class, 'sync'])->add('ratelimit.sync'); // 60/min per user
            })->add(TokenAuth::class);
        });

        // Admin panel (Twig + htmx + Bootstrap). Middleware added last runs first: headers, session, then CSRF.
        $app->group('/admin', function (RouteCollectorProxy $g) {
            $g->get('/login', [AdminAuthController::class, 'form']);
            $g->post('/login', [AdminAuthController::class, 'login'])->add('ratelimit.adminlogin');

            $g->group('', function (RouteCollectorProxy $a) {
                $a->get('', [AdminAuthController::class, 'home']);
                $a->post('/logout', [AdminAuthController::class, 'logout']);

                $a->group('/users', function (RouteCollectorProxy $u) {
                    $u->get('', [UsersController::class, 'index']);
                    $u->get('/new', [UsersController::class, 'newForm']);
                    $u->post('', [UsersController::class, 'create']);
                    $u->get('/{id:[0-9]+}/edit', [UsersController::class, 'editForm']);
                    $u->post('/{id:[0-9]+}', [UsersController::class, 'update']);
                    $u->post('/{id:[0-9]+}/toggle', [UsersController::class, 'toggle']);
                    $u->post('/{id:[0-9]+}/unlock', [UsersController::class, 'unlock']);
                    $u->post('/{id:[0-9]+}/reset-pin', [UsersController::class, 'resetPin']);
                })->add(RequireAdmin::class);
            })->add(AdminAuth::class);
        })->add(CsrfMiddleware::class)->add(SessionMiddleware::class)->add(SecurityHeaders::class);

        // Errors as JSON, never a stack trace (production hardening item from PROJECT_PLAN.md).
        $debug = ($env['APP_ENV'] ?? 'production') !== 'production';
        $handler = function (ServerRequestInterface $req, Throwable $e) use ($app, $debug): ResponseInterface {
            $status = $e instanceof HttpException ? $e->getCode() : 500;
            if ($status === 500) {
                error_log((string) $e);
            }
            $msg = $status === 404 ? 'Not found.' : ($status === 405 ? 'Method not allowed.' : ($debug ? $e->getMessage() : 'Server error.'));

            return Json::error($app->getResponseFactory()->createResponse(), $msg, $status);
        };
        $app->addErrorMiddleware($debug, true, true)->setDefaultErrorHandler($handler);

        return $app;
    }
}
