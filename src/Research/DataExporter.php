<?php
declare(strict_types=1);

namespace Hip\Research;

use Generator;
use Hip\Crypto\Cipher;
use PDO;

/**
 * Reads participants' synced data for researchers. Values are decrypted here and participants appear only by their
 * 6-digit username (no names), so exports are pseudonymised. Deleted entries (tombstones) are never included.
 *
 * Filters: from / to = UTC dates (inclusive) on the measurement time; participant = a 6-digit username.
 *
 * @phpstan-type Filters array{from?:?string,to?:?string,participant?:?string}
 */
final class DataExporter
{
    public const KINDS = ['participants', 'readings', 'weights'];

    public function __construct(private PDO $db, private Cipher $cipher) {}

    /** @return list<string> */
    public static function header(string $kind): array
    {
        return match ($kind) {
            'readings' => ['participant', 'reading_id', 'slot', 'value', 'unit', 'status', 'recorded_at_utc', 'utc_offset_minutes', 'recorded_at_local'],
            'weights' => ['participant', 'weight_id', 'weight_kg', 'recorded_at_utc', 'utc_offset_minutes', 'recorded_at_local', 'pre_pregnancy_weight_kg', 'weight_gain_kg'],
            default => ['participant', 'active', 'enrolled_utc', 'height_cm', 'pre_pregnancy_weight_kg', 'bmi', 'bmi_category', 'readings_count', 'weights_count', 'last_reading_utc'],
        };
    }

    /** @param Filters $f  @return Generator<int,list<scalar|null>> */
    public function rows(string $kind, array $f): Generator
    {
        yield from match ($kind) {
            'readings' => $this->readings($f),
            'weights' => $this->weights($f),
            default => $this->participants($f),
        };
    }

    /** @param Filters $f  @return Generator<int,list<scalar|null>> */
    private function readings(array $f): Generator
    {
        $targets = $this->targets();
        foreach ($this->query('sugar_readings', 'r', 'recorded_at', $f) as $r) {
            $value = (float) $this->cipher->decrypt($r['value']);
            $off = $r['utc_offset_minutes'] === null ? null : (int) $r['utc_offset_minutes'];
            yield [
                $r['username'], $r['uuid'], $r['slot'], $value, $r['unit'],
                Metrics::glucoseStatus($r['slot'], $value, $r['unit'], $targets),
                Metrics::iso($r['recorded_at']), $off, Metrics::localTime($r['recorded_at'], $off),
            ];
        }
    }

    /** @param Filters $f  @return Generator<int,list<scalar|null>> */
    private function weights(array $f): Generator
    {
        $pre = [];
        foreach ($this->db->query('SELECT user_id, pre_pregnancy_weight_kg FROM profiles WHERE pre_pregnancy_weight_kg IS NOT NULL') as $p) {
            $pre[(int) $p['user_id']] = (float) $this->cipher->decrypt($p['pre_pregnancy_weight_kg']);
        }
        foreach ($this->query('weight_entries', 'r', 'recorded_at', $f) as $r) {
            $kg = (float) $this->cipher->decrypt($r['weight_kg']);
            $off = $r['utc_offset_minutes'] === null ? null : (int) $r['utc_offset_minutes'];
            $preKg = $pre[(int) $r['user_id']] ?? null;
            yield [
                $r['username'], $r['uuid'], $kg, Metrics::iso($r['recorded_at']), $off, Metrics::localTime($r['recorded_at'], $off),
                $preKg, Metrics::weightGain($preKg, $kg),
            ];
        }
    }

    /** One row per participant. Only the participant filter applies (dates do not make sense here). @param Filters $f */
    private function participants(array $f): Generator
    {
        $sql = "SELECT u.id, u.username, u.is_active, u.created_at,
                  (SELECT COUNT(*) FROM sugar_readings s WHERE s.user_id = u.id AND s.deleted_at IS NULL) AS readings_count,
                  (SELECT COUNT(*) FROM weight_entries w WHERE w.user_id = u.id AND w.deleted_at IS NULL) AS weights_count,
                  (SELECT MAX(s.recorded_at) FROM sugar_readings s WHERE s.user_id = u.id AND s.deleted_at IS NULL) AS last_reading
                FROM users u WHERE u.role = 'user'" . (($f['participant'] ?? null) ? ' AND u.username = ?' : '') . ' ORDER BY u.username';
        $st = $this->db->prepare($sql);
        $st->execute(($f['participant'] ?? null) ? [$f['participant']] : []);
        $profiles = $this->db->prepare('SELECT height_cm, pre_pregnancy_weight_kg FROM profiles WHERE user_id = ?');
        foreach ($st as $u) {
            $profiles->execute([$u['id']]);
            [$h, $w] = $this->profileValues($profiles->fetch() ?: []);
            $bmi = Metrics::bmi($h, $w);
            yield [
                $u['username'], (int) $u['is_active'], Metrics::iso($u['created_at']), $h, $w, $bmi, Metrics::bmiCategory($bmi),
                (int) $u['readings_count'], (int) $u['weights_count'], $u['last_reading'] === null ? null : Metrics::iso($u['last_reading']),
            ];
        }
    }

