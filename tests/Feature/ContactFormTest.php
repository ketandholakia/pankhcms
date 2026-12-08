<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Models\ContactMessage;
use flight\net\Request;
use flight\util\Collection;

class ContactFormTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        putenv('PHPUNIT_TEST=1');

        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '';
        session_init();
        $_SESSION['contact_captcha_expected'] = '7';

        ContactMessage::query()->delete();
    }

    protected function tearDown(): void
    {
        ContactMessage::query()->delete();
        unset($_SESSION['contact_captcha_expected']);
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);

        // Reset per-IP rate limit files used by the tests
        $rateDir = dirname(__DIR__, 2) . '/storage/cache/contact_rate/';
        foreach (glob($rateDir . '*.json') ?: [] as $file) {
            @unlink($file);
        }

        putenv('PHPUNIT_TEST');
        parent::tearDown();
    }

    private function submitRequest(array $data): void
    {
        $request = new Request();
        $request->url = '/contact';
        $request->method = 'POST';
        $request->ip = $_SERVER['REMOTE_ADDR'];
        $request->user_agent = 'phpunit';
        $request->data = new Collection($data);

        $engine = \Flight::app();
        $loaderProp = (new \ReflectionClass($engine))->getProperty('loader');
        $loader = $loaderProp->getValue($engine);
        $instancesProp = (new \ReflectionClass($loader))->getProperty('instances');
        $instances = $instancesProp->getValue($loader);
        $instances['request'] = $request;
        $instancesProp->setValue($loader, $instances);
    }

    private function callSubmit(array $data): void
    {
        $this->submitRequest($data);
        \Flight::response()->status(200)->clearBody();
        \App\Controllers\ContactController::submit();
    }

    private function assertFreshCaptchaInSession(): string
    {
        // Every submission attempt (failed or successful) leaves a fresh,
        // numeric expected answer in the session.
        $this->assertArrayHasKey('contact_captcha_expected', $_SESSION);
        $expected = (string) $_SESSION['contact_captcha_expected'];
        $this->assertNotSame('', $expected);
        $this->assertSame($expected, (string) (int) $expected, 'expected captcha must be numeric');

        return $expected;
    }

    public function test_happy_path_creates_message()
    {
        $this->callSubmit([
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'subject' => 'Hello',
            'message' => 'A friendly message.',
            'captcha' => '7',
            'website' => '',
        ]);

        $this->assertSame(200, \Flight::response()->status());

        $message = ContactMessage::where('email', 'jane@example.com')->first();
        $this->assertNotNull($message);
        $this->assertSame('Jane Doe', $message->name);
        // Privacy default: the stored IP is anonymized (last octet removed).
        $this->assertSame('203.0.113.x', $message->ip);
        // The answered question is spent; a fresh one waits in the session
        // and travels to the form in the success JSON.
        $expected = $this->assertFreshCaptchaInSession();
        $body = json_decode((string) \Flight::response()->getBody(), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('captcha', $body);
        $this->assertSame((int) $expected, (int) $body['captcha']['a'] + (int) $body['captcha']['b']);
    }

    public function test_wrong_captcha_is_rejected()
    {
        $this->callSubmit([
            'name' => 'Jane Doe',
            'email' => 'jane2@example.com',
            'message' => 'Hello',
            'captcha' => '999',
            'website' => '',
        ]);

        $this->assertSame(422, \Flight::response()->status());
        $this->assertSame(0, ContactMessage::count());
        // The old guess is burned, but the session immediately holds a
        // fresh numeric question (surfaced to the form via JSON).
        $expected = $this->assertFreshCaptchaInSession();
        $body = json_decode((string) \Flight::response()->getBody(), true);
        $this->assertIsArray($body);
        $this->assertArrayHasKey('captcha', $body);
        $this->assertSame((int) $expected, (int) $body['captcha']['a'] + (int) $body['captcha']['b']);
    }

    public function test_wrong_guess_then_correct_new_answer_succeeds()
    {
        // First attempt: wrong answer.
        $this->callSubmit([
            'name' => 'Jane Doe',
            'email' => 'jane2@example.com',
            'message' => 'Hello',
            'captcha' => '999',
            'website' => '',
        ]);
        $this->assertSame(422, \Flight::response()->status());

        // The 422 response carries the fresh question; the session holds
        // its expected answer. Submitting with THAT value succeeds —
        // the retry loop works without a page reload. (Using the session
        // value keeps this test immune to the random answer coinciding
        // with the old one.)
        $freshExpected = $this->assertFreshCaptchaInSession();

        $this->callSubmit([
            'name' => 'Jane Doe',
            'email' => 'jane2@example.com',
            'message' => 'Hello',
            'captcha' => $freshExpected,
            'website' => '',
        ]);

        $this->assertSame(200, \Flight::response()->status());
        $this->assertSame(1, ContactMessage::count());
        $this->assertFreshCaptchaInSession();
    }

    public function test_array_payload_returns_422_not_500()
    {
        $this->callSubmit([
            'name' => ['injected', 'array'],
            'email' => 'jane@example.com',
            'message' => 'Hello',
            'captcha' => '7',
            'website' => '',
        ]);

        $this->assertSame(422, \Flight::response()->status());
        $this->assertSame(0, ContactMessage::count());
    }

    public function test_oversized_fields_are_rejected()
    {
        $this->callSubmit([
            'name' => 'Jane Doe',
            'email' => 'jane4@example.com',
            'message' => str_repeat('a', 5001),
            'captcha' => '7',
            'website' => '',
        ]);

        $this->assertSame(422, \Flight::response()->status());
        $this->assertSame(0, ContactMessage::count());
    }

    public function test_missing_captcha_is_rejected()
    {
        $this->callSubmit([
            'name' => 'Jane Doe',
            'email' => 'jane3@example.com',
            'message' => 'Hello',
            'website' => '',
        ]);

        $this->assertSame(422, \Flight::response()->status());
        $this->assertSame(0, ContactMessage::count());
    }

    public function test_honeypot_is_rejected()
    {
        $this->callSubmit([
            'name' => 'Bot',
            'email' => 'bot@example.com',
            'message' => 'spam',
            'captcha' => '7',
            'website' => 'http://spam.example',
        ]);

        $this->assertSame(422, \Flight::response()->status());
        $this->assertSame(0, ContactMessage::count());
    }

    public function test_rate_limit_blocks_after_five_submissions()
    {
        $payload = [
            'name' => 'Flood',
            'email' => 'flood@example.com',
            'message' => 'Hello',
            'captcha' => '7',
            'website' => '',
        ];

        for ($i = 0; $i < 5; $i++) {
            $_SESSION['contact_captcha_expected'] = '7';
            $this->callSubmit($payload);
        }

        $_SESSION['contact_captcha_expected'] = '7';
        $this->callSubmit($payload);

        $this->assertSame(429, \Flight::response()->status());
        $this->assertSame(5, ContactMessage::count());
    }

    public function test_contact_form_plugin_is_gone_and_core_contact_route_serves()
    {
        // plugins/ContactForm rendered a view on no Blade path and
        // shadowed nothing: the core GET/POST /contact routes are the
        // real implementation. The plugin must stay removed.
        $this->assertDirectoryDoesNotExist(dirname(__DIR__, 2) . '/plugins/ContactForm');
        $this->assertFalse(class_exists('ContactFormPlugin'));
    }
}
