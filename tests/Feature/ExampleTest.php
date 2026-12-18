<?php

namespace Tests\Feature;

use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 驗證首頁採購簽核列表可正常回應 200 OK。
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $this->seed(DemoDataSeeder::class);

        $response = $this->withoutVite()->get('/');

        $response->assertStatus(200);
    }
}
