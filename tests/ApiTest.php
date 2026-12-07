<?php
declare(strict_types=1);

namespace Hip\Tests;

final class ApiTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("INSERT INTO topics (`key`, title, body, sort_order) VALUES ('what-is-hip', '{\"en\":\"What is HIP?\"}', '{\"en\":\"Body\"}', 1)");
        $this->db->exec("INSERT INTO faqs (question, answer, sort_order) VALUES ('{\"en\":\"Q1\"}', '{\"en\":\"A1\"}', 1)");
        $this->db->exec("INSERT INTO app_messages (`key`, `group`, text) VALUES ('glucose.above', 'glucose', '{\"en\":\"Above\"}')");
        $this->db->exec("INSERT INTO sugar_targets (`key`, label, min_mgdl, max_mgdl, min_mmol, max_mmol) VALUES ('post_1h', '{\"en\":\"1h\"}', 110, 140, 6.1, 7.8)");
    }

    public function testLoginMeLogout(): void
    {
        $r = $this->call('POST', '/api/v1/login', ['username' => '123456', 'pin' => '1234']);
        $this->assertSame(200, $r->getStatusCode());
        $b = $this->body($r);
        $this->assertMatchesRegularExpression('/^\d+\|[0-9a-f]{40}$/', $b['token']);
        $this->assertSame('Test Mother', $b['user']['name']);

        $auth = ['Authorization' => 'Bearer ' . $b['token']];
        $this->assertSame('123456', $this->body($this->call('GET', '/api/v1/me', null, $auth))['username']);
        $this->assertSame(200, $this->call('POST', '/api/v1/logout', null, $auth)->getStatusCode());
        $this->assertSame(401, $this->call('GET', '/api/v1/me', null, $auth)->getStatusCode());
    }

    public function testBadCredentialsAreIndistinguishable(): void
    {
        $wrongPin = $this->call('POST', '/api/v1/login', ['username' => '123456', 'pin' => '9999']);
        $noUser = $this->call('POST', '/api/v1/login', ['username' => '654321', 'pin' => '1234']);
        $this->assertSame(401, $wrongPin->getStatusCode());
        $this->assertSame((string) $wrongPin->getBody(), (string) $noUser->getBody());
    }

    public function testMalformedInputIs422(): void
    {
        $r = $this->call('POST', '/api/v1/login', ['username' => 'abc', 'pin' => '1']);
        $this->assertSame(422, $r->getStatusCode());
        $this->assertArrayHasKey('username', $this->body($r)['errors']);
    }

    public function testFiveWrongPinsLockEvenTheCorrectPin(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->call('POST', '/api/v1/login', ['username' => '123456', 'pin' => '0000']);
        }
        $this->assertSame(423, $this->call('POST', '/api/v1/login', ['username' => '123456', 'pin' => '1234'])->getStatusCode());
    }

    public function testLoginRateLimitPerIp(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->call('POST', '/api/v1/login', ['username' => '654321', 'pin' => '1234']);
        }
        $r = $this->call('POST', '/api/v1/login', ['username' => '654321', 'pin' => '1234']);
        $this->assertSame(429, $r->getStatusCode());
        $this->assertNotEmpty($r->getHeaderLine('Retry-After'));
    }

    public function testDeactivatedAccountLosesAccessImmediately(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->token()];
        $this->db->exec('UPDATE users SET is_active = 0');
        $this->assertSame(401, $this->call('GET', '/api/v1/me', null, $auth)->getStatusCode());
    }

    public function testContentRequiresToken(): void
    {
        $this->assertSame(401, $this->call('GET', '/api/v1/content')->getStatusCode());
    }

    public function testContentShapeAndEtag(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->token()];
        $r = $this->call('GET', '/api/v1/content', null, $auth);
        $this->assertSame(200, $r->getStatusCode());
        $b = $this->body($r);
        $this->assertSame('en', $b['locale']);
        $this->assertSame('what-is-hip', $b['topics'][0]['key']);
        $this->assertSame('Body', $b['topics'][0]['body_markdown']);
        $this->assertSame('Q1', $b['faqs'][0]['question']);
        $this->assertNull($b['messages'][0]['title']);
        $this->assertSame(['min' => 6.1, 'max' => 7.8], $b['sugar_targets'][0]['mmol_l']);
        $this->assertSame(['min' => 110, 'max' => 140], $b['sugar_targets'][0]['mg_dl']);

        $etag = $r->getHeaderLine('ETag');
        $r2 = $this->call('GET', '/api/v1/content', null, $auth + ['If-None-Match' => $etag]);
        $this->assertSame(304, $r2->getStatusCode());
        $this->assertSame('', (string) $r2->getBody());

        $this->db->exec("DELETE FROM faqs"); // a delete must change the ETag
        $this->assertSame(200, $this->call('GET', '/api/v1/content', null, $auth + ['If-None-Match' => $etag])->getStatusCode());
    }

    public function testUnsupportedLocaleIs422(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->token()];
        $this->assertSame(422, $this->call('GET', '/api/v1/content?locale=xx', null, $auth)->getStatusCode());
    }

    public function testUnknownRouteIsJson404(): void
    {
        $r = $this->call('GET', '/api/v1/nope');
        $this->assertSame(404, $r->getStatusCode());
        $this->assertSame('Not found.', $this->body($r)['message']);
    }
}
