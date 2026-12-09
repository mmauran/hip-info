<?php
declare(strict_types=1);

namespace Hip\Tests;

use Hip\Content\ContentSeeder;
use Psr\Http\Message\ResponseInterface;

final class ContentAdminTest extends ApiTestCase
{
    private const PW = 'correct horse battery';
    private const SEED = __DIR__ . '/../db/seed/content.json';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([['Ann Admin', 'ann@example.org', 'admin'], ['Rita Researcher', 'rita@example.org', 'researcher']] as [$n, $e, $r]) {
            $this->db->prepare('INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, ?)')
                ->execute([$n, $e, password_hash(self::PW, PASSWORD_ARGON2ID), $r]);
        }
    }

    private function token(string $html): string
    {
        $this->assertSame(1, preg_match('/<meta name="csrf-token" content="([0-9a-f]{64})"/', $html, $m));

        return $m[1];
    }

    private function login(string $email): void
    {
        $t = $this->token((string) $this->call('GET', '/admin/login')->getBody());
        $this->assertSame(303, $this->form('/admin/login', ['csrf_token' => $t, 'email' => $email, 'password' => self::PW])->getStatusCode());
    }

    private function page(string $uri): string
    {
        $r = $this->call('GET', $uri);
        $this->assertSame(200, $r->getStatusCode(), $uri);

        return (string) $r->getBody();
    }

    /** @param array<string,mixed> $fields */
    private function submit(string $uri, array $fields = [], array $headers = []): ResponseInterface
    {
        $t = $this->token($this->page('/admin/content'));

        return $this->form($uri, $fields + ['csrf_token' => $t], $headers);
    }

    private function seed(): void
    {
        (new ContentSeeder($this->db))->seed(self::SEED);
    }

    public function testSeedLoadsEnglishContentAndIsServedByTheApi(): void
    {
        $this->seed();
        $this->assertSame(4, (int) $this->db->query('SELECT COUNT(*) FROM topics')->fetchColumn());
        $this->assertSame(18, (int) $this->db->query('SELECT COUNT(*) FROM faqs')->fetchColumn());
        $this->assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM sugar_targets')->fetchColumn());

        $login = $this->call('POST', '/api/v1/login', ['username' => '123456', 'pin' => '1234']);
        $token = json_decode((string) $login->getBody(), true)['token'];
        $res = $this->call('GET', '/api/v1/content', null, ['Authorization' => "Bearer $token"]);
        $this->assertSame(200, $res->getStatusCode());
        $c = json_decode((string) $res->getBody(), true);
        $this->assertCount(4, $c['topics']);
        $this->assertCount(18, $c['faqs']);
        $this->assertSame(['min' => 70, 'max' => 95], $c['sugar_targets'][0]['mg_dl']);
    }

    public function testSeedRerunKeepsAdminEditsUnlessOverwrite(): void
    {
        $this->seed();
        $this->db->exec("UPDATE topics SET title = JSON_OBJECT('en', 'Edited') WHERE `key` = 'risk-factors'");
        $this->seed();
        $this->assertSame(18, (int) $this->db->query('SELECT COUNT(*) FROM faqs')->fetchColumn(), 'FAQs are not duplicated');
        $this->assertSame('Edited', json_decode($this->db->query("SELECT title FROM topics WHERE `key` = 'risk-factors'")->fetchColumn(), true)['en']);
        (new ContentSeeder($this->db))->seed(self::SEED, true);
        $this->assertSame('Risk Factors', json_decode($this->db->query("SELECT title FROM topics WHERE `key` = 'risk-factors'")->fetchColumn(), true)['en']);
    }

    public function testResearcherAndAnonymousCannotOpenContent(): void
    {
        $this->assertSame(303, $this->call('GET', '/admin/content')->getStatusCode());
        $this->login('rita@example.org');
        $this->assertSame(403, $this->call('GET', '/admin/content/topics')->getStatusCode());
        $this->assertSame(403, $this->call('GET', '/admin/content')->getStatusCode());
    }

    public function testListsRenderAndUnknownTypeIs404(): void
    {
        $this->seed();
        $this->login('ann@example.org');
        $this->assertStringContainsString('Risk Factors', $this->page('/admin/content/topics'));
        $this->assertStringContainsString('Why is screening for HIP important?', $this->page('/admin/content/faqs'));
        $this->assertStringContainsString('bmi.normal', $this->page('/admin/content/messages'));
        $this->assertStringContainsString('70 – 95', $this->page('/admin/content/sugar-targets'));
        $this->assertSame(404, $this->call('GET', '/admin/content/nothing')->getStatusCode());
    }

    public function testEditTopicSavesAndChangesTheContentEtag(): void
    {
        $this->seed();
        $this->login('ann@example.org');
        $id = (int) $this->db->query("SELECT id FROM topics WHERE `key` = 'risk-factors'")->fetchColumn();
        $before = (new \Hip\Content\ContentRepository($this->db))->fingerprint();
        sleep(1); // updated_at has one-second resolution

        $r = $this->submit("/admin/content/topics/$id", ['f' => ['title' => ['en' => 'Risks'], 'body' => ['en' => "- one\n- two"], 'sort_order' => '9', 'is_published' => '1']]);
        $this->assertSame(303, $r->getStatusCode());
        $row = $this->db->query("SELECT * FROM topics WHERE id = $id")->fetch();
        $this->assertSame('Risks', json_decode($row['title'], true)['en']);
        $this->assertSame(9, (int) $row['sort_order']);
        $this->assertNotSame($before, (new \Hip\Content\ContentRepository($this->db))->fingerprint());
    }

    public function testValidationErrorsKeepInputAndWriteNothing(): void
    {
        $this->seed();
        $this->login('ann@example.org');
        $id = (int) $this->db->query("SELECT id FROM topics WHERE `key` = 'risk-factors'")->fetchColumn();
        $r = $this->submit("/admin/content/topics/$id", ['f' => ['title' => ['en' => ''], 'body' => ['en' => 'kept text'], 'sort_order' => 'abc']]);
        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString('kept text', (string) $r->getBody());
        $this->assertSame('Risk Factors', json_decode($this->db->query("SELECT title FROM topics WHERE id = $id")->fetchColumn(), true)['en']);
    }

    public function testOtherLocalesSurviveAnEnglishOnlyEdit(): void
    {
        $this->seed();
        $this->login('ann@example.org');
        $id = (int) $this->db->query("SELECT id FROM topics WHERE `key` = 'risk-factors'")->fetchColumn();
        $this->db->exec("UPDATE topics SET title = JSON_OBJECT('en', 'Risk Factors', 'si', 'සිංහල') WHERE id = $id");
        $this->submit("/admin/content/topics/$id", ['f' => ['title' => ['en' => 'Risks'], 'body' => ['en' => 'x'], 'sort_order' => '1', 'is_published' => '1']]);
        $t = json_decode($this->db->query("SELECT title FROM topics WHERE id = $id")->fetchColumn(), true);
        $this->assertSame(['en' => 'Risks', 'si' => 'සිංහල'], $t);
    }

    public function testAddAndDeleteFaq(): void
    {
        $this->login('ann@example.org');
        $r = $this->submit('/admin/content/faqs', ['f' => ['question' => ['en' => 'Q?'], 'answer' => ['en' => 'A.'], 'sort_order' => '1', 'is_published' => '1']]);
        $this->assertSame(303, $r->getStatusCode());
        $id = (int) $this->db->query('SELECT id FROM faqs')->fetchColumn();
        $this->assertSame(200, $this->submit("/admin/content/faqs/$id/delete", [], ['HX-Request' => 'true'])->getStatusCode());
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM faqs')->fetchColumn());
    }

    public function testMessagesAndTargetsCannotBeAddedOrDeleted(): void
    {
        $this->seed();
        $this->login('ann@example.org');
        $this->assertSame(404, $this->call('GET', '/admin/content/messages/new')->getStatusCode());
        $id = (int) $this->db->query('SELECT id FROM sugar_targets')->fetchColumn();
        $this->assertSame(404, $this->submit("/admin/content/sugar-targets/$id/delete")->getStatusCode());
    }

    public function testSugarTargetRangeIsValidated(): void
    {
        $this->seed();
        $this->login('ann@example.org');
        $id = (int) $this->db->query("SELECT id FROM sugar_targets WHERE `key` = 'fasting'")->fetchColumn();
        $f = fn (string $lo, string $hi) => ['f' => ['label' => ['en' => 'Fasting glucose'], 'min_mgdl' => $lo, 'max_mgdl' => $hi, 'min_mmol' => '3.9', 'max_mmol' => '5.3']];
        $this->assertSame(422, $this->submit("/admin/content/sugar-targets/$id", $f('96', '95'))->getStatusCode());
        $this->assertSame(303, $this->submit("/admin/content/sugar-targets/$id", $f('72', '95'))->getStatusCode());
        $this->assertSame(72, (int) $this->db->query("SELECT min_mgdl FROM sugar_targets WHERE id = $id")->fetchColumn());
    }
}
