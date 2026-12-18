<?php
declare(strict_types=1);

namespace Hip\Content;

use PDO;

/**
 * Loads db/seed/content.json (translatable values keyed by locale). Safe to re-run: existing rows, which an admin may
 * have edited, are left alone unless $overwrite is true. FAQs have no natural key, so they are only seeded into an empty table.
 */
final class ContentSeeder
{
    public function __construct(private PDO $db) {}

    /** @return array<string,int> rows written per table */
    public function seed(string $file, bool $overwrite = false): array
    {
        $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        $j = static fn (?array $v): ?string => $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $n = ['topics' => 0, 'faqs' => 0, 'app_messages' => 0, 'sugar_targets' => 0, 'diet_servings' => 0, 'diet_plans' => 0, 'menus' => 0];

        $this->db->beginTransaction();
        try {
            foreach ($data['topics'] ?? [] as $r) {
                $n['topics'] += $this->upsert('topics', $r['key'], ['title' => $j($r['title']), 'body' => $j($r['body']), 'sort_order' => $r['sort_order']], $overwrite);
            }
            foreach ($data['messages'] ?? [] as $r) {
                $n['app_messages'] += $this->upsert('app_messages', $r['key'], ['group' => $r['group'], 'title' => $j($r['title'] ?? null), 'text' => $j($r['text']), 'short_text' => $j($r['short_text'] ?? null)], $overwrite);
            }
            foreach ($data['sugar_targets'] ?? [] as $r) {
                $n['sugar_targets'] += $this->upsert('sugar_targets', $r['key'], [
                    'label' => $j($r['label']), 'min_mgdl' => $r['min_mgdl'], 'max_mgdl' => $r['max_mgdl'], 'min_mmol' => $r['min_mmol'], 'max_mmol' => $r['max_mmol'],
                ], $overwrite);
            }
            foreach ($data['menus'] ?? [] as $r) {
                $n['menus'] += $this->upsert('menus', $r['key'], ['title' => $j($r['title']), 'body' => $j($r['body']), 'sort_order' => $r['sort_order']], $overwrite);
            }
            foreach ($data['diet_servings'] ?? [] as $r) {
                $n['diet_servings'] += $this->upsertBy('diet_servings', ['pattern' => $r['pattern'], 'energy_kcal' => $r['energy_kcal']], ['body' => $j($r['body'])], $overwrite);
            }
            foreach ($data['diet_plans'] ?? [] as $r) {
                $n['diet_plans'] += $this->upsertBy('diet_plans', ['pattern' => $r['pattern'], 'energy_kcal' => $r['energy_kcal'], 'variant' => $r['variant']],
                    ['title' => $j($r['title']), 'body' => $j($r['body']), 'sort_order' => $r['sort_order']], $overwrite);
            }
            if ((int) $this->db->query('SELECT COUNT(*) FROM faqs')->fetchColumn() === 0) {
                $st = $this->db->prepare('INSERT INTO faqs (question, answer, sort_order) VALUES (?, ?, ?)');
                foreach ($data['faqs'] ?? [] as $r) {
                    $st->execute([$j($r['question']), $j($r['answer']), $r['sort_order']]);
                    $n['faqs']++;
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $n;
    }

    /** Like upsert() for rows identified by several columns instead of a `key`. @param array<string,mixed> $where @param array<string,mixed> $cols */
    private function upsertBy(string $table, array $where, array $cols, bool $overwrite): int
    {
        $cond = implode(' AND ', array_map(fn ($c) => "`$c` = ?", array_keys($where)));
        $st = $this->db->prepare("SELECT id FROM $table WHERE $cond");
        $st->execute(array_values($where));
        $id = $st->fetchColumn();
        if ($id === false) {
            $all = $where + $cols;
            $names = array_map(fn ($c) => "`$c`", array_keys($all));
            $this->db->prepare("INSERT INTO $table (" . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($all), '?')) . ')')->execute(array_values($all));

            return 1;
        }
        if (!$overwrite) {
            return 0;
        }
        $sets = implode(', ', array_map(fn ($c) => "`$c` = ?", array_keys($cols)));
        $this->db->prepare("UPDATE $table SET $sets WHERE id = ?")->execute([...array_values($cols), $id]);

        return 1;
    }

    /** @param array<string,mixed> $cols */
    private function upsert(string $table, string $key, array $cols, bool $overwrite): int
    {
        $st = $this->db->prepare("SELECT id FROM $table WHERE `key` = ?");
        $st->execute([$key]);
        $id = $st->fetchColumn();
        if ($id === false) {
            $names = array_map(fn ($c) => "`$c`", ['key', ...array_keys($cols)]);
            $this->db->prepare("INSERT INTO $table (" . implode(', ', $names) . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')')
                ->execute([$key, ...array_values($cols)]);

            return 1;
        }
        if (!$overwrite) {
            return 0;
        }
        $sets = implode(', ', array_map(fn ($c) => "`$c` = ?", array_keys($cols)));
        $this->db->prepare("UPDATE $table SET $sets WHERE id = ?")->execute([...array_values($cols), $id]);

        return 1;
    }
}
