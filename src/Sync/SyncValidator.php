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
        $out = ['last_sync' => null, 'profile' => null, 'weights' => [], 'readings' => [], 'activity' => []];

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
                    'details' => $this->details($p),
                ];
            }
        }

        foreach (['weights', 'readings', 'activity'] as $list) {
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
                $out[$list][] = match ($list) {
                    'weights' => $this->weight($item, $path),
                    'readings' => $this->reading($item, $path),
                    default => $this->activityDay($item, $path),
                };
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

    public const HIP_METHODS = ['diet', 'activity', 'tablets', 'insulin'];

    /**
     * Optional self-reported details. Only the keys that were sent are returned, so an older app that does not know
     * them cannot wipe what the server already has.
     *
     * @return array<string,mixed>
     */
    private function details(array $p): array
    {
        $d = [];
        if (($p['date_of_birth'] ?? null) !== null) {
            $dob = $this->ymd($p['date_of_birth'], 'profile.date_of_birth');
            if ($dob !== null) {
                $today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                if ($dob < '1940-01-01' || $dob > $today->modify('-10 years')->format('Y-m-d')) {
                    $this->err('profile.date_of_birth', 'The profile.date_of_birth field is not a plausible date of birth.');
                } else {
                    $d['date_of_birth'] = $dob;
                }
            }
        }
        if (($p['gestational_week'] ?? null) !== null) {
            $w = $this->num($p['gestational_week'], 'profile.gestational_week', 1, 45);
            $on = $this->ymd($p['gestational_week_on'] ?? null, 'profile.gestational_week_on');
            if ($w !== null && $w != floor($w)) {
                $this->err('profile.gestational_week', 'The profile.gestational_week field must be a whole number.');
            } elseif ($w !== null && $on !== null) {
                $d['gestational_week'] = (int) $w;
                $d['gestational_week_on'] = $on;
            }
        }
        if (array_key_exists('hip_methods', $p) && $p['hip_methods'] !== null) {
            $m = $p['hip_methods'];
            if (!is_array($m) || ($m !== [] && !array_is_list($m)) || array_diff($m, self::HIP_METHODS) !== []) {
                $this->err('profile.hip_methods', 'The selected profile.hip_methods is invalid.');
            } else {
                $d['hip_methods'] = array_values(array_unique($m));
            }
        }

        return $d;
    }

    private function ymd(mixed $v, string $path): ?string
    {
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $this->err($path, "The $path field must be a valid date.");

            return null;
        }

        return $v;
    }

    /** The activities of the app's Stay Active log (keys are fixed by the app) and the limits of one day. */
    public const ACTIVITIES = ['walking_exercise', 'yoga', 'breathing', 'arm_exercise', 'cleaning', 'kitchen', 'gardening', 'child_care', 'walking_daily', 'resting', 'sleeping'];
    private const EFFORT_FIELDS = ['light', 'moderate', 'vigorous', 'minutes'];

    /** One calendar day of activity. Identified by its date; a deleted day carries no values. */
    private function activityDay(array $i, string $path): array
    {
        $date = $this->ymd($i['date'] ?? null, "$path.date");
        if ($date === null && !isset($this->errors["$path.date"])) {
            $this->err("$path.date", "The $path.date field is required.");
        }

        $del = $i['deleted'] ?? false;
        if (!in_array($del, [true, false, 0, 1, '0', '1'], true)) {
            $this->err("$path.deleted", "The $path.deleted field must be true or false.");
        }

        $values = [];
        $raw = $i['values'] ?? [];
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $this->err("$path.values", "The $path.values field must be an object.");
            $raw = [];
        }
        $total = 0;
        foreach ($raw as $key => $v) {
            if (!in_array($key, self::ACTIVITIES, true)) {
                $this->err("$path.values.$key", "The selected $path.values.$key is invalid.");
                continue;
            }
            if (!is_array($v)) {
                $this->err("$path.values.$key", "The $path.values.$key field must be an object.");
                continue;
            }
            $clean = [];
            foreach (self::EFFORT_FIELDS as $f) {
                $n = $this->num($v[$f] ?? 0, "$path.values.$key.$f", 0, 1440, nullable: true) ?? 0.0;
                if ($n !== floor($n)) {
                    $this->err("$path.values.$key.$f", "The $path.values.$key.$f field must be an integer.");
                }
                $clean[$f] = (int) $n;
            }
            $total += array_sum($clean);
            $values[$key] = $clean;
        }
        if ($total > 1440) {
            $this->err("$path.values", "The $path.values field must not add up to more than 1440 minutes.");
        }

        return [
            'day' => $date,
            'values' => in_array($del, [true, 1, '1'], true) ? [] : $values,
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
