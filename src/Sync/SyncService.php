<?php
declare(strict_types=1);

namespace Hip\Sync;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Hip\Crypto\Cipher;
use PDO;
use Throwable;

/**
 * Two-way sync for one user. Push = idempotent upsert by client-generated UUID, newest client_updated_at wins
 * (ties go to the server). Pull = everything changed on the server since the client's cursor, plus rows where
 * the client's push lost, so the client converges. No calculations: values are stored exactly as sent.
 */
final class SyncService
{
    /** Pull overlaps the cursor slightly so a concurrent request that committed late is never missed. */
    private const PULL_OVERLAP_SECONDS = 5;

    public function __construct(private PDO $db, private Cipher $cipher) {}

    /** @param array $d output of SyncValidator */
    public function sync(int $userId, array $d, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $since = $d['last_sync'] ? $d['last_sync']->modify('-' . self::PULL_OVERLAP_SECONDS . ' seconds') : null;

        $this->db->beginTransaction();
        try {
            $weights = $this->push('weight_entries', $userId, $d['weights'], $now, fn ($i) => [
                'weight_kg' => $this->cipher->encrypt($this->numStr($i['weight_kg'])),
                'recorded_at' => $this->sec($i['recorded_at']),
                'utc_offset_minutes' => $i['utc_offset_minutes'],
            ]);
            $readings = $this->push('sugar_readings', $userId, $d['readings'], $now, fn ($i) => [
                'slot' => $i['slot'],
                'value' => $this->cipher->encrypt($this->numStr($i['value'])),
                'unit' => $i['unit'],
                'recorded_at' => $this->sec($i['recorded_at']),
                'utc_offset_minutes' => $i['utc_offset_minutes'],
            ]);
            $activity = $this->push('activity_days', $userId, $d['activity'], $now, fn ($i) => [
                'data' => $this->cipher->encrypt(json_encode($i['values'], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)),
            ], 'day');
            $profileOutcome = $d['profile'] ? $this->pushProfile($userId, $d['profile'], $now) : 'none';

            $result = [
                'server_time' => $this->iso($now),
                'weights' => array_map(fn ($r) => [
                    'uuid' => $r['uuid'],
                    'weight_kg' => (float) $this->cipher->decrypt($r['weight_kg']),
                    'recorded_at' => $this->iso($this->utc($r['recorded_at'])),
                    'utc_offset_minutes' => $r['utc_offset_minutes'] === null ? null : (int) $r['utc_offset_minutes'],
                    'client_updated_at' => $this->iso($this->utc($r['client_updated_at'])),
                    'deleted' => $r['deleted_at'] !== null,
                ], $this->pull('weight_entries', $userId, $since, $weights)),
                'readings' => array_map(fn ($r) => [
                    'uuid' => $r['uuid'],
                    'slot' => $r['slot'],
                    'value' => (float) $this->cipher->decrypt($r['value']),
                    'unit' => $r['unit'],
                    'recorded_at' => $this->iso($this->utc($r['recorded_at'])),
                    'utc_offset_minutes' => $r['utc_offset_minutes'] === null ? null : (int) $r['utc_offset_minutes'],
                    'client_updated_at' => $this->iso($this->utc($r['client_updated_at'])),
                    'deleted' => $r['deleted_at'] !== null,
                ], $this->pull('sugar_readings', $userId, $since, $readings)),
                'activity' => array_map(fn ($r) => [
                    'date' => $r['day'],
                    'values' => json_decode($this->cipher->decrypt($r['data']), true) ?: new \stdClass(),
                    'client_updated_at' => $this->iso($this->utc($r['client_updated_at'])),
                    'deleted' => $r['deleted_at'] !== null,
                ], $this->pull('activity_days', $userId, $since, $activity, 'day')),
                'profile' => $this->pullProfile($userId, $since, $profileOutcome),
                'rejected' => ['weights' => $weights['rejected'], 'readings' => $readings['rejected'], 'activity' => $activity['rejected']],
            ];
            $this->db->commit();

            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array{accepted:list<string>,server_wins:list<string>,rejected:list<string>} */
    private function push(string $table, int $userId, array $items, DateTimeImmutable $now, callable $fields, string $key = 'uuid'): array
    {
        $res = ['accepted' => [], 'server_wins' => [], 'rejected' => []];
        $find = $this->db->prepare("SELECT id, user_id, client_updated_at, deleted_at FROM $table WHERE $key = ? FOR UPDATE");

        foreach ($items as $item) {
            $find->execute([$item[$key]]);
            $existing = $find->fetch() ?: null;

            // A UUID that belongs to someone else is refused without revealing anything about it.
            if ($existing && (int) $existing['user_id'] !== $userId) {
                $res['rejected'][] = $item[$key];
                continue;
            }
            if ($existing && $this->utc($existing['client_updated_at']) >= $item['client_updated_at']) {
                $res['server_wins'][] = $item[$key];
                continue;
            }

            $row = $fields($item) + [
                'client_updated_at' => $this->ms($item['client_updated_at']),
                'server_updated_at' => $this->micro($now),
                'deleted_at' => $item['deleted'] ? ($existing['deleted_at'] ?? $this->sec($now)) : null,
            ];

            if ($existing) {
                $set = implode(', ', array_map(fn ($c) => "$c = ?", array_keys($row)));
                $this->db->prepare("UPDATE $table SET $set WHERE id = ?")->execute([...array_values($row), $existing['id']]);
            } else {
                $row += [$key => $item[$key], 'user_id' => $userId];
                $cols = implode(', ', array_keys($row));
                $marks = implode(', ', array_fill(0, count($row), '?'));
                $this->db->prepare("INSERT INTO $table ($cols) VALUES ($marks)")->execute(array_values($row));
            }
            $res['accepted'][] = $item[$key];
        }

        return $res;
    }

    private function pull(string $table, int $userId, ?DateTimeImmutable $since, array $pushed, string $key = 'uuid'): array
    {
        $params = [$userId];
        // since = null (fresh install) selects everything; server_wins rows are always returned.
        $or = $since ? 'server_updated_at > ?' : '1 = 1';
        if ($since) {
            $params[] = $this->micro($since);
        }
        if ($pushed['server_wins']) {
            $or .= " OR $key IN (" . implode(',', array_fill(0, count($pushed['server_wins']), '?')) . ')';
            array_push($params, ...$pushed['server_wins']);
        }
        $sql = "SELECT * FROM $table WHERE user_id = ? AND ($or)";
        if ($pushed['accepted']) {
            $sql .= " AND $key NOT IN (" . implode(',', array_fill(0, count($pushed['accepted']), '?')) . ')';
            array_push($params, ...$pushed['accepted']);
        }
        $st = $this->db->prepare($sql . ' ORDER BY server_updated_at, id');
        $st->execute($params);

        return $st->fetchAll();
    }

    /** @return 'applied'|'lost' */
    private function pushProfile(int $userId, array $p, DateTimeImmutable $now): string
    {
        $st = $this->db->prepare('SELECT id, client_updated_at FROM profiles WHERE user_id = ? FOR UPDATE');
        $st->execute([$userId]);
        $existing = $st->fetch() ?: null;

        if ($existing && $this->utc($existing['client_updated_at']) >= $p['client_updated_at']) {
            return 'lost';
        }
        $vals = [
            $p['height_cm'] === null ? null : $this->cipher->encrypt($this->numStr($p['height_cm'])),
            $p['pre_pregnancy_weight_kg'] === null ? null : $this->cipher->encrypt($this->numStr($p['pre_pregnancy_weight_kg'])),
            $this->ms($p['client_updated_at']),
            $this->micro($now),
        ];
        if ($existing) {
            $this->db->prepare('UPDATE profiles SET height_cm = ?, pre_pregnancy_weight_kg = ?, client_updated_at = ?, server_updated_at = ? WHERE id = ?')
                ->execute([...$vals, $existing['id']]);
        } else {
            $this->db->prepare('INSERT INTO profiles (height_cm, pre_pregnancy_weight_kg, client_updated_at, server_updated_at, user_id) VALUES (?, ?, ?, ?, ?)')
                ->execute([...$vals, $userId]);
        }

        if ($p['details'] !== []) {
            $this->pushDetails($userId, $p['details'], $now);
        }

        return 'applied';
    }

    /** @param array<string,mixed> $new only the keys the client sent; they are merged into what is stored */
    private function pushDetails(int $userId, array $new, DateTimeImmutable $now): void
    {
        $st = $this->db->prepare('SELECT data FROM profile_details WHERE user_id = ? FOR UPDATE');
        $st->execute([$userId]);
        $row = $st->fetch();
        $old = $row ? (json_decode($this->cipher->decrypt($row['data']), true) ?: []) : [];
        $data = $this->cipher->encrypt(json_encode(array_replace($old, $new), JSON_THROW_ON_ERROR));
        if ($row) {
            $this->db->prepare('UPDATE profile_details SET data = ?, updated_at = ? WHERE user_id = ?')->execute([$data, $this->micro($now), $userId]);
        } else {
            $this->db->prepare('INSERT INTO profile_details (data, updated_at, user_id) VALUES (?, ?, ?)')->execute([$data, $this->micro($now), $userId]);
        }
    }

    /** @return array<string,mixed> */
    private function detailsOf(int $userId): array
    {
        $st = $this->db->prepare('SELECT data FROM profile_details WHERE user_id = ?');
        $st->execute([$userId]);
        $row = $st->fetch();

        return $row ? (json_decode($this->cipher->decrypt($row['data']), true) ?: []) : [];
    }

    private function pullProfile(int $userId, ?DateTimeImmutable $since, string $outcome): ?array
    {
        $st = $this->db->prepare('SELECT * FROM profiles WHERE user_id = ?');
        $st->execute([$userId]);
        $p = $st->fetch();

        // Nothing to send if there is none or the client just wrote it. Otherwise send it when the client's push
        // lost, or when it changed on the server since the cursor (e.g. set from another device).
        if (!$p || $outcome === 'applied') {
            return null;
        }
        if ($outcome !== 'lost' && $since && $this->utc($p['server_updated_at']) <= $since) {
            return null;
        }

        return [
            'height_cm' => $p['height_cm'] === null ? null : (float) $this->cipher->decrypt($p['height_cm']),
            'pre_pregnancy_weight_kg' => $p['pre_pregnancy_weight_kg'] === null ? null : (float) $this->cipher->decrypt($p['pre_pregnancy_weight_kg']),
            'client_updated_at' => $this->iso($this->utc($p['client_updated_at'])),
        ] + $this->detailsOf($userId);
    }

    private function numStr(float $v): string
    {
        return (string) $v;
    }

    private function utc(string $dbValue): DateTimeImmutable
    {
        return new DateTimeImmutable($dbValue, new DateTimeZone('UTC'));
    }

    private function iso(DateTimeInterface $t): string
    {
        return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    private function sec(DateTimeInterface $t): string { return $t->format('Y-m-d H:i:s'); }
    private function ms(DateTimeInterface $t): string { return $t->format('Y-m-d H:i:s.v'); }
    private function micro(DateTimeInterface $t): string { return $t->format('Y-m-d H:i:s.u'); }
}
