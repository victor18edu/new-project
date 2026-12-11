<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsAppAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppAgentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_view_agent_settings(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'sales_rep']));

        $this->get('/whatsapp/agente')->assertForbidden();
        $this->get('/whatsapp/agente/prospeccao')->assertForbidden();
    }

    public function test_non_admin_cannot_update_agent_settings(): void
    {
        $agent = $this->supportAgent(['system_prompt' => 'Prompt original']);
        $prospecting = $this->prospectingAgent(['system_prompt' => 'Prompt de prospecção original']);

        $this->actingAs(User::factory()->create(['role' => 'manager']));

        $this->put('/whatsapp/agente', $this->supportPayload(['system_prompt' => 'Prompt alterado']))
            ->assertForbidden();

        $this->assertSame('Prompt original', $agent->fresh()->system_prompt);

        $this->put('/whatsapp/agente/prospeccao', ['system_prompt' => 'Prompt invadido'])
            ->assertForbidden();

        $this->assertSame('Prompt de prospecção original', $prospecting->fresh()->system_prompt);
    }

    public function test_admin_can_view_agent_settings(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->get('/whatsapp/agente')->assertOk();
        $this->get('/whatsapp/agente/prospeccao')->assertOk();
    }

    public function test_admin_can_update_support_agent_settings(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->put('/whatsapp/agente', $this->supportPayload(['system_prompt' => 'Novo prompt']))
            ->assertRedirect(route('web.whatsapp.agent.edit'));

        $this->assertDatabaseHas('whatsapp_agents', [
            'type' => WhatsAppAgent::TYPE_SUPPORT,
            'system_prompt' => 'Novo prompt',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function supportAgent(array $attributes = []): WhatsAppAgent
    {
        return WhatsAppAgent::query()->create(array_merge([
            'name' => 'Agente Suporte',
            'type' => WhatsAppAgent::TYPE_SUPPORT,
            'provider' => WhatsAppAgent::PROVIDER_RULES,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function prospectingAgent(array $attributes = []): WhatsAppAgent
    {
        return WhatsAppAgent::query()->create(array_merge([
            'name' => 'Agente Prospecção',
            'type' => WhatsAppAgent::TYPE_PROSPECTING,
            'provider' => WhatsAppAgent::PROVIDER_RULES,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function supportPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Agente Suporte',
            'provider' => 'rules',
            'is_active' => 1,
            'system_prompt' => 'Prompt do suporte',
            'fallback_message' => 'Fallback',
            'inactivity_minutes' => 15,
            'cooldown_seconds' => 60,
            'context_messages' => 10,
            'reply_when_no_human_attendance' => 1,
            'reply_when_human_inactive' => 1,
            'model' => null,
            'base_url' => null,
            'api_key' => null,
        ], $overrides);
    }
}
