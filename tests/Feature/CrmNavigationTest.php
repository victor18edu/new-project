<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrmNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_agent_and_audit_links(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Agentes de IA')
            ->assertSee(route('web.whatsapp.agent.edit'), false)
            ->assertSee(route('web.whatsapp.agent.prospecting.edit'), false)
            ->assertSee('Auditoria')
            ->assertSee(route('web.audit-logs.index'), false)
            ->assertSee('Meu Perfil')
            ->assertSee(route('profile.show'), false);
    }

    public function test_non_admin_does_not_see_admin_only_links(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']));

        $this->get('/dashboard')
            ->assertOk()
            ->assertDontSee('Agentes de IA')
            ->assertDontSee(route('web.whatsapp.agent.edit'), false)
            ->assertDontSee(route('web.whatsapp.agent.prospecting.edit'), false)
            ->assertDontSee(route('web.audit-logs.index'), false)
            ->assertSee('Meu Perfil')
            ->assertSee(route('profile.show'), false);
    }

    public function test_whatsapp_block_is_visible_for_admin_without_inbox_access(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => false]));

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Agentes de IA')
            ->assertSee(route('web.whatsapp.agent.edit'), false)
            ->assertSee(route('web.whatsapp.agent.prospecting.edit'), false);
    }

    public function test_any_authenticated_user_can_open_own_profile(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'sales_rep']));

        $this->get('/user/profile')->assertOk();
    }
}
