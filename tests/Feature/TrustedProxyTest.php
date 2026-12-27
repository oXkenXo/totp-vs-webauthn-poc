<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('test-origin', fn () => request()->getSchemeAndHttpHost());
    }

    public function test_https_is_recognised_behind_the_local_tunnel(): void
    {
        $this->get('http://example.com/test-origin', ['X-Forwarded-Proto' => 'https'])->assertContent('https://example.com');
    }

    public function test_forwarded_headers_from_other_addresses_are_ignored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('http://example.com/test-origin', ['X-Forwarded-Proto' => 'https'])
            ->assertContent('http://example.com');
    }

    public function test_the_hosting_proxy_can_be_trusted_by_configuration(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('http://example.com/test-origin', ['X-Forwarded-Proto' => 'https'])
            ->assertContent('https://example.com');
    }
}
