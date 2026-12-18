<?php
declare(strict_types=1);

namespace Hip\Tests;

final class SyncTest extends ApiTestCase
{
    private const W1 = '0b8f5d52-5f0e-4a58-9a52-3c1b2d9d6e11';
    private const R1 = '7c3a1f0e-8f1d-4f6e-9b1c-5d2e8a4b7c90';

    private function weight(string $uuid = self::W1, float $kg = 64.0, string $updated = '2026-11-14T01:00:00.000Z', bool $deleted = false): array
    {
        return ['uuid' => $uuid, 'weight_kg' => $kg, 'recorded_at' => '2026-11-14T06:30:00+05:30', 'utc_offset_minutes' => 330, 'client_updated_at' => $updated, 'deleted' => $deleted];
    }

    private function reading(string $uuid = self::R1, float $v = 5.3, string $updated = '2026-11-14T00:30:00.000Z', string $unit = 'mmol/L'): array
    {
        return ['uuid' => $uuid, 'slot' => 'fasting', 'value' => $v, 'unit' => $unit, 'recorded_at' => '2026-11-14T00:30:00Z', 'utc_offset_minutes' => 330, 'client_updated_at' => $updated];
    }

    private function sync(array $payload, ?array $auth = null): array
    {
        $r = $this->call('POST', '/api/v1/sync', $payload, $auth ?? $this->auth());
        $this->assertSame(200, $r->getStatusCode(), (string) $r->getBody());

        return $this->body($r);
    }

    public function testRequiresToken(): void
    {
        $this->assertSame(401, $this->call('POST', '/api/v1/sync', [])->getStatusCode());
    }

    public function testEmptyBodyIsAJustPull(): void
    {
        $b = $this->sync([]);
        $this->assertSame([], $b['weights']);
        $this->assertSame([], $b['readings']);
        $this->assertNull($b['profile']);
        $this->assertSame(['weights' => [], 'readings' => [], 'activity' => []], $b['rejected']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $b['server_time']);
    }

    public function testPushIsNotEchoedAndPullReturnsItOnAnotherDevice(): void
    {
        $auth = $this->auth();
        $b = $this->sync(['weights' => [$this->weight()], 'readings' => [$this->reading()]], $auth);
        $this->assertSame([], $b['weights']);
        $this->assertSame([], $b['readings']);

        $fresh = $this->sync([], $auth); // last_sync null = fresh install, everything comes back
        $this->assertCount(1, $fresh['weights']);
        $w = $fresh['weights'][0];
        $this->assertSame(self::W1, $w['uuid']);
        $this->assertEquals(64.0, $w['weight_kg']);
        $this->assertSame('2026-11-14T01:00:00.000Z', $w['recorded_at']); // +05:30 converted to UTC
        $this->assertSame(330, $w['utc_offset_minutes']);
        $this->assertFalse($w['deleted']);
        $this->assertEquals(['mmol/L', 5.3, 'fasting'], [$fresh['readings'][0]['unit'], $fresh['readings'][0]['value'], $fresh['readings'][0]['slot']]);
    }

    public function testPushIsIdempotent(): void
    {
        $auth = $this->auth();
        $this->sync(['weights' => [$this->weight()]], $auth);
        $b = $this->sync(['weights' => [$this->weight()]], $auth); // same entry, same time: server copy kept
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM weight_entries')->fetchColumn());
        $this->assertCount(1, $b['weights']); // tie goes to the server, so it comes back to be overwritten locally
    }

    public function testNewestEditWinsAndLosingPushIsCorrected(): void
    {
        $auth = $this->auth();
        $this->sync(['weights' => [$this->weight(kg: 64.0, updated: '2026-11-14T02:00:00.000Z')]], $auth);

        $lost = $this->sync(['weights' => [$this->weight(kg: 70.0, updated: '2026-11-14T01:00:00.000Z')]], $auth);
        $this->assertEquals(64.0, $lost['weights'][0]['weight_kg']); // server version returned

        $won = $this->sync(['weights' => [$this->weight(kg: 66.5, updated: '2026-11-14T03:00:00.000Z')]], $auth);
        $this->assertSame([], $won['weights']);
        $this->assertEquals(66.5, $this->sync([], $auth)['weights'][0]['weight_kg']);
    }

