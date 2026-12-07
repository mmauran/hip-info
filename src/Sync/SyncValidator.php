<?php
declare(strict_types=1);

namespace Hip\Sync;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Validates and normalises the /sync body. Error keys are field paths ("readings.0.slot"), messages follow
 * Laravel's wording, so the documented error shape is unchanged. Timestamps come out as UTC DateTimeImmutable.
 */
final class SyncValidator
{
    public const MAX_ITEMS = 500;
    private const UNITS = ['mg/dL', 'mmol/L'];

    /** @var array<string,list<string>> */
    private array $errors = [];

    /** @return array{0:array,1:array<string,list<string>>} [clean data, errors] */
    public static function validate(array $b): array
    {
        $v = new self();

        return [$v->run($b), $v->errors];
    }

    private function run(array $b): array
    {
        $out = ['last_sync' => null, 'profile' => null, 'weights' => [], 'readings' => []];

        if (($b['last_sync'] ?? null) !== null) {
            $out['last_sync'] = $this->date($b['last_sync'], 'last_sync');
        }

        if (array_key_exists('profile', $b)) {
            $p = $b['profile'];
            if (!is_array($p) || array_is_list($p) && $p !== []) {
                $this->err('profile', 'The profile field must be an array.');
            } else {
                $out['profile'] = [
                    'height_cm' => $this->num($p['height_cm'] ?? null, 'profile.height_cm', 50, 250, nullable: true),
                    'pre_pregnancy_weight_kg' => $this->num($p['pre_pregnancy_weight_kg'] ?? null, 'profile.pre_pregnancy_weight_kg', 20, 250, nullable: true),
                    'client_updated_at' => $this->date($p['client_updated_at'] ?? null, 'profile.client_updated_at', required: true, millis: true),
                ];
            }
        }

        foreach (['weights', 'readings'] as $list) {
            if (!array_key_exists($list, $b)) {
                continue;
            }
            $items = $b[$list];
            if (!is_array($items) || ($items !== [] && !array_is_list($items))) {
                $this->err($list, "The $list field must be an array.");
                continue;
            }
            if (count($items) > self::MAX_ITEMS) {
                $this->err($list, "The $list field must not have more than " . self::MAX_ITEMS . ' items.');
                continue;
            }
            foreach ($items as $i => $item) {
                $path = "$list.$i";
                if (!is_array($item)) {
                    $this->err($path, "The $path field must be an array.");
                    continue;
                }
                $out[$list][] = $list === 'weights' ? $this->weight($item, $path) : $this->reading($item, $path);
            }
        }

        return $out;
    }

    private function common(array $i, string $path): array
    {
        $uuid = $i['uuid'] ?? null;
        if ($uuid === null || $uuid === '') {
            $this->err("$path.uuid", "The $path.uuid field is required.");
        } elseif (!is_string($uuid) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            $this->err("$path.uuid", "The $path.uuid field must be a valid UUID.");
        }

        $off = $i['utc_offset_minutes'] ?? null;
        if ($off !== null && (!(is_int($off) || (is_string($off) && preg_match('/^-?\d+$/', $off))) || (int) $off < -840 || (int) $off > 840)) {
            $this->err("$path.utc_offset_minutes", "The $path.utc_offset_minutes field must be an integer between -840 and 840.");
        }

        $del = $i['deleted'] ?? false;
        if (!in_array($del, [true, false, 0, 1, '0', '1'], true)) {
            $this->err("$path.deleted", "The $path.deleted field must be true or false.");
        }

        return [
            'uuid' => is_string($uuid) ? strtolower($uuid) : '',
            'recorded_at' => $this->date($i['recorded_at'] ?? null, "$path.recorded_at", required: true),
            'utc_offset_minutes' => $off === null ? null : (int) $off,
            'client_updated_at' => $this->date($i['client_updated_at'] ?? null, "$path.client_updated_at", required: true, millis: true),
            'deleted' => in_array($del, [true, 1, '1'], true),
        ];
    }

    private function weight(array $i, string $path): array
    {
        return $this->common($i, $path) + ['weight_kg' => $this->num($i['weight_kg'] ?? null, "$path.weight_kg", 20, 250)];
    }

    private function reading(array $i, string $path): array
    {
        $slot = $i['slot'] ?? null;
        $slotEnum = is_string($slot) ? GlucoseSlot::tryFrom($slot) : null;
        if ($slot === null || $slot === '') {
            $this->err("$path.slot", "The $path.slot field is required.");
        } elseif (!$slotEnum) {
            $this->err("$path.slot", "The selected $path.slot is invalid.");
        }

        $unit = $i['unit'] ?? null;
        if ($unit === null || $unit === '') {
            $this->err("$path.unit", "The $path.unit field is required.");
        } elseif (!in_array($unit, self::UNITS, true)) {
            $this->err("$path.unit", "The selected $path.unit is invalid.");
        }

        $value = $this->num($i['value'] ?? null, "$path.value", null, null);
        if ($value !== null && $value <= 0) {
            $this->err("$path.value", "The $path.value field must be greater than 0.");
        }

        return $this->common($i, $path) + ['slot' => $slotEnum?->value, 'value' => $value, 'unit' => $unit];
    }

    private function num(mixed $v, string $path, ?float $min, ?float $max, bool $nullable = false): ?float
    {
        if ($v === null || $v === '') {
            if (!$nullable) {
                $this->err($path, "The $path field is required.");
            }

            return null;
        }
        if (is_bool($v) || !is_numeric($v)) {
            $this->err($path, "The $path field must be a number.");

            return null;
        }
        $f = (float) $v;
        if ($min !== null && $max !== null && ($f < $min || $f > $max)) {
            $this->err($path, "The $path field must be between $min and $max.");

            return null;
        }

        return $f;
    }

    private function date(mixed $v, string $path, bool $required = false, bool $millis = false): ?DateTimeImmutable
    {
        if ($v === null || $v === '') {
            if ($required) {
                $this->err($path, "The $path field is required.");
            }

            return null;
        }
        // ISO 8601; a value without an offset is read as UTC.
        if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?\s?(Z|[+-]\d{2}:?\d{2})?$/i', $v)) {
            $this->err($path, "The $path field must be a valid date.");

            return null;
        }
        try {
            $d = (new DateTimeImmutable($v, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            $this->err($path, "The $path field must be a valid date.");

            return null;
        }
        // The column keeps milliseconds; compare at the same precision or a rounded copy could "win" against itself.
        return $millis ? $d->setTime((int) $d->format('H'), (int) $d->format('i'), (int) $d->format('s'), intdiv((int) $d->format('u'), 1000) * 1000) : $d;
    }

    private function err(string $path, string $msg): void
    {
        $this->errors[$path][] = $msg;
    }
}
