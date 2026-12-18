<?php
declare(strict_types=1);

namespace Hip\Research;

use Hip\Sync\GlucoseSlot;

/** The study's calculation rules (docs/API.md "Rules the app implements"). Pure functions, so the app and the export agree. */
final class Metrics
{
    /**
     * @param array<string,array{mg_dl:array{0:float,1:float},mmol_l:array{0:float,1:float}}> $targets by target key
     * @return ''|'below'|'within'|'above' '' = this slot has no target range
     */
    public static function glucoseStatus(string $slot, float $value, string $unit, array $targets): string
    {
        $key = GlucoseSlot::tryFrom($slot)?->targetKey();
        if ($key === null || !isset($targets[$key])) {
            return '';
        }
        // The range for the unit the value was ENTERED in. Never convert units to compare.
        [$min, $max] = $unit === 'mg/dL' ? $targets[$key]['mg_dl'] : $targets[$key]['mmol_l'];

        return $value < $min ? 'below' : ($value > $max ? 'above' : 'within');
    }

    /** BMI rounded to one decimal, or null when an input is missing or implausible. */
    public static function bmi(?float $heightCm, ?float $weightKg): ?float
    {
        if ($heightCm === null || $weightKg === null || $heightCm <= 0 || $weightKg <= 0) {
            return null;
        }
        $m = $heightCm / 100;

        return round($weightKg / ($m * $m), 1);
    }

    public static function bmiCategory(?float $bmi): string
    {
        return match (true) {
            $bmi === null => '',
            $bmi < 18.5 => 'underweight',
            $bmi < 23.0 => 'normal',
            $bmi < 27.5 => 'overweight',
            default => 'obese',
        };
    }

    /** Current weight minus pre-pregnancy weight, to 0.1 kg. Positive = gained. */
    public static function weightGain(?float $preKg, float $currentKg): ?float
    {
        return $preKg === null ? null : round($currentKg - $preKg, 1);
    }

    /** Local wall-clock time of a UTC "Y-m-d H:i:s" value, or '' when the device offset is unknown. */
    public static function localTime(string $utc, ?int $offsetMinutes): string
    {
        if ($offsetMinutes === null) {
            return '';
        }

        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->modify(($offsetMinutes >= 0 ? '+' : '') . $offsetMinutes . ' minutes')->format('Y-m-d H:i:s');
    }

    public static function iso(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }
}