    public function testMillisecondPrecisionDecidesConflicts(): void
    {
        $auth = $this->auth();
        $this->sync(['weights' => [$this->weight(kg: 64.0, updated: '2026-11-14T02:00:00.123Z')]], $auth);
        $b = $this->sync(['weights' => [$this->weight(kg: 65.0, updated: '2026-11-14T02:00:00.124Z')]], $auth);
        $this->assertSame([], $b['weights']); // 1 ms newer wins
    }

    public function testDeleteIsATombstoneThatReachesOtherDevices(): void
    {
        $auth = $this->auth();
        $this->sync(['readings' => [$this->reading()]], $auth);
        $this->sync(['readings' => [$this->reading(updated: '2026-11-14T05:00:00.000Z') + ['deleted' => true]]], $auth);

        $this->assertNotNull($this->db->query('SELECT deleted_at FROM sugar_readings')->fetchColumn());
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM sugar_readings')->fetchColumn()); // never hard-deleted
        $this->assertTrue($this->sync([], $auth)['readings'][0]['deleted']);
    }

    public function testPullOnlyReturnsChangesSinceCursor(): void
    {
        $auth = $this->auth();
        $this->sync(['weights' => [$this->weight()]], $auth);
        sleep(6); // longer than the deliberate 5 s overlap before the cursor
        $cursor = $this->sync([], $auth)['server_time'];
        sleep(1);
        $this->sync(['weights' => [$this->weight('11111111-1111-4111-8111-111111111111')]], $this->auth());

        $b = $this->sync(['last_sync' => $cursor], $auth);
        $this->assertSame(['11111111-1111-4111-8111-111111111111'], array_column($b['weights'], 'uuid'));
    }

    public function testPullOverlapReturnsRecentlyWrittenItemsAgain(): void
    {
        $auth = $this->auth();
        $first = $this->sync(['weights' => [$this->weight()]], $auth);
        // Written at the cursor time itself: inside the 5 s safety margin, so it is sent again (clients apply by uuid).
        $this->assertSame([self::W1], array_column($this->sync(['last_sync' => $first['server_time']], $auth)['weights'], 'uuid'));
    }

    public function testAnotherUsersUuidIsRejectedAndUntouched(): void
    {
        $this->makeUser('Other', '654321', '4321');
        $this->sync(['weights' => [$this->weight(kg: 64.0)]], $this->auth());

        $b = $this->sync(['weights' => [$this->weight(kg: 99.0, updated: '2026-12-01T00:00:00.000Z')]], $this->auth('654321', '4321'));
        $this->assertSame([self::W1], $b['rejected']['weights']);
        $this->assertSame([], $b['weights']); // nothing about the other user's row leaks

        $this->assertEquals(64.0, $this->sync([], $this->auth())['weights'][0]['weight_kg']);
    }

    public function testUsersOnlySeeTheirOwnData(): void
    {
        $this->makeUser('Other', '654321', '4321');
        $this->sync(['readings' => [$this->reading()]], $this->auth());
        $this->assertSame([], $this->sync([], $this->auth('654321', '4321'))['readings']);
    }

    public function testValuesAreEncryptedAtRest(): void
    {
        $this->sync(['weights' => [$this->weight(kg: 64.0)], 'readings' => [$this->reading(v: 5.3)],
            'profile' => ['height_cm' => 158, 'pre_pregnancy_weight_kg' => 61.5, 'client_updated_at' => '2026-11-01T06:00:00.000Z']]);
        foreach ([['weight_entries', 'weight_kg'], ['sugar_readings', 'value'], ['profiles', 'height_cm'], ['profiles', 'pre_pregnancy_weight_kg']] as [$t, $c]) {
            $raw = $this->db->query("SELECT $c FROM $t")->fetchColumn();
            $this->assertStringStartsWith('v1:', $raw, "$t.$c");
            $this->assertStringNotContainsString('64', $raw);
        }
    }

    public function testProfileRoundTripAndConflict(): void
    {
        $auth = $this->auth();
        $profile = fn (float $h, string $t) => ['profile' => ['height_cm' => $h, 'pre_pregnancy_weight_kg' => 61.5, 'client_updated_at' => $t]];

        $this->assertNull($this->sync($profile(158, '2026-11-01T06:00:00.000Z'), $auth)['profile']); // applied: not echoed
        $lost = $this->sync($profile(170, '2026-10-01T06:00:00.000Z'), $auth)['profile'];             // older: server copy returned
        $this->assertEquals(158.0, $lost['height_cm']);
        $this->assertEquals(61.5, $lost['pre_pregnancy_weight_kg']);

        $this->assertEquals(158.0, $this->sync([], $auth)['profile']['height_cm']); // fresh pull
    }

