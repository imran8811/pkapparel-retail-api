<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;

/**
 * Customer accounts through App::handle: signup, login, email confirmation, password reset, profile and addresses
 * (real routes, real database; emails go to the mail log). Accounts made here use @example.test addresses.
 */
final class AccountApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.80';

    private const EMAIL = 'ayesha-account@example.test';

    private const OTHER = 'bilal-account@example.test';

    private const PASSWORD = 'lahore summer 2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testSignupLoginAndEmailConfirmation(): void
    {
        $signup = $this->send('POST', '/v1/account/signup', ['name' => 'Ayesha Khan', 'email' => 'Ayesha-Account@Example.test', 'password' => self::PASSWORD]);
        self::assertSame(201, $signup->status(), $signup->body());
        $session = $signup->decoded()['data'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $session['token']);
        self::assertSame(['id', 'email', 'email_verified', 'name', 'created_at'], array_keys($session['customer']), 'Never the password hash');
        self::assertSame(self::EMAIL, $session['customer']['email'], 'Emails are kept in lower case');
        self::assertFalse($session['customer']['email_verified']);

        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['name' => 'Someone', 'email' => self::EMAIL, 'password' => self::PASSWORD])->status(), 'One account per email');
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['name' => 'Bilal', 'email' => self::OTHER, 'password' => self::OTHER])->status(), 'Not the email as password');
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['name' => 'Bilal', 'email' => self::OTHER, 'password' => 'short'])->status());
        self::assertSame(422, $this->send('POST', '/v1/account/signup', ['name' => 'Bot', 'email' => self::OTHER, 'password' => self::PASSWORD, 'fax_number' => '123'])->status(), 'The hidden trap field');

        // The confirmation email carries a single-use link.
        $token = $this->lastLink('verify-email', self::EMAIL);
        self::assertSame(200, $this->send('POST', '/v1/account/verify-email', ['token' => $token])->status());
        self::assertSame(200, $this->send('POST', '/v1/account/verify-email', ['token' => $token])->status(), 'Opening the link twice still counts');
        self::assertSame(400, $this->send('POST', '/v1/account/verify-email', ['token' => str_repeat('a', 64)])->status());

        $wrong = $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => 'not my password']);
        self::assertSame(401, $wrong->status());
        $login = $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(200, $login->status(), $login->body());
        $me = $this->send('GET', '/v1/account', null, $login->decoded()['data']['token'])->decoded()['data'];
        self::assertTrue($me['email_verified']);

        $this->db->execute("UPDATE customers SET status = 'blocked' WHERE email = ?", [self::EMAIL]);
        self::assertSame(403, $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->status());
        self::assertSame(401, $this->send('GET', '/v1/account', null, $login->decoded()['data']['token'])->status(), 'A blocked account is logged out at once');
    }

    public function testPasswordResetAndChange(): void
    {
        $first = $this->signup(self::EMAIL);
        $second = $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->decoded()['data']['token'];

        self::assertSame(204, $this->send('POST', '/v1/account/forgot-password', ['email' => 'nobody-here@example.test'])->status(), 'The same answer for unknown addresses');
        self::assertSame(204, $this->send('POST', '/v1/account/forgot-password', ['email' => self::EMAIL])->status());
        $token = $this->lastLink('reset-password', self::EMAIL);

        $reset = $this->send('POST', '/v1/account/reset-password', ['token' => $token, 'password' => 'a brand new password']);
        self::assertSame(200, $reset->status(), $reset->body());
        self::assertTrue($reset->decoded()['data']['customer']['email_verified'], 'The link reached the mailbox, which proves the address');
        self::assertSame(401, $this->send('GET', '/v1/account', null, $first)->status(), 'A reset ends the other sessions');
        self::assertSame(400, $this->send('POST', '/v1/account/reset-password', ['token' => $token, 'password' => 'yet another password'])->status(), 'Single use');

        $current = $reset->decoded()['data']['token'];
        $wrong = $this->send('PUT', '/v1/account/password', ['current_password' => self::PASSWORD, 'password' => 'one more password'], $current);
        self::assertSame(422, $wrong->status());
        self::assertSame(204, $this->send('PUT', '/v1/account/password', ['current_password' => 'a brand new password', 'password' => 'one more password'], $current)->status());
        self::assertSame(200, $this->send('GET', '/v1/account', null, $current)->status(), 'The current session stays');
        self::assertSame(401, $this->send('GET', '/v1/account', null, $second)->status());
    }

    public function testProfileAndAddresses(): void
    {
        $token = $this->signup(self::EMAIL);
        $other = $this->signup(self::OTHER);

        $renamed = $this->send('PUT', '/v1/account', ['name' => 'Ayesha K.', 'email' => self::EMAIL], $token);
        self::assertSame('Ayesha K.', $renamed->decoded()['data']['name']);
        $noPassword = $this->send('PUT', '/v1/account', ['name' => 'Ayesha K.', 'email' => 'ayesha-new@example.test'], $token);
        self::assertSame(422, $noPassword->status(), 'A new email address needs the current password');
        $taken = $this->send('PUT', '/v1/account', ['name' => 'Ayesha K.', 'email' => self::OTHER, 'current_password' => self::PASSWORD], $token);
        self::assertSame(422, $taken->status());

        $address = ['name' => 'Ayesha Khan', 'phone' => '0300-1234567', 'line1' => 'House 12, Street 5', 'line2' => 'DHA Phase 5', 'city' => 'Lahore', 'postal_code' => '54000'];
        $first = $this->send('POST', '/v1/account/addresses', $address, $token);
        self::assertSame(201, $first->status(), $first->body());
        self::assertTrue($first->decoded()['data']['is_default'], 'The first address is the default');
        $second = $this->send('POST', '/v1/account/addresses', ['city' => 'Karachi', 'is_default' => true] + $address, $token)->decoded()['data'];
        $list = $this->send('GET', '/v1/account/addresses', null, $token)->decoded()['data'];
        self::assertSame([$second['id'], $first->decoded()['data']['id']], array_column($list, 'id'), 'The default first');

        $badPostcode = $this->send('POST', '/v1/account/addresses', ['postal_code' => '5400'] + $address, $token);
        self::assertSame('Use the 5-digit postal code, or leave it empty.', $badPostcode->decoded()['error']['fields']['postal_code']);
        self::assertSame(404, $this->send('PUT', "/v1/account/addresses/{$second['id']}", $address, $other)->status(), 'Nobody reaches another customer\'s address');
        self::assertSame(404, $this->send('DELETE', "/v1/account/addresses/{$second['id']}", null, $other)->status());

        self::assertSame(204, $this->send('DELETE', "/v1/account/addresses/{$second['id']}", null, $token)->status());
        $left = $this->send('GET', '/v1/account/addresses', null, $token)->decoded()['data'];
        self::assertTrue($left[0]['is_default'], 'Deleting the default makes another one the default');
    }

    private function signup(string $email): string
    {
        $response = $this->send('POST', '/v1/account/signup', ['name' => 'Test Customer', 'email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(201, $response->status(), $response->body());

        return $response->decoded()['data']['token'];
    }

    /** The token of the latest link of this kind emailed to the address (MAIL_DRIVER=log writes emails to the mail log). */
    private function lastLink(string $path, string $email): string
    {
        $log = (string) @file_get_contents(dirname(__DIR__, 2) . '/storage/logs/mail-' . gmdate('Y-m-d') . '.log');
        $token = null;
        foreach (explode('==== ', $log) as $entry) {
            if (str_contains($entry, "To: {$email}") && preg_match("#/{$path}\\?token=([a-f0-9]{64})#", $entry, $match) === 1) {
                $token = $match[1];
            }
        }
        self::assertNotNull($token, "No {$path} link was emailed to {$email}");

        return $token;
    }

    /** @param array<string, mixed>|null $body JSON body; for GET requests, the query string */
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
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'customer' AND user_id IN (SELECT id FROM customers WHERE email LIKE '%-account@example.test' OR email = 'ayesha-new@example.test')");
        $this->db->execute("DELETE FROM customers WHERE email LIKE '%-account@example.test' OR email = 'ayesha-new@example.test'");
        $limiter = new RateLimiter($this->db);
        foreach (['signup:', 'customer-login-ip:', 'forgot-ip:', 'reset-ip:'] as $prefix) {
            $limiter->clear($prefix . self::TEST_IP);
        }
        foreach ([self::EMAIL, self::OTHER, 'nobody-here@example.test'] as $email) {
            $limiter->clear('customer-login:' . $email);
            $limiter->clear('forgot:' . $email);
        }
    }
}
