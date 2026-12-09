<?php
declare(strict_types=1);

namespace Hip\Tests;

use Psr\Http\Message\ResponseInterface;

final class AdminTest extends ApiTestCase
{
    private const PW = 'correct horse battery';

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff('Ann Admin', 'ann@example.org', 'admin');
        $this->staff('Rita Researcher', 'rita@example.org', 'researcher');
    }

    private function staff(string $name, string $email, string $role, bool $active = true): int
    {
        $this->db->prepare('INSERT INTO users (name, email, password, role, is_active) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $email, password_hash(self::PW, PASSWORD_ARGON2ID), $role, $active ? 1 : 0]);

        return (int) $this->db->lastInsertId();
    }

    private function csrf(?string $html = null): string
    {
        $html ??= (string) $this->call('GET', '/admin/login')->getBody();
        $this->assertSame(1, preg_match('/<meta name="csrf-token" content="([0-9a-f]{64})"/', $html, $m), 'csrf meta tag');

        return $m[1];
    }

    private function loginAs(string $email, string $pw = self::PW): ResponseInterface
    {
        $token = $this->csrf();

        return $this->form('/admin/login', ['csrf_token' => $token, 'email' => $email, 'password' => $pw]);
    }

    /** POST with the session's current token, taken from any admin page. */
    private function post(string $uri, array $fields = [], array $headers = []): ResponseInterface
    {
        $html = (string) $this->call('GET', '/admin', null, ['HX-Request' => 'false'])->getBody();
        $token = $this->csrf($html ?: (string) $this->call('GET', '/admin/login')->getBody());

        return $this->form($uri, $fields + ['csrf_token' => $token], $headers);
    }

    private function adminPage(string $uri, array $headers = []): string
    {
        $r = $this->call('GET', $uri, null, $headers);
        $this->assertSame(200, $r->getStatusCode(), $uri);

        return (string) $r->getBody();
    }

    private function sessionToken(): string
    {
        return $this->csrf($this->adminPage('/admin/users/new'));
    }

    public function testLoginPageAndSecurityHeaders(): void
    {
        $r = $this->call('GET', '/admin/login');
        $this->assertSame(200, $r->getStatusCode());
        $this->assertStringContainsString("default-src 'self'", $r->getHeaderLine('Content-Security-Policy'));
        $this->assertSame('DENY', $r->getHeaderLine('X-Frame-Options'));
        $this->assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        $cookie = $r->getHeaderLine('Set-Cookie');
        $this->assertStringContainsString('HttpOnly', $cookie);
        $this->assertStringContainsString('SameSite=Strict', $cookie);
        $this->assertStringContainsString('Path=/admin', $cookie);
        $this->assertStringContainsString('/assets/bootstrap.min.css', (string) $r->getBody());
        $this->assertStringNotContainsString('<script>', (string) $r->getBody()); // no inline script (CSP)
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        foreach (['/admin', '/admin/users', '/admin/users/new'] as $u) {
            $r = $this->call('GET', $u);
            $this->assertSame(303, $r->getStatusCode(), $u);
            $this->assertSame('/admin/login', $r->getHeaderLine('Location'));
        }
    }

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $this->call('GET', '/admin/login');
        $r = $this->form('/admin/login', ['email' => 'ann@example.org', 'password' => self::PW]);
        $this->assertSame(419, $r->getStatusCode());
        $this->assertSame(419, $this->form('/admin/login', ['csrf_token' => str_repeat('0', 64), 'email' => 'ann@example.org', 'password' => self::PW])->getStatusCode());
    }

    public function testAdminLoginAndSessionFixationDefence(): void
    {
        $before = null;
        $this->csrf();
        $before = $this->cookies['hip_admin'];

        $r = $this->loginAs('ann@example.org');
        $this->assertSame(303, $r->getStatusCode());
        $this->assertSame('/admin', $r->getHeaderLine('Location'));
        $this->assertNotSame($before, $this->cookies['hip_admin'], 'session id must change at login');

        $home = $this->call('GET', '/admin');
        $this->assertSame(200, $home->getStatusCode(), 'administrators now land on the dashboard');
        $this->assertStringContainsString('Welcome, Ann Admin', (string) $home->getBody());
        $this->assertStringContainsString('Ann Admin', $this->adminPage('/admin/users'));
    }

    public function testBadLoginsAreGenericAndParticipantsCannotUseThePanel(): void
    {
        $this->makeUser('P', '555555', '1234');
        $this->db->exec("UPDATE users SET email = 'p@example.org' WHERE username = '555555'");
        $a = $this->loginAs('ann@example.org', 'wrong password!!');
        $b = $this->loginAs('nobody@example.org', 'wrong password!!');
        $c = $this->loginAs('p@example.org', '1234'); // right credentials, wrong kind of account
        foreach ([$a, $b, $c] as $r) {
            $this->assertSame(401, $r->getStatusCode());
            $this->assertStringContainsString('Invalid email or password.', (string) $r->getBody());
        }
        $this->assertSame(303, $this->call('GET', '/admin/users')->getStatusCode());
    }

    public function testStaffLockoutAfterFiveFailures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->loginAs('ann@example.org', 'wrong password!!');
        }
        $this->assertSame(423, $this->loginAs('ann@example.org')->getStatusCode());
    }

    public function testResearcherCanEnterButNotManageUsers(): void
    {
        $this->loginAs('rita@example.org');
        $this->assertSame('', $this->call('GET', '/admin')->getHeaderLine('Location'));
        $this->assertStringContainsString('Welcome, Rita Researcher', $this->adminPage('/admin'));
        $r = $this->call('GET', '/admin/users');
        $this->assertSame(403, $r->getStatusCode());
        $page = $this->adminPage('/admin');
        $this->assertStringNotContainsString('href="/admin/users"', $page);
        $this->assertSame(403, $this->form('/admin/users', ['csrf_token' => $this->csrf($page), 'type' => 'app', 'name' => 'X'])->getStatusCode());
    }

    public function testLogoutEndsTheSession(): void
    {
        $this->loginAs('ann@example.org');
        $token = $this->csrf($this->adminPage('/admin/users/new'));
        $r = $this->form('/admin/logout', ['csrf_token' => $token]);
        $this->assertSame(303, $r->getStatusCode());
        $this->assertSame(303, $this->call('GET', '/admin/users')->getStatusCode());
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM sessions WHERE data LIKE '%\"uid\"%'")->fetchColumn());
    }

    public function testDeactivatedStaffSessionStopsWorkingImmediately(): void
    {
        $this->loginAs('rita@example.org');
        $this->assertSame(200, $this->call('GET', '/admin')->getStatusCode());
        $this->db->exec("UPDATE users SET is_active = 0 WHERE email = 'rita@example.org'");
        $this->assertSame(303, $this->call('GET', '/admin')->getStatusCode());
    }

    public function testCreateParticipantShowsCredentialsOnceAndTheyWork(): void
    {
        $this->loginAs('ann@example.org');
        $token = $this->sessionToken();
        $r = $this->form('/admin/users', ['csrf_token' => $token, 'type' => 'app', 'name' => 'New Mother']);
        $this->assertSame(200, $r->getStatusCode());
        $html = (string) $r->getBody();
        $this->assertSame(1, preg_match('/<dt[^>]*>Username<\/dt><dd[^>]*>(\d{6})<\/dd>/', $html, $u));
        $this->assertSame(1, preg_match('/<dt[^>]*>PIN<\/dt><dd[^>]*>(\d{4})<\/dd>/', $html, $p));

        $row = $this->db->query("SELECT * FROM users WHERE username = '{$u[1]}'")->fetch();
        $this->assertSame('user', $row['role']);
        $this->assertStringStartsWith('$argon2id$', $row['password']);
        $this->assertStringNotContainsString($p[1], $row['password']);

        $login = $this->call('POST', '/api/v1/login', ['username' => $u[1], 'pin' => $p[1]]);
        $this->assertSame(200, $login->getStatusCode());
    }

    public function testCreateStaffValidation(): void
    {
        $this->loginAs('ann@example.org');
        $token = $this->sessionToken();
        $bad = $this->form('/admin/users', ['csrf_token' => $token, 'type' => 'staff', 'name' => 'S', 'email' => 'ann@example.org', 'role' => 'admin', 'password' => 'short']);
        $this->assertSame(422, $bad->getStatusCode());
        $html = (string) $bad->getBody();
        $this->assertStringContainsString('That email is already in use.', $html);
        $this->assertStringContainsString('Use at least 12 characters.', $html);

        $ok = $this->form('/admin/users', ['csrf_token' => $token, 'type' => 'staff', 'name' => 'Sam', 'email' => 'Sam@Example.org', 'role' => 'researcher', 'password' => 'a long enough password']);
        $this->assertSame(303, $ok->getStatusCode());
        $this->assertSame('researcher', $this->db->query("SELECT role FROM users WHERE email = 'sam@example.org'")->fetchColumn());
        $this->assertStringContainsString('Staff account created for sam@example.org.', $this->adminPage('/admin/users'));
    }

    public function testListFiltersAndPartialForHtmx(): void
    {
        $this->makeUser('Alice Participant', '111111', '1234');
        $this->makeUser('Bob Participant', '222222', '1234');
        $this->db->exec("UPDATE users SET is_active = 0 WHERE username = '222222'");
        $this->db->exec("UPDATE users SET locked_until = UTC_TIMESTAMP() + INTERVAL 10 MINUTE WHERE username = '111111'");
        $this->loginAs('ann@example.org');

        $full = $this->adminPage('/admin/users');
        $this->assertStringContainsString('<html', $full);

        $partial = $this->adminPage('/admin/users?role=user&status=locked', ['HX-Request' => 'true']);
        $this->assertStringNotContainsString('<html', $partial);
        $this->assertStringContainsString('Alice Participant', $partial);
        $this->assertStringNotContainsString('Bob Participant', $partial);
        $this->assertStringNotContainsString('Ann Admin', $partial);

        $this->assertStringContainsString('Bob Participant', $this->adminPage('/admin/users?status=inactive', ['HX-Request' => 'true']));
        $this->assertStringContainsString('ann@example.org', $this->adminPage('/admin/users?q=ann', ['HX-Request' => 'true']));
        $this->assertStringContainsString('No users match.', $this->adminPage('/admin/users?q=zzz', ['HX-Request' => 'true']));
    }

    public function testNamesAreHtmlEscaped(): void
    {
        $this->makeUser('<script>alert(1)</script>', '333333', '1234');
        $this->loginAs('ann@example.org');
        $html = $this->adminPage('/admin/users');
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testDeactivatingRevokesApiTokensAtOnce(): void
    {
        $api = $this->auth();
        $id = (int) $this->db->query("SELECT id FROM users WHERE username = '123456'")->fetchColumn();
        $this->loginAs('ann@example.org');
        $token = $this->sessionToken();

        $r = $this->form("/admin/users/$id/toggle", ['csrf_token' => $token], ['HX-Request' => 'true']);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertStringContainsString('Inactive', (string) $r->getBody());
        $this->assertStringNotContainsString('<html', (string) $r->getBody());
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM api_tokens WHERE user_id = $id")->fetchColumn());
        $this->assertSame(401, $this->call('GET', '/api/v1/me', null, $api)->getStatusCode());

        $again = $this->form("/admin/users/$id/toggle", ['csrf_token' => $token], ['HX-Request' => 'true']);
        $this->assertStringContainsString('Active', (string) $again->getBody());
    }

    public function testAdminCannotDeactivateOrDemoteThemselves(): void
    {
        $this->loginAs('ann@example.org');
        $me = (int) $this->db->query("SELECT id FROM users WHERE email = 'ann@example.org'")->fetchColumn();
        $token = $this->sessionToken();

        $this->assertSame(422, $this->form("/admin/users/$me/toggle", ['csrf_token' => $token])->getStatusCode());
        $deact = $this->form("/admin/users/$me", ['csrf_token' => $token, 'name' => 'Ann Admin', 'role' => 'admin', 'is_active' => '0']);
        $this->assertSame(422, $deact->getStatusCode());
        $demote = $this->form("/admin/users/$me", ['csrf_token' => $token, 'name' => 'Ann Admin', 'role' => 'researcher', 'is_active' => '1']);
        $this->assertSame(422, $demote->getStatusCode());
        $this->assertEquals(['admin', 1], array_values($this->db->query("SELECT role, is_active FROM users WHERE id = $me")->fetch()));
    }

    public function testEditStaffAndOtherUsersRoleChange(): void
    {
        $rita = (int) $this->db->query("SELECT id FROM users WHERE email = 'rita@example.org'")->fetchColumn();
        $this->loginAs('ann@example.org');
        $token = $this->sessionToken();
        $this->assertStringContainsString('Rita Researcher', $this->adminPage("/admin/users/$rita/edit"));
        $r = $this->form("/admin/users/$rita", ['csrf_token' => $token, 'name' => 'Rita R.', 'role' => 'admin', 'is_active' => '1', 'password' => 'brand new password!']);
        $this->assertSame(303, $r->getStatusCode());
        $this->assertSame(['Rita R.', 'admin'], array_values($this->db->query("SELECT name, role FROM users WHERE id = $rita")->fetch()));
        $this->cookies = [];
        $this->assertSame(303, $this->loginAs('rita@example.org', 'brand new password!')->getStatusCode());
    }

    public function testUnlockAndResetPin(): void
    {
        $id = (int) $this->db->query("SELECT id FROM users WHERE username = '123456'")->fetchColumn();
        $api = $this->auth();
        $this->db->exec("UPDATE users SET locked_until = UTC_TIMESTAMP() + INTERVAL 10 MINUTE, failed_logins = 3 WHERE id = $id");
        $this->loginAs('ann@example.org');
        $token = $this->sessionToken();

        $un = $this->form("/admin/users/$id/unlock", ['csrf_token' => $token], ['HX-Request' => 'true']);
        $this->assertStringNotContainsString('Locked', (string) $un->getBody());
        $this->assertNull($this->db->query("SELECT locked_until FROM users WHERE id = $id")->fetchColumn() ?: null);

        $r = $this->form("/admin/users/$id/reset-pin", ['csrf_token' => $token]);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame(1, preg_match('/<dt[^>]*>PIN<\/dt><dd[^>]*>(\d{4})<\/dd>/', (string) $r->getBody(), $p));
        $this->assertSame(401, $this->call('GET', '/api/v1/me', null, $api)->getStatusCode()); // old token revoked
        $this->assertSame(200, $this->call('POST', '/api/v1/login', ['username' => '123456', 'pin' => $p[1]])->getStatusCode());
    }

    public function testUnknownUserIs404(): void
    {
        $this->loginAs('ann@example.org');
        $this->assertSame(404, $this->call('GET', '/admin/users/99999/edit')->getStatusCode());
    }
}