    public function testProfileDetailsRoundTripMergeAndEncryption(): void
    {
        $auth = $this->auth();
        $p = fn (array $extra, string $t) => ['profile' => ['height_cm' => 158, 'pre_pregnancy_weight_kg' => 61.5, 'client_updated_at' => $t] + $extra];

        $this->sync($p(['date_of_birth' => '1995-03-14', 'gestational_week' => 20, 'gestational_week_on' => '2026-11-01', 'hip_methods' => ['diet', 'insulin']], '2026-11-01T06:00:00.000Z'), $auth);
        // A later push from an app that sends no details must not wipe them; sending only methods changes only methods.
        $this->sync($p(['hip_methods' => ['diet']], '2026-11-02T06:00:00.000Z'), $auth);
        $got = $this->sync([], $auth)['profile'];
        $this->assertSame('1995-03-14', $got['date_of_birth']);
        $this->assertSame(20, $got['gestational_week']);
        $this->assertSame('2026-11-01', $got['gestational_week_on']);
        $this->assertSame(['diet'], $got['hip_methods']);

        $raw = (string) $this->db->query('SELECT data FROM profile_details')->fetchColumn();
        $this->assertStringNotContainsString('1995', $raw);

        // An older push loses the conflict and must not touch the details either.
        $this->sync($p(['hip_methods' => ['tablets']], '2026-10-01T06:00:00.000Z'), $auth);
        $this->assertSame(['diet'], $this->sync([], $auth)['profile']['hip_methods']);
    }

    public function testProfileDetailsValidation(): void
    {
        $auth = $this->auth();
        $bad = fn (array $extra) => $this->call('POST', '/api/v1/sync', ['profile' => ['client_updated_at' => '2026-11-01T06:00:00.000Z'] + $extra], $auth);
        $this->assertArrayHasKey('profile.hip_methods', $this->body($bad(['hip_methods' => ['magic']]))['errors']);
        $this->assertArrayHasKey('profile.date_of_birth', $this->body($bad(['date_of_birth' => '2030-01-01']))['errors']);
        $this->assertArrayHasKey('profile.gestational_week_on', $this->body($bad(['gestational_week' => 12]))['errors']);
        $this->assertArrayHasKey('profile.gestational_week', $this->body($bad(['gestational_week' => 60, 'gestational_week_on' => '2026-11-01']))['errors']);
    }

    private function day(string $date = '2026-11-14', array $values = ['yoga' => ['minutes' => 20], 'walking_exercise' => ['moderate' => 30]], string $updated = '2026-11-14T10:00:00.000Z', bool $deleted = false): array
    {
        return ['date' => $date, 'values' => $values, 'client_updated_at' => $updated, 'deleted' => $deleted];
    }

