<?php
declare(strict_types=1);

namespace Hip\Http\Controller;

use Hip\Http\Json;
use Hip\Sync\SyncService;
use Hip\Sync\SyncValidator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SyncController
{
    public function __construct(private SyncService $sync) {}

    public function sync(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        [$data, $errors] = SyncValidator::validate(is_array($body) ? $body : []);

        if ($errors) {
            $first = array_values($errors)[0][0];
            $more = array_sum(array_map('count', $errors)) - 1;

            return Json::error($response, $first . ($more > 0 ? " (and $more more error" . ($more > 1 ? 's' : '') . ')' : ''), 422, $errors);
        }

        // Plausibility bounds per unit (guards against typos like 5.3 entered as mg/dL).
        foreach ($data['readings'] as $i => $r) {
            [$lo, $hi] = $r['unit'] === 'mg/dL' ? [10, 600] : [0.6, 33.3];
            if ($r['value'] < $lo || $r['value'] > $hi) {
                return Json::error($response, 'Invalid reading value.', 422, ["readings.$i.value" => ["Must be between $lo and $hi {$r['unit']}."]]);
            }
        }

        return Json::send($response, $this->sync->sync($request->getAttribute('auth')['user_id'], $data));
    }
}
