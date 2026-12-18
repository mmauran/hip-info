<?php
declare(strict_types=1);

namespace Hip\Tests;

use Hip\Content\ContentSeeder;
use Hip\Crypto\Cipher;
use Psr\Http\Message\ResponseInterface;

final class ResearchTest extends ApiTestCase
{
    private const PW = 'correct horse battery';
    private Cipher $cipher;
    private int $mother;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cipher = Cipher::fromBase64(base64_encode(str_repeat('k', 32)));
        foreach ([['Ann Admin', 'ann@example.org', 'admin'], ['Rita Researcher', 'rita@example.org', 'researcher']] as [$n, $e, $r]) {
            $this->db->prepare('INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, ?)')->execute([$n, $e, password_hash(self::PW, PASSWORD_ARGON2ID), $r]);
        }
        (new ContentSeeder($this->db))->seed(__DIR__ . '/../db/seed/content.json');
        $this->mother = (int) $this->db->query("SELECT id FROM users WHERE username = '123456'")->fetchColumn();
        $this->db->exec("UPDATE users SET name = 'Secret Name' WHERE id = {$this->mother}");
    }

    private function reading(int $uid, string $slot, float $v, string $unit, string $at, ?int $off = 330, bool $deleted = false): void
    {
        $this->db->prepare('INSERT INTO sugar_readings (uuid, user_id, slot, value, unit, recorded_at, utc_offset_minutes, client_updated_at, server_updated_at, deleted_at)
            VALUES (UUID(), ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(3), UTC_TIMESTAMP(6), ?)')
            ->execute([$uid, $slot, $this->cipher->encrypt((string) $v), $unit, $at, $off, $deleted ? '2026-11-20 00:00:00' : null]);
    }

    private function weight(int $uid, float $kg, string $at): void
    {
        $this->db->prepare('INSERT INTO weight_entries (uuid, user_id, weight_kg, recorded_at, utc_offset_minutes, client_updated_at, server_updated_at)
            VALUES (UUID(), ?, ?, ?, 330, UTC_TIMESTAMP(3), UTC_TIMESTAMP(6))')->execute([$uid, $this->cipher->encrypt((string) $kg), $at]);
    }

    private function profile(int $uid, float $h, float $w): void
    {
        $this->db->prepare('INSERT INTO profiles (user_id, height_cm, pre_pregnancy_weight_kg, client_updated_at, server_updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(3), UTC_TIMESTAMP(6))')
            ->execute([$uid, $this->cipher->encrypt((string) $h), $this->cipher->encrypt((string) $w)]);
    }

    /** @param array<string,array<string,int>> $values */
    private function activityDay(int $uid, string $day, array $values, bool $deleted = false): void
    {
        $this->db->prepare('INSERT INTO activity_days (user_id, day, data, client_updated_at, server_updated_at, deleted_at) VALUES (?, ?, ?, UTC_TIMESTAMP(3), UTC_TIMESTAMP(6), ?)')
            ->execute([$uid, $day, $this->cipher->encrypt(json_encode($values, JSON_FORCE_OBJECT)), $deleted ? '2026-11-20 00:00:00' : null]);
    }

    private function login(string $email): void
    {
        $html = (string) $this->call('GET', '/admin/login')->getBody();
        preg_match('/<meta name="csrf-token" content="([0-9a-f]{64})"/', $html, $m);
        $this->assertSame(303, $this->form('/admin/login', ['csrf_token' => $m[1], 'email' => $email, 'password' => self::PW])->getStatusCode());
    }

    /** @return list<list<string>> parsed CSV, header first */
    private function csv(ResponseInterface $r): array
    {
        $body = (string) $r->getBody();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);

        return array_map('str_getcsv', array_values(array_filter(explode("\r\n", substr($body, 3)), fn ($l) => $l !== '')));
    }

    private function seedStudyData(): void
    {
        $this->profile($this->mother, 160.0, 61.5);
        $this->weight($this->mother, 64.0, '2026-11-10 03:00:00');
        $this->reading($this->mother, 'fasting', 5.3, 'mmol/L', '2026-11-14 00:30:00');
        $this->reading($this->mother, 'after_lunch_1h', 150.0, 'mg/dL', '2026-11-15 07:00:00', -300);
        $this->reading($this->mother, 'bedtime', 5.0, 'mmol/L', '2026-11-16 16:00:00', null);
        $this->reading($this->mother, 'fasting', 9.9, 'mmol/L', '2026-11-17 00:30:00', 330, deleted: true);
    }

    public function testAnonymousAndPlainUsersAreKeptOut(): void
    {
        foreach (['/admin/export', '/admin/export/readings.csv', '/admin/participants', '/admin/audit'] as $u) {
            $this->assertSame(303, $this->call('GET', $u)->getStatusCode(), $u);
        }
    }

    public function testReadingsCsvHasStatusLocalTimeAndSkipsDeletedAndNames(): void
    {
        $this->seedStudyData();
        $this->login('rita@example.org');

        $r = $this->call('GET', '/admin/export/readings.csv');

        $this->assertSame(200, $r->getStatusCode());
        $this->assertStringContainsString('text/csv', $r->getHeaderLine('Content-Type'));
        $this->assertMatchesRegularExpression('/attachment; filename="hipinfo-readings-\d{4}-\d{2}-\d{2}\.csv"/', $r->getHeaderLine('Content-Disposition'));
        $rows = $this->csv($r);
        $this->assertSame(['participant', 'reading_id', 'slot', 'value', 'unit', 'status', 'recorded_at_utc', 'utc_offset_minutes', 'recorded_at_local'], $rows[0]);
        $this->assertCount(4, $rows, 'header + 3 live readings; the deleted one is excluded');
        $this->assertSame(['123456', 'fasting', '5.3', 'mmol/L', 'within', '2026-11-14T00:30:00Z', '330', '2026-11-14 06:00:00'], [$rows[1][0], $rows[1][2], $rows[1][3], $rows[1][4], $rows[1][5], $rows[1][6], $rows[1][7], $rows[1][8]]);
        $this->assertSame(['after_lunch_1h', '150', 'mg/dL', 'above', '2026-11-15 02:00:00'], [$rows[2][2], $rows[2][3], $rows[2][4], $rows[2][5], $rows[2][8]]);
        $this->assertSame(['bedtime', '', ''], [$rows[3][2], $rows[3][5], $rows[3][8]], 'no target and no offset -> blank');
        $this->assertStringNotContainsString('Secret Name', (string) $r->getBody());
    }

    public function testDateAndParticipantFilters(): void
    {
        $this->seedStudyData();
        $this->makeUser('Other Mother', '654321', '1234');
        $other = (int) $this->db->query("SELECT id FROM users WHERE username = '654321'")->fetchColumn();
        $this->reading($other, 'fasting', 4.5, 'mmol/L', '2026-11-15 00:30:00');
        $this->login('ann@example.org');

        // 15th and 16th, everyone: the mother's two readings and the other participant's one (+ header).
        $this->assertCount(4, $this->csv($this->call('GET', '/admin/export/readings.csv?from=2026-11-15&to=2026-11-16')));
        // The end date is inclusive for the whole day (the 16th reading is at 16:00).
        $this->assertCount(3, $this->csv($this->call('GET', '/admin/export/readings.csv?from=2026-11-15&to=2026-11-16&participant=123456')));
        $this->assertCount(2, $this->csv($this->call('GET', '/admin/export/readings.csv?participant=654321')));
        $this->assertCount(1, $this->csv($this->call('GET', '/admin/export/readings.csv?from=2026-12-01')), 'header only');
    }

    public function testWeightsCsvShowsGainOverPrePregnancyWeight(): void
    {
        $this->seedStudyData();
        $this->login('rita@example.org');

        $rows = $this->csv($this->call('GET', '/admin/export/weights.csv'));

        $this->assertCount(2, $rows);
        $this->assertSame(['123456', '64', '61.5', '2.5'], [$rows[1][0], $rows[1][2], $rows[1][6], $rows[1][7]]);
    }

    public function testParticipantSummaryCsvCalculatesBmi(): void
    {
        $this->seedStudyData();
        $this->login('rita@example.org');

        $rows = $this->csv($this->call('GET', '/admin/export/participants.csv'));

        $this->assertSame(['participant', 'active', 'enrolled_utc', 'height_cm', 'pre_pregnancy_weight_kg', 'bmi', 'bmi_category', 'readings_count', 'weights_count', 'last_reading_utc'], $rows[0]);
        $this->assertSame(['123456', '1', '160', '61.5', '24', 'overweight', '3', '1', '2026-11-16T16:00:00Z'], [$rows[1][0], $rows[1][1], $rows[1][3], $rows[1][4], $rows[1][5], $rows[1][6], $rows[1][7], $rows[1][8], $rows[1][9]]);
    }

    public function testBadFiltersAreRejected(): void
    {
        $this->login('rita@example.org');
        foreach (['from=yesterday', 'from=2026-02-31', 'participant=12', 'from=2026-12-01&to=2026-11-01'] as $q) {
            $this->assertSame(422, $this->call('GET', "/admin/export/readings.csv?$q")->getStatusCode(), $q);
        }
        $this->assertSame(422, $this->call('GET', '/admin/export?from=nope')->getStatusCode());
        $this->assertSame(200, $this->call('GET', '/admin/export?from=2026-11-01&to=2026-11-30&participant=123456')->getStatusCode());
    }

    public function testEveryExportAndViewIsAudited(): void
    {
        $this->seedStudyData();
        $this->login('rita@example.org');
        $this->call('GET', '/admin/export/readings.csv?from=2026-11-01&participant=123456');
        $this->call('GET', "/admin/participants/{$this->mother}");

        $log = $this->db->query('SELECT action, detail FROM audit_log ORDER BY id')->fetchAll();

        $this->assertSame('export.readings', $log[0]['action']);
        $this->assertSame('from=2026-11-01&participant=123456', $log[0]['detail']);
        $this->assertSame('participant.view', $log[1]['action']);
        $this->assertStringNotContainsString('5.3', json_encode($log), 'no health values in the log');
    }

    public function testParticipantPagesShowPseudonymisedData(): void
    {
        $this->seedStudyData();
        $this->login('rita@example.org');

        $list = (string) $this->call('GET', '/admin/participants')->getBody();
        $this->assertStringContainsString('123456', $list);
        $this->assertStringNotContainsString('Secret Name', $list);

        $page = $this->call('GET', "/admin/participants/{$this->mother}");
        $this->assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        $this->assertStringContainsString('24 kg/m² (overweight)', $html);
        $this->assertStringContainsString('+2.5', $html);
        $this->assertStringContainsString('Above', $html);
        $this->assertStringNotContainsString('Secret Name', $html);
        $this->assertSame(404, $this->call('GET', '/admin/participants/999999')->getStatusCode());
    }

    public function testOnlyAdministratorsSeeTheActivityLog(): void
    {
        $this->login('rita@example.org');
        $this->assertSame(403, $this->call('GET', '/admin/audit')->getStatusCode());
    }

    public function testAdministratorSeesActivityOfContentAndUsers(): void
    {
        $this->login('ann@example.org');
        $this->call('GET', '/admin/export/weights.csv');
        $html = (string) $this->call('GET', '/admin/audit')->getBody();
        $this->assertStringContainsString('export.weights', $html);
        $this->assertStringContainsString('Ann Admin', $html);
    }

    public function testActivityCsvIsOneRowPerDayAndActivityAndSkipsEmptiedDays(): void
    {
        $this->activityDay($this->mother, '2026-11-14', ['walking_exercise' => ['light' => 10, 'moderate' => 20, 'vigorous' => 5], 'sleeping' => ['minutes' => 480], 'yoga' => ['minutes' => 0]]);
        $this->activityDay($this->mother, '2026-11-15', ['gardening' => ['moderate' => 30]]);
        $this->activityDay($this->mother, '2026-11-16', [], deleted: true);
        $this->makeUser('Other Mother', '654321', '1234');
        $other = (int) $this->db->query("SELECT id FROM users WHERE username = '654321'")->fetchColumn();
        $this->activityDay($other, '2026-11-14', ['yoga' => ['minutes' => 15]]);
        $this->login('rita@example.org');

        $r = $this->call('GET', '/admin/export/activity.csv');

        $this->assertSame(200, $r->getStatusCode());
        $rows = $this->csv($r);
        $this->assertSame(['participant', 'date', 'activity', 'category', 'light_minutes', 'moderate_minutes', 'vigorous_minutes', 'other_minutes', 'total_minutes'], $rows[0]);
        $this->assertCount(5, $rows, 'header + walking and sleeping (14th) + gardening (15th) + the other participant; zero-minute yoga and the emptied day are left out');
        $this->assertSame(['123456', '2026-11-14', 'walking_exercise', 'pregnancy_exercise', '10', '20', '5', '0', '35'], $rows[1]);
        $this->assertSame(['123456', '2026-11-14', 'sleeping', 'sedentary', '0', '0', '0', '480', '480'], $rows[2]);
        $this->assertSame(['123456', '2026-11-15', 'gardening', 'household', '0', '30', '0', '0', '30'], $rows[3]);
        $this->assertSame('654321', $rows[4][0]);
        $this->assertStringNotContainsString('Secret Name', (string) $r->getBody());

        $this->assertCount(2, $this->csv($this->call('GET', '/admin/export/activity.csv?from=2026-11-15&to=2026-11-15')), 'date filter on the activity day');
        $this->assertCount(4, $this->csv($this->call('GET', '/admin/export/activity.csv?participant=123456')));
    }

    public function testActivityShowsOnParticipantPageAndDashboardAsAggregates(): void
    {
        $today = gmdate('Y-m-d');
        $this->activityDay($this->mother, $today, ['walking_exercise' => ['moderate' => 40, 'vigorous' => 20], 'yoga' => ['minutes' => 10]]);
        $this->activityDay($this->mother, gmdate('Y-m-d', strtotime('-1 day')), ['yoga' => ['minutes' => 10]]);
        $this->login('rita@example.org');

        $page = (string) $this->call('GET', "/admin/participants/{$this->mother}")->getBody();
        $this->assertStringContainsString('Stay Active', $page);
        $this->assertStringContainsString('walking exercise, yoga', $page);

        $stats = (new \Hip\Research\DashboardStats($this->db, $this->cipher))->compute(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))['activity'];
        $this->assertSame(2, $stats['logged_days']);
        $this->assertSame(1, $stats['participants_7d']);
        $this->assertSame(30, $stats['avg_active_minutes'], '(60 + 0) / 2 logged days');
        $this->assertSame(1, end($stats['days'])['count']);
        $this->assertSame(['Yoga', 2], [$stats['uses'][0]['label'], $stats['uses'][0]['value']]);
        $this->assertStringContainsString('Participants logging activity per day', (string) $this->call('GET', '/admin')->getBody());
    }

    public function testDashboardShowsAggregatesAndChartsForBothRoles(): void
    {
        $this->seedStudyData();
        $this->reading($this->mother, 'fasting', 5.0, 'mmol/L', gmdate('Y-m-d') . ' 01:00:00');
        $this->reading($this->mother, 'after_lunch_2h', 7.5, 'mmol/L', gmdate('Y-m-d') . ' 07:00:00');

        foreach (['ann@example.org', 'rita@example.org'] as $email) {
            $this->cookies = [];
            $this->login($email);
            $r = $this->call('GET', '/admin');
            $html = (string) $r->getBody();
            $this->assertSame(200, $r->getStatusCode(), $email);
            $this->assertSame(3, substr_count($html, '<svg class="viz"'), 'three charts');
            $this->assertStringContainsString('role="img"', $html);
            $this->assertStringNotContainsString('Secret Name', $html);
            $this->assertStringNotContainsString('<script>', $html, 'no inline script (CSP)');
        }
    }

    public function testDashboardNumbersAreRight(): void
    {
        $this->seedStudyData(); // live readings: fasting 5.3 within, after_lunch_1h 150 mg/dL above, bedtime (no target)
        $this->reading($this->mother, 'fasting', 3.0, 'mmol/L', '2026-11-18 00:30:00');          // below
        $this->reading($this->mother, 'after_lunch_2h', 6.7, 'mmol/L', '2026-11-18 07:00:00');   // within (inclusive bound)
        $stats = (new \Hip\Research\DashboardStats($this->db, $this->cipher))->compute(new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('UTC')));

        $this->assertSame(1, $stats['participants']);
        $this->assertSame(5, $stats['readings'], 'the deleted reading is not counted');
        $this->assertSame(1, $stats['weights']);
        $this->assertCount(30, $stats['days']);
        $this->assertSame('2026-10-22', $stats['days'][0]['date']);
        $this->assertSame('2026-11-20', $stats['days'][29]['date']);
        $this->assertSame(5, $stats['readings_30d']);
        $this->assertSame(['fasting' => [1, 0, 1], '1h' => [0, 1, 0], '2h' => [1, 0, 0]], [
            'fasting' => [$stats['status'][0]['within'], $stats['status'][0]['above'], $stats['status'][0]['below']],
            '1h' => [$stats['status'][1]['within'], $stats['status'][1]['above'], $stats['status'][1]['below']],
            '2h' => [$stats['status'][2]['within'], $stats['status'][2]['above'], $stats['status'][2]['below']],
        ]);
        $this->assertSame(50, $stats['within_pct']); // 2 within of 4 judged
        $this->assertSame([0, 0, 1, 0], array_column($stats['bmi'], 'value')); // profile 160 cm / 61.5 kg = overweight (BMI 24; normal is below 23)
        $this->assertSame(1, $stats['recording_recently'], 'the mother has readings within 7 days of the 20th');
    }
}