    public function testActivityDaysSyncEncryptedLastWriterWinsAndTombstones(): void
    {
        $auth = $this->auth();
        $b = $this->sync(['activity' => [$this->day()]], $auth);
        $this->assertSame([], $b['activity']); // the client's own push is not echoed back

        $raw = (string) $this->db->query('SELECT data FROM activity_days')->fetchColumn();
        $this->assertStringNotContainsString('yoga', $raw);

        $fresh = $this->sync([], $auth)['activity'];
        $this->assertCount(1, $fresh);
        $this->assertSame('2026-11-14', $fresh[0]['date']);
        $this->assertSame(30, $fresh[0]['values']['walking_exercise']['moderate']);
        $this->assertSame(0, $fresh[0]['values']['yoga']['light']);
        $this->assertFalse($fresh[0]['deleted']);

        // An older edit of the same day loses and the newer server copy comes back; a newer one wins.
        $lost = $this->sync(['activity' => [$this->day(values: ['gardening' => ['light' => 5]], updated: '2026-11-14T09:00:00.000Z')]], $auth);
        $this->assertSame(30, $lost['activity'][0]['values']['walking_exercise']['moderate']);
        $this->sync(['activity' => [$this->day(values: ['gardening' => ['light' => 5]], updated: '2026-11-14T11:00:00.000Z')]], $auth);
        $this->assertSame(['gardening'], array_keys($this->sync([], $auth)['activity'][0]['values']));

        // Emptying a day is a tombstone that reaches other devices.
        $this->sync(['activity' => [$this->day(values: [], updated: '2026-11-14T12:00:00.000Z', deleted: true)]], $auth);
        $gone = $this->sync([], $auth)['activity'];
        $this->assertTrue($gone[0]['deleted']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM activity_days')->fetchColumn());
    }

    public function testActivityDaysAreSeparatePerUserAndValidated(): void
    {
        $a = $this->auth();
        $this->sync(['activity' => [$this->day()]], $a);
        $other = $this->auth('654321', '4321');
        $this->assertSame([], $this->sync([], $other)['activity']);
        $this->sync(['activity' => [$this->day(values: ['yoga' => ['minutes' => 5]])]], $other); // same date, other user: no clash
        $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM activity_days')->fetchColumn());

        $bad = fn (array $day) => $this->body($this->call('POST', '/api/v1/sync', ['activity' => [$day]], $a))['errors'] ?? [];
        $this->assertArrayHasKey('activity.0.date', $bad($this->day(date: '2026-02-31')));
        $this->assertArrayHasKey('activity.0.values.zumba', $bad($this->day(values: ['zumba' => ['minutes' => 5]])));
        $this->assertArrayHasKey('activity.0.values.yoga.minutes', $bad($this->day(values: ['yoga' => ['minutes' => -5]])));
        $this->assertArrayHasKey('activity.0.values', $bad($this->day(values: ['yoga' => ['minutes' => 1000], 'sleeping' => ['minutes' => 1000]])));
    }

    public function testValidationErrorsUseFieldPaths(): void
    {
        $r = $this->call('POST', '/api/v1/sync', ['readings' => [['uuid' => 'nope', 'slot' => 'lunchtime', 'value' => 5, 'unit' => 'mmol/L',
            'recorded_at' => '2026-11-14T00:30:00Z', 'client_updated_at' => '2026-11-14T00:30:00.000Z']]], $this->auth());
        $this->assertSame(422, $r->getStatusCode());
        $b = $this->body($r);
        $this->assertArrayHasKey('readings.0.uuid', $b['errors']);
        $this->assertArrayHasKey('readings.0.slot', $b['errors']);
        $this->assertStringContainsString('(and 1 more error)', $b['message']);
    }

    public function testImplausibleValuePerUnitIs422(): void
    {
        $auth = $this->auth();
        $r = $this->call('POST', '/api/v1/sync', ['readings' => [$this->reading(v: 5.3, unit: 'mg/dL')]], $auth); // 5.3 typed as mg/dL
        $this->assertSame(422, $r->getStatusCode());
        $this->assertArrayHasKey('readings.0.value', $this->body($r)['errors']);
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM sugar_readings')->fetchColumn());

        $this->assertSame(200, $this->call('POST', '/api/v1/sync', ['readings' => [$this->reading(v: 95, unit: 'mg/dL')]], $auth)->getStatusCode());
    }

    public function testMoreThan500ItemsIs422(): void
    {
        $items = array_fill(0, 501, $this->weight());
        $this->assertSame(422, $this->call('POST', '/api/v1/sync', ['weights' => $items], $this->auth())->getStatusCode());
    }

    public function testMissingWeightIs422NotA500(): void
    {
        $w = $this->weight();
        unset($w['weight_kg']);
        $r = $this->call('POST', '/api/v1/sync', ['weights' => [$w]], $this->auth());
        $this->assertSame(422, $r->getStatusCode());
        $this->assertArrayHasKey('weights.0.weight_kg', $this->body($r)['errors']);
    }

    public function testOffsetTimestampsAreStoredAsCorrectUtc(): void
    {
        $this->sync(['weights' => [$this->weight()]]);
        $this->assertSame('2026-11-14 01:00:00', $this->db->query('SELECT recorded_at FROM weight_entries')->fetchColumn());
    }

    public function testSyncRateLimitIs60PerMinutePerUser(): void
    {
        $auth = $this->auth();
        for ($i = 0; $i < 60; $i++) {
            $this->assertSame(200, $this->call('POST', '/api/v1/sync', [], $auth)->getStatusCode());
        }
        $this->assertSame(429, $this->call('POST', '/api/v1/sync', [], $auth)->getStatusCode());
    }
}
