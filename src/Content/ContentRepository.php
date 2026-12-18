<?php
declare(strict_types=1);

namespace Hip\Content;

use PDO;

/** Reads the translatable JSON columns ({"en": "...", "si": "..."}) and falls back to the default locale. */
final class ContentRepository
{
    public function __construct(private PDO $db) {}

    /** Cheap change detector for the ETag: newest update time plus row counts (catches deletes). */
    public function fingerprint(): string
    {
        $parts = [];
        foreach (['topics', 'faqs', 'app_messages', 'sugar_targets', 'diet_servings', 'diet_plans', 'menus'] as $t) {
            $r = $this->db->query("SELECT COALESCE(MAX(updated_at), 'none') AS m, COUNT(*) AS c FROM $t")->fetch();
            $parts[] = $r['m'] . '#' . $r['c'];
        }

        return implode('|', $parts);
    }

    public function payload(string $locale, string $fallback, string $etag): array
    {
        $t = static function (?string $json) use ($locale, $fallback): ?string {
            if ($json === null) {
                return null;
            }
            $v = json_decode($json, true, 8, JSON_THROW_ON_ERROR);

            return $v[$locale] ?? $v[$fallback] ?? null;
        };
        $rows = fn (string $sql) => $this->db->query($sql)->fetchAll();

        return [
            'locale' => $locale,
            'version' => $etag,
            'topics' => array_map(fn ($x) => [
                'key' => $x['key'], 'title' => $t($x['title']), 'body_markdown' => $t($x['body']),
            ], $rows('SELECT * FROM topics WHERE is_published = 1 ORDER BY sort_order, id')),
            'faqs' => array_map(fn ($x) => [
                'id' => (int) $x['id'], 'question' => $t($x['question']), 'answer' => $t($x['answer']),
            ], $rows('SELECT * FROM faqs WHERE is_published = 1 ORDER BY sort_order, id')),
            'messages' => array_map(fn ($x) => [
                'key' => $x['key'], 'group' => $x['group'],
                'title' => $t($x['title']), 'text' => $t($x['text']), 'short_text' => $t($x['short_text']),
            ], $rows('SELECT * FROM app_messages ORDER BY `key`')),
            'sugar_targets' => array_map(fn ($x) => [
                'key' => $x['key'], 'label' => $t($x['label']),
                'mg_dl' => ['min' => (int) $x['min_mgdl'], 'max' => (int) $x['max_mgdl']],
                'mmol_l' => ['min' => (float) $x['min_mmol'], 'max' => (float) $x['max_mmol']],
            ], $rows('SELECT * FROM sugar_targets ORDER BY id')),
            'diet_servings' => array_map(fn ($x) => [
                'pattern' => $x['pattern'], 'energy_kcal' => (int) $x['energy_kcal'], 'body_markdown' => $t($x['body']),
            ], $rows('SELECT * FROM diet_servings WHERE is_published = 1 ORDER BY pattern, energy_kcal')),
            'menus' => array_map(fn ($x) => [
                'key' => $x['key'], 'title' => $t($x['title']), 'body_markdown' => $t($x['body']),
            ], $rows('SELECT * FROM menus WHERE is_published = 1 ORDER BY sort_order, id')),
            'diet_plans' => array_map(fn ($x) => [
                'pattern' => $x['pattern'], 'energy_kcal' => (int) $x['energy_kcal'], 'variant' => (int) $x['variant'],
                'title' => $t($x['title']), 'body_markdown' => $t($x['body']),
            ], $rows('SELECT * FROM diet_plans WHERE is_published = 1 ORDER BY pattern, energy_kcal, variant')),
        ];
    }
}
