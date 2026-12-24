<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\SkillSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SkillSuggestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SkillSeeder::class);
    }

    public function test_suggests_by_name_prefix_first(): void
    {
        $res = $this->actingAs(User::factory()->create())->fromSpa()->getJson('/api/v1/skills?q=py');

        $res->assertOk();
        $names = array_column($res->json('data'), 'name');
        $this->assertSame('Python', $names[0]);
        $this->assertContains('PyTorch', $names);
    }

    public function test_suggests_by_alias(): void
    {
        $res = $this->actingAs(User::factory()->create())->fromSpa()->getJson('/api/v1/skills?q=postgres');

        $this->assertContains('PostgreSQL', array_column($res->json('data'), 'name'));
    }

    public function test_like_wildcards_in_query_are_literal(): void
    {
        $this->actingAs(User::factory()->create())->fromSpa()->getJson('/api/v1/skills?q=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_requires_authentication(): void
    {
        $this->fromSpa()->getJson('/api/v1/skills?q=py')->assertUnauthorized();
    }
}
