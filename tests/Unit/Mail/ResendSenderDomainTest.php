<?php

namespace Tests\Unit\Mail;

use App\Support\Mail\ResendSenderDomain;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ResendSenderDomainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['resend.api_key' => 're_test', 'cache.default' => 'array', 'mail.verified_domain' => null]);
        Cache::flush();
    }

    private function fakeDomains(array $rows): void
    {
        Http::fake(['api.resend.com/domains' => Http::response(['data' => $rows])]);
    }

    public function test_unverified_domain_is_moved_to_the_matching_verified_one(): void
    {
        $this->fakeDomains([
            ['name' => 'other.org', 'status' => 'verified'],
            ['name' => 'odl-esut.qverselearning.org', 'status' => 'verified'],
            ['name' => 'odl.esut.edu.ng', 'status' => 'pending'],
        ]);

        $this->assertSame('no-reply@odl-esut.qverselearning.org', app(ResendSenderDomain::class)->resolve('no-reply@odl.esut.edu.ng'));
    }

    public function test_verified_domain_is_kept(): void
    {
        $this->fakeDomains([['name' => 'odl-esut.qverselearning.org', 'status' => 'verified']]);

        $this->assertSame('no-reply@odl-esut.qverselearning.org', app(ResendSenderDomain::class)->resolve('no-reply@odl-esut.qverselearning.org'));
    }

    public function test_any_domain_falls_back_to_a_verified_one(): void
    {
        $this->fakeDomains([['name' => 'mail.example.net', 'status' => 'verified']]);

        $this->assertSame('hello@mail.example.net', app(ResendSenderDomain::class)->resolve('hello@example.com'));
    }

    public function test_restricted_key_uses_configured_fallback(): void
    {
        Http::fake(['api.resend.com/domains' => Http::response(['name' => 'restricted_api_key'], 401)]);
        config(['mail.verified_domain' => 'odl-esut.qverselearning.org']);

        $this->assertSame('no-reply@odl-esut.qverselearning.org', app(ResendSenderDomain::class)->resolve('no-reply@odl.esut.edu.ng'));
    }

    public function test_outgoing_mail_from_is_rewritten(): void
    {
        $this->fakeDomains([['name' => 'odl-esut.qverselearning.org', 'status' => 'verified']]);
        config(['mail.default' => 'resend']);

        $message = (new \Symfony\Component\Mime\Email())->from(new \Symfony\Component\Mime\Address('no-reply@odl.esut.edu.ng', 'ESUT'));
        event(new \Illuminate\Mail\Events\MessageSending($message));

        $this->assertSame('no-reply@odl-esut.qverselearning.org', $message->getFrom()[0]->getAddress());
        $this->assertSame('ESUT', $message->getFrom()[0]->getName());
    }
}