    /** One participant's profile for the admin page: height, pre-pregnancy weight, BMI and category. */
    public function profileOf(int $userId): array
    {
        $st = $this->db->prepare('SELECT height_cm, pre_pregnancy_weight_kg, client_updated_at FROM profiles WHERE user_id = ?');
        $st->execute([$userId]);
        $row = $st->fetch() ?: [];
        [$h, $w] = $this->profileValues($row);
        $bmi = Metrics::bmi($h, $w);

        return ['height_cm' => $h, 'pre_weight_kg' => $w, 'bmi' => $bmi, 'bmi_category' => Metrics::bmiCategory($bmi), 'updated' => $row['client_updated_at'] ?? null];
    }

    /** @return list<array<string,mixed>> newest first, decrypted, for the participant page */
    public function readingsOf(int $userId, int $limit): array
    {
        $targets = $this->targets();
        $st = $this->db->prepare('SELECT * FROM sugar_readings WHERE user_id = ? AND deleted_at IS NULL ORDER BY recorded_at DESC, id DESC LIMIT ' . $limit);
        $st->execute([$userId]);
        $out = [];
        foreach ($st as $r) {
            $v = (float) $this->cipher->decrypt($r['value']);
            $off = $r['utc_offset_minutes'] === null ? null : (int) $r['utc_offset_minutes'];
            $out[] = ['slot' => $r['slot'], 'value' => $v, 'unit' => $r['unit'], 'status' => Metrics::glucoseStatus($r['slot'], $v, $r['unit'], $targets),
                'utc' => Metrics::iso($r['recorded_at']), 'local' => Metrics::localTime($r['recorded_at'], $off)];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> newest first */
    public function weightsOf(int $userId, ?float $preKg): array
    {
        $st = $this->db->prepare('SELECT * FROM weight_entries WHERE user_id = ? AND deleted_at IS NULL ORDER BY recorded_at DESC, id DESC');
        $st->execute([$userId]);
        $out = [];
        foreach ($st as $r) {
            $kg = (float) $this->cipher->decrypt($r['weight_kg']);
            $off = $r['utc_offset_minutes'] === null ? null : (int) $r['utc_offset_minutes'];
            $out[] = ['kg' => $kg, 'gain' => Metrics::weightGain($preKg, $kg), 'utc' => Metrics::iso($r['recorded_at']), 'local' => Metrics::localTime($r['recorded_at'], $off)];
        }

        return $out;
    }

    /** @param array<string,mixed> $row @return array{0:?float,1:?float} */
    private function profileValues(array $row): array
    {
        return [
            isset($row['height_cm']) ? (float) $this->cipher->decrypt($row['height_cm']) : null,
            isset($row['pre_pregnancy_weight_kg']) ? (float) $this->cipher->decrypt($row['pre_pregnancy_weight_kg']) : null,
        ];
    }

    /** @return array<string,array{mg_dl:array{0:float,1:float},mmol_l:array{0:float,1:float}}> */
    private function targets(): array
    {
        $t = [];
        foreach ($this->db->query('SELECT `key`, min_mgdl, max_mgdl, min_mmol, max_mmol FROM sugar_targets') as $r) {
            $t[$r['key']] = ['mg_dl' => [(float) $r['min_mgdl'], (float) $r['max_mgdl']], 'mmol_l' => [(float) $r['min_mmol'], (float) $r['max_mmol']]];
        }

        return $t;
    }

    /** @param Filters $f  @return Generator<int,array<string,mixed>> */
    private function query(string $table, string $a, string $timeCol, array $f): Generator
    {
        $where = ["$a.deleted_at IS NULL"];
        $params = [];
        if (!empty($f['from'])) { $where[] = "$a.$timeCol >= ?"; $params[] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to'])) { $where[] = "$a.$timeCol < DATE_ADD(?, INTERVAL 1 DAY)"; $params[] = $f['to'] . ' 00:00:00'; }
        if (!empty($f['participant'])) { $where[] = 'u.username = ?'; $params[] = $f['participant']; }
        $st = $this->db->prepare("SELECT $a.*, u.username FROM $table $a JOIN users u ON u.id = $a.user_id WHERE " . implode(' AND ', $where) . " ORDER BY u.username, $a.$timeCol, $a.id");
        $st->execute($params);
        foreach ($st as $row) {
            yield $row;
        }
    }
}
