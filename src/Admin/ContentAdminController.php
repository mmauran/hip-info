<?php
declare(strict_types=1);

namespace Hip\Admin;

use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Admin editing of the app content served by GET /api/v1/content: topics, FAQs, fixed messages, sugar targets.
 * One generic controller driven by TYPES. Translatable fields get one input per configured locale (LOCALES in .env),
 * so adding "si" later needs no code change; locales that are not shown are preserved on save.
 */
final class ContentAdminController
{
    private const KEY_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,99}$/';

    private const PATTERNS = ['nonveg' => 'Non-vegetarian', 'nomilk' => 'Does not prefer milk or milk products', 'vegan' => 'Vegan'];
    private const ENERGIES = [1200 => '1200 kcal', 1600 => '1600 kcal', 1800 => '1800 kcal', 2000 => '2000 kcal', 2200 => '2200 kcal'];

    /** kind: i18n (JSON per locale) | int | dec | bool | choice (the last "max" entry is then the value => label list). Keys not listed here are never written. */
    private const TYPES = [
        'topics' => [
            'title' => 'Topics', 'singular' => 'topic', 'table' => 'topics', 'order' => 'sort_order, id',
            'create' => true, 'delete' => false, 'hasKey' => true,
            'blurb' => 'The "HIP Information" pages. Body text supports a small Markdown subset: ### heading, - bullet, > highlighted note, **bold line**, blank line between paragraphs.',
            'fields' => [
                ['title', 'Title', 'i18n', 'text', true, 500],
                ['body', 'Body', 'i18n', 'textarea', true, 30000],
                ['sort_order', 'Sort order', 'int', 'number', true, 65535],
                ['is_published', 'Published', 'bool', 'checkbox', false, 0],
            ],
        ],
        'faqs' => [
            'title' => 'FAQs', 'singular' => 'FAQ', 'table' => 'faqs', 'order' => 'sort_order, id',
            'create' => true, 'delete' => true, 'hasKey' => false,
            'blurb' => 'Frequently asked questions, shown in sort order.',
            'fields' => [
                ['question', 'Question', 'i18n', 'text', true, 500],
                ['answer', 'Answer', 'i18n', 'textarea', true, 10000],
                ['sort_order', 'Sort order', 'int', 'number', true, 65535],
                ['is_published', 'Published', 'bool', 'checkbox', false, 0],
            ],
        ],
        'messages' => [
            'title' => 'Messages', 'singular' => 'message', 'table' => 'app_messages', 'order' => '`group`, `key`',
            'create' => false, 'delete' => false, 'hasKey' => true,
            'blurb' => 'Fixed texts the app shows: BMI results, blood sugar alerts and reminder notifications. The app refers to these by key, so they can be edited but not added or removed.',
            'fields' => [
                ['title', 'Title', 'i18n', 'text', false, 500],
                ['text', 'Message', 'i18n', 'textarea', true, 5000],
                ['short_text', 'Short pop-up text', 'i18n', 'textarea', false, 500],
            ],
        ],
        'sugar-targets' => [
            'title' => 'Sugar targets', 'singular' => 'sugar target', 'table' => 'sugar_targets', 'order' => 'id',
            'create' => false, 'delete' => false, 'hasKey' => true,
            'blurb' => 'Target blood glucose ranges. Enter each unit exactly as printed in the guideline; values are never converted between units.',
            'fields' => [
                ['label', 'Label', 'i18n', 'text', true, 255],
                ['min_mgdl', 'Minimum (mg/dL)', 'int', 'number', true, 1000],
                ['max_mgdl', 'Maximum (mg/dL)', 'int', 'number', true, 1000],
                ['min_mmol', 'Minimum (mmol/L)', 'dec', 'number', true, 99],
                ['max_mmol', 'Maximum (mmol/L)', 'dec', 'number', true, 99],
            ],
        ],
        'menus' => [
            'title' => 'Healthy menus', 'singular' => 'healthy menu', 'table' => 'menus', 'order' => 'sort_order, id',
            'create' => true, 'delete' => true, 'hasKey' => true,
            'blurb' => 'Healthy Eating: the recipes shown as swipeable pages. The description supports the topics Markdown subset. Pictures are part of the app: the key must match a picture bundled in the app, otherwise the menu is shown without one.',
            'fields' => [
                ['title', 'Title', 'i18n', 'text', true, 255],
                ['body', 'Description', 'i18n', 'textarea', true, 10000],
                ['sort_order', 'Sort order', 'int', 'number', true, 65535],
                ['is_published', 'Published', 'bool', 'checkbox', false, 0],
            ],
        ],
        'diet-servings' => [
            'title' => 'Diet: servings tables', 'singular' => 'servings table', 'table' => 'diet_servings', 'order' => 'pattern, energy_kcal',
            'create' => true, 'delete' => true, 'hasKey' => false, 'unique' => ['pattern', 'energy_kcal'],
            'blurb' => 'Healthy Eating: the daily number of servings per food group, for each dietary pattern and energy level. One per combination. Write one line per food group, like "- Cereal: 5-6".',
            'fields' => [
                ['pattern', 'Dietary pattern', 'choice', 'select', true, self::PATTERNS],
                ['energy_kcal', 'Energy level', 'choice', 'select', true, self::ENERGIES],
                ['body', 'Servings', 'i18n', 'textarea', true, 5000],
                ['is_published', 'Published', 'bool', 'checkbox', false, 0],
            ],
        ],
        'diet-plans' => [
            'title' => 'Diet: sample plans', 'singular' => 'sample diet plan', 'table' => 'diet_plans', 'order' => 'pattern, energy_kcal, variant',
            'create' => true, 'delete' => true, 'hasKey' => false, 'unique' => ['pattern', 'energy_kcal', 'variant'],
            'blurb' => 'Healthy Eating: the sample diet plans (three for each dietary pattern and energy level). The body uses the same Markdown subset as topics: a **bold line** per meal, then one "- " bullet per food.',
            'fields' => [
                ['pattern', 'Dietary pattern', 'choice', 'select', true, self::PATTERNS],
                ['energy_kcal', 'Energy level', 'choice', 'select', true, self::ENERGIES],
                ['variant', 'Plan number within the group', 'choice', 'select', true, [1 => 'Plan 1', 2 => 'Plan 2', 3 => 'Plan 3']],
                ['title', 'Title', 'i18n', 'text', true, 255],
                ['body', 'Meals', 'i18n', 'textarea', true, 10000],
                ['sort_order', 'Sort order', 'int', 'number', true, 65535],
                ['is_published', 'Published', 'bool', 'checkbox', false, 0],
            ],
        ],
    ];

    /** @param list<string> $locales first entry is the default (required) locale */
    public function __construct(private PDO $db, private View $view, private array $locales, private Audit $audit) {}

    public function home(Request $request, Response $response): Response
    {
        $cards = [];
        foreach (self::TYPES as $slug => $t) {
            $cards[] = ['slug' => $slug, 'title' => $t['title'], 'blurb' => $t['blurb'], 'count' => (int) $this->db->query('SELECT COUNT(*) FROM ' . $t['table'])->fetchColumn()];
        }

        return $this->view->render($request, 'content/home.twig', ['cards' => $cards]);
    }

    public function index(Request $request, Response $response, array $args): Response
    {
        $t = $this->type($args['type']);
        if (!$t) {
            return $this->notFound($request);
        }
        $rows = $this->db->query('SELECT * FROM ' . $t['table'] . ' ORDER BY ' . $t['order'])->fetchAll();

        return $this->view->render($request, 'content/index.twig', [
            'slug' => $args['type'], 't' => $t,
            'rows' => array_map(fn ($r) => ['id' => (int) $r['id'], 'cells' => $this->cells($args['type'], $r), 'published' => array_key_exists('is_published', $r) ? (bool) $r['is_published'] : null], $rows),
            'headers' => $this->headers($args['type']),
        ]);
    }

    public function newForm(Request $request, Response $response, array $args): Response
    {
        $t = $this->type($args['type']);
        if (!$t || !$t['create']) {
            return $this->notFound($request);
        }

        return $this->form($request, $args['type'], $t, null, ['sort_order' => (string) ($this->nextSort($t)), 'is_published' => '1'], []);
    }

    public function editForm(Request $request, Response $response, array $args): Response
    {
        $t = $this->type($args['type']);
        $row = $t ? $this->find($t, (int) $args['id']) : null;
        if (!$row) {
            return $this->notFound($request);
        }

        return $this->form($request, $args['type'], $t, $row, $this->valuesFromRow($t, $row), []);
    }

    public function save(Request $request, Response $response, array $args): Response
    {
        $t = $this->type($args['type']);
        if (!$t) {
            return $this->notFound($request);
        }
        $row = null;
        if (isset($args['id'])) {
            $row = $this->find($t, (int) $args['id']);
            if (!$row) {
                return $this->notFound($request);
            }
        } elseif (!$t['create']) {
            return $this->notFound($request);
        }

        $body = (array) $request->getParsedBody();
        $in = is_array($body['f'] ?? null) ? $body['f'] : [];
        $errors = [];
        $store = [];   // column => value to write
        $shown = [];   // what to re-display on error

        if ($t['hasKey'] && $row === null) {
            $key = is_string($body['key'] ?? null) ? trim($body['key']) : '';
            $shown['key'] = $key;
            if (!preg_match(self::KEY_PATTERN, $key)) {
                $errors['key'] = 'Use lowercase letters, digits, dot, dash or underscore (up to 100 characters).';
            } elseif ($this->keyExists($t, $key)) {
                $errors['key'] = 'That key is already in use.';
            }
            $store['key'] = $key;
        }

        foreach ($t['fields'] as [$name, , $kind, , $required, $max]) {
            $raw = $in[$name] ?? null;
            if ($kind === 'i18n') {
                $existing = $row !== null && is_string($row[$name] ?? null) ? (json_decode($row[$name], true) ?: []) : [];
                $vals = [];
                foreach ($this->locales as $loc) {
                    $v = is_array($raw) && is_string($raw[$loc] ?? null) ? trim(str_replace("\r\n", "\n", $raw[$loc])) : '';
                    $vals[$loc] = $v;
                    if (mb_strlen($v) > $max) {
                        $errors[$name] = "Keep each version under $max characters.";
                    }
                    if ($v === '') {
                        unset($existing[$loc]);
                    } else {
                        $existing[$loc] = $v;
                    }
                }
                $shown[$name] = $vals;
                if ($required && ($vals[$this->locales[0]] ?? '') === '') {
                    $errors[$name] = 'This field is required.';
                }
                $store[$name] = $existing === [] ? null : json_encode($existing, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            } elseif ($kind === 'choice') {
                $s = is_string($raw) ? trim($raw) : '';
                $shown[$name] = $s;
                if (!array_key_exists($s, $max)) {
                    $errors[$name] = 'Choose one of the options.';
                }
                $store[$name] = $s;
            } elseif ($kind === 'bool') {
                $shown[$name] = $store[$name] = ($raw === '1') ? '1' : '0';
            } else {
                $s = is_string($raw) ? trim($raw) : '';
                $shown[$name] = $s;
                $ok = $kind === 'int' ? preg_match('/^\d{1,6}$/', $s) === 1 : preg_match('/^\d{1,2}(\.\d)?$/', $s) === 1;
                if (!$ok || (float) $s > $max) {
                    $errors[$name] = $kind === 'int' ? "Enter a whole number from 0 to $max." : "Enter a number from 0 to $max with at most one decimal.";
                }
                $store[$name] = $kind === 'int' ? (int) $s : $s;
            }
        }
        if (isset($t['unique']) && !$errors) {
            $cond = implode(' AND ', array_map(fn ($c) => "`$c` = ?", $t['unique']));
            $st = $this->db->prepare('SELECT id FROM ' . $t['table'] . " WHERE $cond" . ($row ? ' AND id <> ?' : ''));
            $st->execute([...array_map(fn ($c) => $store[$c], $t['unique']), ...($row ? [$row['id']] : [])]);
            if ($st->fetchColumn() !== false) {
                $errors[$t['unique'][0]] = 'There is already an entry for this combination. Edit that one instead.';
            }
        }
        if ($t['table'] === 'sugar_targets' && !$errors) {
            foreach ([['min_mgdl', 'max_mgdl'], ['min_mmol', 'max_mmol']] as [$lo, $hi]) {
                if ((float) $store[$lo] > (float) $store[$hi]) {
                    $errors[$hi] = 'The maximum must not be lower than the minimum.';
                }
            }
        }

        if ($errors) {
            return $this->form($request, $args['type'], $t, $row, $shown, $errors, 422);
        }

        if ($row === null) {
            $cols = array_map(fn ($c) => "`$c`", array_keys($store));
            $this->db->prepare('INSERT INTO ' . $t['table'] . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($store), '?')) . ')')
                ->execute(array_values($store));
        } else {
            $sets = implode(', ', array_map(fn ($c) => "`$c` = ?", array_keys($store)));
            $this->db->prepare('UPDATE ' . $t['table'] . " SET $sets WHERE id = ?")->execute([...array_values($store), $row['id']]);
        }
        $this->audit->record((int) $request->getAttribute('staff')['id'], 'content.' . ($row === null ? 'create' : 'update'), $args['type'] . ($row ? ' id=' . $row['id'] : ''));
        $request->getAttribute('session')->flash('success', ucfirst($t['singular']) . ($row === null ? ' added.' : ' saved.') . ' The app picks up the change the next time it syncs.');

        return View::redirect('/admin/content/' . $args['type']);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        $t = $this->type($args['type']);
        $row = $t && $t['delete'] ? $this->find($t, (int) $args['id']) : null;
        if (!$row) {
            return $this->notFound($request);
        }
        $this->db->prepare('DELETE FROM ' . $t['table'] . ' WHERE id = ?')->execute([$row['id']]);
        $this->audit->record((int) $request->getAttribute('staff')['id'], 'content.delete', $args['type'] . ' id=' . $row['id']);
        $request->getAttribute('session')->flash('success', ucfirst($t['singular']) . ' deleted.');
        $to = '/admin/content/' . $args['type'];
        if ($request->getHeaderLine('HX-Request') === 'true') { // an htmx button: a plain 303 would swap the whole page into the old one
            return (new \Slim\Psr7\Response(200))->withHeader('HX-Redirect', View::url($to));
        }

        return View::redirect($to);
    }

    private function form(Request $request, string $slug, array $t, ?array $row, array $values, array $errors, int $status = 200): Response
    {
        return $this->view->render($request, 'content/form.twig', [
            'slug' => $slug, 't' => $t, 'row' => $row, 'values' => $values, 'errors' => $errors,
            'locales' => $this->locales,
            'fields' => array_map(fn ($f) => ['name' => $f[0], 'label' => $f[1], 'kind' => $f[2], 'input' => $f[3], 'required' => $f[4], 'max' => $f[5]], $t['fields']),
        ], $status);
    }

    /** @return array<string,mixed> */
    private function valuesFromRow(array $t, array $row): array
    {
        $v = $t['hasKey'] ? ['key' => $row['key']] : [];
        foreach ($t['fields'] as [$name, , $kind]) {
            $v[$name] = $kind === 'i18n'
                ? (is_string($row[$name] ?? null) ? (json_decode($row[$name], true) ?: []) : [])
                : (string) $row[$name];
        }

        return $v;
    }

    private function headers(string $slug): array
    {
        return match ($slug) {
            'topics' => ['Key', 'Title', 'Order', 'Status'],
            'faqs' => ['Question', 'Order', 'Status'],
            'messages' => ['Group', 'Key', 'Message'],
            'menus' => ['Key', 'Title', 'Order', 'Status'],
            'diet-servings' => ['Pattern', 'Energy', 'Servings', 'Status'],
            'diet-plans' => ['Pattern', 'Energy', 'Plan', 'Order', 'Status'],
            default => ['Key', 'Label', 'mg/dL', 'mmol/L'],
        };
    }

    /** @return list<string> */
    private function cells(string $slug, array $r): array
    {
        $loc = fn (?string $json): string => $json === null ? '' : mb_strimwidth((string) (json_decode($json, true)[$this->locales[0]] ?? ''), 0, 90, '…');
        $status = $r['is_published'] ?? 1 ? 'Published' : 'Hidden';

        return match ($slug) {
            'topics' => [$r['key'], $loc($r['title']), (string) $r['sort_order'], $status],
            'faqs' => [$loc($r['question']), (string) $r['sort_order'], $status],
            'messages' => [$r['group'], $r['key'], $loc($r['text'])],
            'menus' => [$r['key'], $loc($r['title']), (string) $r['sort_order'], $status],
            'diet-servings' => [self::PATTERNS[$r['pattern']] ?? $r['pattern'], $r['energy_kcal'] . ' kcal', $loc($r['body']), $status],
            'diet-plans' => [self::PATTERNS[$r['pattern']] ?? $r['pattern'], $r['energy_kcal'] . ' kcal', $loc($r['title']), (string) $r['sort_order'], $status],
            default => [$r['key'], $loc($r['label']), "{$r['min_mgdl']} – {$r['max_mgdl']}", "{$r['min_mmol']} – {$r['max_mmol']}"],
        };
    }

    private function type(string $slug): ?array
    {
        return self::TYPES[$slug] ?? null;
    }

    private function find(array $t, int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM ' . $t['table'] . ' WHERE id = ?');
        $st->execute([$id]);

        return $st->fetch() ?: null;
    }

    private function keyExists(array $t, string $key): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM ' . $t['table'] . ' WHERE `key` = ?');
        $st->execute([$key]);

        return (bool) $st->fetchColumn();
    }

    private function nextSort(array $t): int
    {
        if (!in_array('sort_order', array_column($t['fields'], 0), true)) {
            return 0;
        }
        return (int) $this->db->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM ' . $t['table'])->fetchColumn();
    }

    private function notFound(Request $request): Response
    {
        return $this->view->render($request, 'error.twig', ['code' => 404, 'message' => 'Not found.'], 404);
    }
}
