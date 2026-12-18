<?php
declare(strict_types=1);

namespace Hip\Admin;

use Hip\Research\Csv;
use Hip\Research\DataExporter;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\StreamFactory;

/** Research data for administrators and researchers: browse participants and download CSV exports. Every access is audited. */
final class ResearchController
{
    private const PER_PAGE = 25;

    public function __construct(private PDO $db, private View $view, private DataExporter $exporter, private Audit $audit) {}

    public function participants(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $search = is_string($q['q'] ?? null) ? trim($q['q']) : '';
        $page = max(1, (int) ($q['page'] ?? 1));
        $where = "u.role = 'user'";
        $params = [];
        if ($search !== '') {
            $where .= ' AND u.username LIKE ?';
            $params[] = '%' . addcslashes($search, '%_\\') . '%';
        }
        $count = $this->db->prepare("SELECT COUNT(*) FROM users u WHERE $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $st = $this->db->prepare("SELECT u.id, u.username, u.is_active,
              (SELECT COUNT(*) FROM sugar_readings s WHERE s.user_id = u.id AND s.deleted_at IS NULL) AS readings,
              (SELECT COUNT(*) FROM weight_entries w WHERE w.user_id = u.id AND w.deleted_at IS NULL) AS weights,
              (SELECT MAX(s.recorded_at) FROM sugar_readings s WHERE s.user_id = u.id AND s.deleted_at IS NULL) AS last_reading
            FROM users u WHERE $where ORDER BY u.username LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE));
        $st->execute($params);

        return $this->view->render($request, 'research/participants.twig', [
            'rows' => $st->fetchAll(), 'q' => $search, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PER_PAGE)), 'total' => $total,
        ]);
    }

    public function participant(Request $request, Response $response, array $args): Response
    {
        $st = $this->db->prepare("SELECT id, username, is_active, created_at FROM users WHERE id = ? AND role = 'user'");
        $st->execute([(int) $args['id']]);
        $u = $st->fetch();
        if (!$u) {
            return $this->view->render($request, 'error.twig', ['code' => 404, 'message' => 'Not found.'], 404);
        }
        $this->audit->record((int) $request->getAttribute('staff')['id'], 'participant.view', 'user_id=' . $u['id']);
        $profile = $this->exporter->profileOf((int) $u['id']);

        return $this->view->render($request, 'research/participant.twig', [
            'p' => $u, 'profile' => $profile,
            'weights' => $this->exporter->weightsOf((int) $u['id'], $profile['pre_weight_kg']),
            'readings' => $this->exporter->readingsOf((int) $u['id'], 200),
            'activity' => $this->exporter->activityOf((int) $u['id'], 30),
        ]);
    }

    public function exportPage(Request $request, Response $response): Response
    {
        [$f, $errors] = $this->filters($request->getQueryParams());

        return $this->view->render($request, 'research/export.twig', ['f' => $f, 'errors' => $errors], $errors ? 422 : 200);
    }

    public function download(Request $request, Response $response, array $args): Response
    {
        $kind = $args['kind'];
        [$f, $errors] = $this->filters($request->getQueryParams());
        if ($errors) {
            return $this->view->render($request, 'research/export.twig', ['f' => $f, 'errors' => $errors], 422);
        }
        $this->audit->record((int) $request->getAttribute('staff')['id'], "export.$kind", http_build_query(array_filter($f)));

        $tmp = fopen('php://temp', 'w+b');
        fwrite($tmp, Csv::BOM . Csv::line(DataExporter::header($kind)));
        foreach ($this->exporter->rows($kind, $f) as $row) {
            fwrite($tmp, Csv::line($row));
        }
        rewind($tmp);

        return $response
            ->withBody((new StreamFactory())->createStreamFromResource($tmp))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="hipinfo-' . $kind . '-' . gmdate('Y-m-d') . '.csv"');
    }

    /** @return array{0:array{from:string,to:string,participant:string},1:array<string,string>} */
    private function filters(array $q): array
    {
        $get = fn (string $k) => is_string($q[$k] ?? null) ? trim($q[$k]) : '';
        $f = ['from' => $get('from'), 'to' => $get('to'), 'participant' => $get('participant')];
        $errors = [];
        foreach (['from', 'to'] as $k) {
            if ($f[$k] !== '' && !(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f[$k], $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                $errors[$k] = 'Use a date like 2026-11-30.';
            }
        }
        if (!$errors && $f['from'] !== '' && $f['to'] !== '' && $f['from'] > $f['to']) {
            $errors['to'] = 'The end date must not be before the start date.';
        }
        if ($f['participant'] !== '' && !preg_match('/^\d{6}$/', $f['participant'])) {
            $errors['participant'] = 'A participant username is 6 digits.';
        }

        return [$f, $errors];
    }
}
