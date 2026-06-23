<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class SecurityTest extends TestCase
{
    /**
     * SEC-6: every response carries the hardening headers, on success...
     */
    public function test_security_headers_present_on_success_response(): void
    {
        $response = $this->post('/reset');

        $response->assertStatus(200);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
    }

    /**
     * ...and on error responses too (the headers are additive, never status/body bound).
     */
    public function test_security_headers_present_on_error_response(): void
    {
        $this->post('/reset');

        $response = $this->getJson('/balance?account_id=missing');

        $response->assertStatus(404);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
    }

    /**
     * SEC-5: the throttle is applied to the api group — it advertises the generous
     * per-minute cap, proving the limiter is active without issuing 120 requests.
     */
    public function test_api_group_is_throttled(): void
    {
        $response = $this->post('/reset');

        $response->assertHeader('X-RateLimit-Limit', 120);
    }
}
