<?php
declare(strict_types=1);

namespace Hip\Research;

use DateTimeImmutable;
use DateTimeZone;
use Hip\Crypto\Cipher;
use Hip\Sync\GlucoseSlot;
use PDO;

/**
 * Numbers for the admin dashboard. Everything is aggregated: no participant is identifiable here.
 * Status shares need the values, which are encrypted, so they are decrypted in PHP (fine for a study-sized dataset).
 */
final class DashboardStats
{
    public const DAYS = 30;

    public function __construct(private PDO $db, private Cipher $cipher) {}

    /** @return array<string,mixed> */
    public function compute(DateTimeImmutable $now): array
    {
        $today = $now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        $from = $today->modify('-' . (self::DAYS - 1) . ' days');

        $one = fn (string $sql, array $p = []) => (function () use ($sql, $p) { $st = $this->db->prepare($sql); $st->execute($p); return (int) $st->fetchColumn(); })();
        $perDay = [];
        $st = $this->db->prepare('SELECT DATE(recorded_at) AS d, COUNT(*) AS c FROM sugar_readings WHERE deleted_at IS NULL AND recorded_at >= ? GROUP BY d');
        $st->execute([$from->format('Y-m-d H:i:s')]);
        foreach ($st as $r) {
            $perDay[$r['d']] = (int) $r['c'];
        }
        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = $from->modify("+$i days");
            $days[] = ['date' => $d->format('Y-m-d'), 'label' => $d->format('j M'), 'count' => $perDay[$d->format('Y-m-d')] ?? 0];
        }

        [$status, $withinTotal, $judged] = $this->status();
        $activity = $this->activity($today, $from);

        return [
            'participants' => $one("SELECT COUNT(*) FROM users WHERE role = 'user'"),
            'active_participants' => $one("SELECT COUNT(*) FROM users WHERE role = 'user' AND is_active = 1"),
            'recording_recently' => $one('SELECT COUNT(DISTINCT user_id) FROM sugar_readings WHERE deleted_at IS NULL AND recorded_at >= ?', [$today->modify('-6 days')->format('Y-m-d H:i:s')]),
            'readings' => $one('SELECT COUNT(*) FROM sugar_readings WHERE deleted_at IS NULL'),
            'weights' => $one('SELECT COUNT(*) FROM weight_entries WHERE deleted_at IS NULL'),
            'readings_30d' => array_sum(array_column($days, 'count')),
            'within_pct' => $judged > 0 ? (int) round(100 * $withinTotal / $judged) : null,
            'days' => $days,
            'status' => $status,
            'bmi' => $this->bmi(),
            'activity' => $activity,
        ];
    }

    /**
     * Stay Active, aggregated: how many participants log per day, which activities are used, and the average
     * moderate + vigorous minutes per logged day. Emptied days (tombstones) and days with no minutes do not count.
     * @return array<string,mixed>
     */
    private function activity(DateTimeImmutable $today, DateTimeImmutable $from): array
    {
        $exporter = new DataExporter($this->db, $this->cipher);
        $perDay = [];
        $users30 = [];
        $users7 = [];
        $uses = array_fill_keys(array_keys(DataExporter::ACTIVITY_CATEGORY), 0);
        $logged = $active = $loggedDays = 0;
        $week = $today->modify('-6 days')->format('Y-m-d');
        $st = $this->db->prepare('SELECT user_id, day, data FROM activity_days WHERE deleted_at IS NULL AND day >= ?');
        $st->execute([$from->format('Y-m-d')]);
        foreach ($st as $r) {
            $v = $exporter->dayValues($r['data']);
            if ($v === []) {
                continue;
            }
            $perDay[$r['day']][$r['user_id']] = true;
            $users30[$r['user_id']] = true;
            if ($r['day'] >= $week) {
                $users7[$r['user_id']] = true;
            }
            foreach (array_keys($v) as $k) {
                if (isset($uses[$k])) {
                    $uses[$k]++;
                }
            }
            $loggedDays++;
            $active += array_sum(array_column($v, 'moderate')) + array_sum(array_column($v, 'vigorous'));
        }
        $days = [];
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = $from->modify("+$i days");
            $days[] = ['date' => $d->format('Y-m-d'), 'label' => $d->format('j M'), 'count' => count($perDay[$d->format('Y-m-d')] ?? [])];
        }
        $rows = [];
        foreach ($uses as $key => $n) {
            $rows[] = ['label' => ucfirst(str_replace('_', ' ', $key)), 'value' => $n];
        }
        usort($rows, fn ($a, $b) => $b['value'] <=> $a['value']);

        return [
            'days' => $days, 'uses' => $rows, 'logged_days' => $loggedDays,
            'participants_7d' => count($users7), 'participants_30d' => count($users30),
            'avg_active_minutes' => $loggedDays > 0 ? (int) round($active / $loggedDays) : null,
        ];
    }

    /**
     * Within / above / below share for fasting, 1 h and 2 h after meals (the slots that have a target).
     * @return array{0:list<array{label:string,within:int,above:int,below:int}>,1:int,2:int}
     */
    private function status(): array
    {
        $targets = [];
        foreach ($this->db->query('SELECT `key`, min_mgdl, max_mgdl, min_mmol, max_mmol FROM sugar_targets') as $r) {
            $targets[$r['key']] = ['mg_dl' => [(float) $r['min_mgdl'], (float) $r['max_mgdl']], 'mmol_l' => [(float) $r['min_mmol'], (float) $r['max_mmol']]];
        }
        $groups = ['fasting' => 'Fasting', 'post_1h' => '1 hour after meals', 'post_2h' => '2 hours after meals'];
        $count = array_fill_keys(array_keys($groups), ['within' => 0, 'above' => 0, 'below' => 0]);

        foreach ($this->db->query('SELECT slot, value, unit FROM sugar_readings WHERE deleted_at IS NULL') as $r) {
            $key = GlucoseSlot::tryFrom($r['slot'])?->targetKey();
            $s = Metrics::glucoseStatus($r['slot'], (float) $this->cipher->decrypt($r['value']), $r['unit'], $targets);
            if ($key !== null && $s !== '') {
                $count[$key][$s]++;
            }
        }
        $rows = [];
        $within = $judged = 0;
        foreach ($groups as $key => $label) {
            $rows[] = ['label' => $label] + $count[$key];
            $within += $count[$key]['within'];
            $judged += array_sum($count[$key]);
        }

        return [$rows, $within, $judged];
    }

    /** @return list<array{label:string,value:int}> pre-pregnancy BMI categories */
    private function bmi(): array
    {
        $n = ['underweight' => 0, 'normal' => 0, 'overweight' => 0, 'obese' => 0];
        foreach ($this->db->query('SELECT height_cm, pre_pregnancy_weight_kg FROM profiles WHERE height_cm IS NOT NULL AND pre_pregnancy_weight_kg IS NOT NULL') as $p) {
            $c = Metrics::bmiCategory(Metrics::bmi((float) $this->cipher->decrypt($p['height_cm']), (float) $this->cipher->decrypt($p['pre_pregnancy_weight_kg'])));
            if ($c !== '') {
                $n[$c]++;
            }
        }

        return [
            ['label' => 'Underweight (< 18.5)', 'value' => $n['underweight']],
            ['label' => 'Normal (18.5–24.9)', 'value' => $n['normal']],
            ['label' => 'Overweight (25–29.9)', 'value' => $n['overweight']],
            ['label' => 'Obese (≥ 30)', 'value' => $n['obese']],
        ];
    }
}
