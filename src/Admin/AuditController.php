<?php
declare(strict_types=1);

namespace Hip\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AuditController
{
    public function __construct(private View $view, private Audit $audit) {}

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($request, 'audit.twig', ['entries' => $this->audit->recent(200)]);
    }
}
