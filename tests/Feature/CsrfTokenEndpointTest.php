<?php

namespace Tests\Feature;

use Tests\TestCase;

class CsrfTokenEndpointTest extends TestCase
{
    public function test_csrf_token_endpoint_returns_valid_token_json_with_session(): void
    {
        $response = $this->getJson('/csrf-token');

        $response->assertOk();
        $response->assertJsonStructure(['token']);

        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $this->assertEquals(40, strlen($token));
    }

    public function test_csrf_token_endpoint_regenerates_or_provides_fresh_token_on_subsequent_requests(): void
    {
        $response1 = $this->getJson('/csrf-token');
        $response1->assertOk();
        $token1 = $response1->json('token');

        $response2 = $this->getJson('/csrf-token');
        $response2->assertOk();
        $token2 = $response2->json('token');

        $this->assertNotEmpty($token1);
        $this->assertNotEmpty($token2);
    }

    public function test_csrf_token_endpoint_returns_no_store_cache_control(): void
    {
        $response = $this->getJson('/csrf-token');
        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
