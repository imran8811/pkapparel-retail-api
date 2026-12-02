<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\Settings;
use App\Models\StaffUser;

/** The admin API through App::handle: login, staff accounts and settings (real routes, real database). */
final class AdminApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.78'; // TEST-NET address

    private const PASSWORD = 'correct horse battery';

    private const FIRST = 'first@example.test';

    private const SECOND = 'second@example.test';

    private const ADDED = 'added@example.test';

    /** @var array<string, mixed> */
    private array $savedSettings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();

        $staff = $this->app->container->get(StaffUser::class);
        $staff->create('First Tester', self::FIRST, self::PASSWORD);
        $staff->create('Second Tester', self::SECOND, self::PASSWORD);

        $settings = $this->app->container->get(Settings::class);
        $this->savedSettings = ['company' => $settings->get('company'), 'contact' => $settings->get('contact'), 'delivery' => $settings->get('delivery')];
    }

    protected function tearDown(): void
    {
        $settings = $this->app->container->get(Settings::class);
        foreach ($this->savedSettings as $group => $value) {
            $settings->set($group, $value);
        }
        $this->cleanUp();
    }

    public function testLoginMeAndLogout(): void
    {
        $wrong = $this->send('POST', '/v1/admin/auth/login', ['email' => self::FIRST, 'password' => 'nope']);
        self::assertSame(401, $wrong->status());
        self::assertSame('invalid_credentials', $wrong->decoded()['error']['code']);

        $token = $this->login(self::FIRST);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $stored = $this->db->fetchValue('SELECT token_hash FROM auth_tokens WHERE token_hash = ?', [hash('sha256', $token)]);
        self::assertNotNull($stored, 'Only the hash of the token is stored');

        $me = $this->send('GET', '/v1/admin/auth/me', null, $token)->decoded()['data'];
        self::assertSame(['id', 'name', 'email'], array_keys($me));
        self::assertSame(self::FIRST, $me['email']);

        self::assertSame(204, $this->send('POST', '/v1/admin/auth/logout', null, $token)->status());
        $after = $this->send('GET', '/v1/admin/auth/me', null, $token);
        self::assertSame(401, $after->status());
        self::assertSame('session_expired', $after->decoded()['error']['code']);
    }

    public function testAdminRoutesNeedAValidToken(): void
    {
        self::assertSame(401, $this->send('GET', '/v1/admin/staff')->status());
        self::assertSame(401, $this->send('GET', '/v1/admin/staff', null, str_repeat('a', 64))->status());

        $noClientKey = $this->app->handle(new Request('POST', '/v1/admin/auth/login', [], ['content-type' => 'application/json'], '{}'));
        self::assertSame(401, $noClientKey->status());
    }

    public function testSwitchedOffAccountsAreLockedOutImmediately(): void
    {
        $first = $this->login(self::FIRST);
        $second = $this->login(self::SECOND);
        $secondId = (int) $this->db->fetchValue('SELECT id FROM staff_users WHERE email = ?', [self::SECOND]);

        $off = $this->send('PUT', "/v1/admin/staff/{$secondId}", ['name' => 'Second Tester', 'is_active' => false], $first);
        self::assertSame(200, $off->status(), $off->body());
        self::assertFalse($off->decoded()['data']['is_active']);

        self::assertSame(401, $this->send('GET', '/v1/admin/auth/me', null, $second)->status());
        self::assertSame(401, $this->send('POST', '/v1/admin/auth/login', ['email' => self::SECOND, 'password' => self::PASSWORD])->status());
    }

    public function testNobodyCanSwitchOffTheirOwnAccount(): void
    {
        $token = $this->login(self::FIRST);
        $id = (int) $this->db->fetchValue('SELECT id FROM staff_users WHERE email = ?', [self::FIRST]);

        $response = $this->send('PUT', "/v1/admin/staff/{$id}", ['name' => 'First Tester', 'is_active' => false], $token);
        self::assertSame(422, $response->status());
        self::assertArrayHasKey('is_active', $response->decoded()['error']['fields']);
        self::assertSame(1, (int) $this->db->fetchValue('SELECT is_active FROM staff_users WHERE id = ?', [$id]));

        $own = $this->send('POST', "/v1/admin/staff/{$id}/reset-password", null, $token);
        self::assertSame(409, $own->status());
    }

    public function testAddingAnAccountAndResettingItsPassword(): void
    {
        $token = $this->login(self::FIRST);

        $created = $this->send('POST', '/v1/admin/staff', ['name' => 'Added Person', 'email' => strtoupper(self::ADDED)], $token);
        self::assertSame(201, $created->status(), $created->body());
        $data = $created->decoded()['data'];
        self::assertSame(self::ADDED, $data['staff']['email'], 'Emails are stored in lower case');
        self::assertSame(16, strlen($data['password']));
        self::assertArrayNotHasKey('password_hash', $data['staff']);

        $again = $this->send('POST', '/v1/admin/staff', ['name' => 'Someone Else', 'email' => self::ADDED], $token);
        self::assertSame(422, $again->status());

        $session = $this->login(self::ADDED, $data['password']);
        $reset = $this->send('POST', "/v1/admin/staff/{$data['staff']['id']}/reset-password", null, $token);
        self::assertSame(200, $reset->status());
        self::assertSame(401, $this->send('GET', '/v1/admin/auth/me', null, $session)->status(), 'A reset ends the account\'s sessions');
        $this->login(self::ADDED, $reset->decoded()['data']['password']);

        $list = $this->send('GET', '/v1/admin/staff', null, $token)->decoded()['data'];
        self::assertContains(self::ADDED, array_column($list, 'email'));
    }

    public function testLoginIsRateLimitedPerAccount(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->send('POST', '/v1/admin/auth/login', ['email' => self::SECOND, 'password' => 'wrong-' . $i]);
        }

        $blocked = $this->send('POST', '/v1/admin/auth/login', ['email' => self::SECOND, 'password' => self::PASSWORD]);
        self::assertSame(429, $blocked->status());
        self::assertArrayHasKey('Retry-After', $blocked->headers());
    }

    public function testChangingThePasswordEndsOtherSessions(): void
    {
        $first = $this->login(self::SECOND);
        $second = $this->login(self::SECOND);

        $wrong = $this->send('PUT', '/v1/admin/auth/password', ['current_password' => 'nope', 'password' => 'a much longer secret'], $first);
        self::assertSame(422, $wrong->status());

        $changed = $this->send('PUT', '/v1/admin/auth/password', ['current_password' => self::PASSWORD, 'password' => 'a much longer secret'], $first);
        self::assertSame(204, $changed->status());
        self::assertSame(200, $this->send('GET', '/v1/admin/auth/me', null, $first)->status(), 'The current session stays');
        self::assertSame(401, $this->send('GET', '/v1/admin/auth/me', null, $second)->status(), 'Other sessions end');
    }

    public function testCompanyAndContactSettings(): void
    {
        $token = $this->login(self::FIRST);

        $settings = $this->send('GET', '/v1/admin/settings', null, $token)->decoded()['data'];
        self::assertSame(['company', 'contact', 'delivery', 'newsletter'], array_keys($settings));

        $company = $this->send('PUT', '/v1/admin/settings/company', [
            'name' => 'PK Apparel',
            'legal_name' => '',
            'address' => 'Ferozepur Road',
            'city' => 'Lahore',
            'postal_code' => '54000',
        ], $token);
        self::assertSame(200, $company->status(), $company->body());
        self::assertNull($company->decoded()['data']['legal_name'], 'An empty field is stored as null');

        $badContact = $this->send('PUT', '/v1/admin/settings/contact', ['phone' => 'call us', 'whatsapp' => '0300 abc', 'email' => 'nope'], $token);
        self::assertSame(422, $badContact->status());
        self::assertSame(['phone', 'whatsapp', 'email'], array_keys($badContact->decoded()['error']['fields']));

        $contact = $this->send('PUT', '/v1/admin/settings/contact', ['phone' => '0300-1234567', 'whatsapp' => '+92 300 1234567', 'email' => 'Shop@Example.TEST'], $token);
        self::assertSame(200, $contact->status(), $contact->body());
        self::assertSame(['phone' => '0300-1234567', 'whatsapp' => '923001234567', 'email' => 'shop@example.test'], $contact->decoded()['data']);
        // assertEquals: MySQL stores JSON objects with their keys re-sorted (email, phone, whatsapp).
        self::assertEquals($contact->decoded()['data'], $this->app->container->get(Settings::class)->get('contact'));

        self::assertSame(404, $this->send('PUT', '/v1/admin/settings/bank', [], $token)->status());
    }

    private function login(string $email, string $password = self::PASSWORD): string
    {
        $response = $this->send('POST', '/v1/admin/auth/login', ['email' => $email, 'password' => $password]);
        self::assertSame(200, $response->status(), $response->body());

        return $response->decoded()['data']['token'];
    }

    /**
     * @param array<string, mixed>|null $body JSON body; for GET requests, the query string
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null): Response
    {
        $headers = ['x-client-key' => $this->app->config()->string('client_key'), 'x-client-ip' => self::TEST_IP];
        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }
        if ($method === 'GET') {
            return $this->app->handle(new Request('GET', $path, $body ?? [], $headers));
        }
        $headers['content-type'] = 'application/json';

        return $this->app->handle(new Request($method, $path, [], $headers, $body === null ? '' : (string) json_encode($body)));
    }

    private function cleanUp(): void
    {
        $emails = [self::FIRST, self::SECOND, self::ADDED];
        $marks = implode(',', array_fill(0, count($emails), '?'));
        $this->db->execute(
            "DELETE FROM auth_tokens WHERE user_type = 'staff' AND user_id IN (SELECT id FROM staff_users WHERE email IN ({$marks}))",
            $emails,
        );
        $this->db->execute("DELETE FROM staff_users WHERE email IN ({$marks})", $emails);

        $limiter = new RateLimiter($this->db);
        $limiter->clear('staff-login-ip:' . self::TEST_IP);
        foreach ($emails as $email) {
            $limiter->clear('staff-login:' . $email);
        }
    }
}
