<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HorizonAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_horizon_dashboard_and_api_are_closed_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->get('/horizon')->assertForbidden();
        $this->getJson('/horizon/api/stats')->assertForbidden();
    }

    public function test_guests_and_members_cannot_access_horizon_even_locally(): void
    {
        $this->app['env'] = 'local';

        $this->get('/horizon')->assertForbidden();
        $this->signIn(User::factory()->create());
        $this->get('/horizon')->assertForbidden();
        $this->getJson('/horizon/api/stats')->assertForbidden();
    }

    public function test_administrators_can_access_the_horizon_dashboard(): void
    {
        $this->app['env'] = 'production';
        $this->signIn(User::factory()->admin()->create());

        $this->get('/horizon')->assertOk();
    }
}
