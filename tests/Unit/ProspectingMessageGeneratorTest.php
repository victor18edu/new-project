<?php

namespace Tests\Unit;

use App\Models\Contact;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\WhatsAppAgent;
use App\Services\WhatsAppAgent\ProspectingMessageGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProspectingMessageGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_uses_agent_prompt_and_service_catalog(): void
    {
        Http::fake([
            'https://api.groq.test/*' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'Olá, Maria! Podemos conversar sobre seu projeto?']],
                ],
            ], 200),
        ]);

        config()->set('services.groq.key', 'test-key');
        config()->set('services.groq.base_url', 'https://api.groq.test/openai/v1');
        config()->set('services.groq.model', 'test-model');

        WhatsAppAgent::query()->create([
            'name' => 'Suporte',
            'type' => WhatsAppAgent::TYPE_SUPPORT,
            'provider' => WhatsAppAgent::PROVIDER_GROQ,
            'is_active' => true,
        ]);

        $agent = WhatsAppAgent::query()->create([
            'name' => 'Prospecção',
            'type' => WhatsAppAgent::TYPE_PROSPECTING,
            'provider' => WhatsAppAgent::PROVIDER_GROQ,
            'is_active' => true,
            'system_prompt' => 'Prompt de prospecção customizado.',
        ]);

        $category = ServiceCategory::query()->create(['name' => 'Desenvolvimento', 'slug' => 'desenvolvimento', 'is_active' => true]);
        Service::query()->create([
            'category_id' => $category->id,
            'name' => 'Site Estatico',
            'slug' => 'site-estatico',
            'description' => 'Site simples para apresentação.',
            'base_price' => 2500,
            'pricing_type' => 'one_off',
            'is_active' => true,
        ]);

        $contact = Contact::factory()->create(['name' => 'Maria Silva']);

        $result = (new ProspectingMessageGenerator())->generate($agent, $contact, 'Oi {primeiro_nome}, tudo bem?');

        $this->assertSame('Olá, Maria! Podemos conversar sobre seu projeto?', $result);

        Http::assertSent(function ($request) {
            $system = (string) data_get($request->data(), 'messages.0.content');
            $user = (string) data_get($request->data(), 'messages.1.content');

            return str_contains($system, 'Prompt de prospecção customizado.')
                && str_contains($system, 'CATÁLOGO DE PRODUTOS/SERVIÇOS CADASTRADOS (FONTE DE VERDADE)')
                && str_contains($system, 'Site Estatico')
                && str_contains($system, 'R$ 2.500,00')
                && str_contains($user, 'Maria Silva')
                && str_contains($user, 'Oi {primeiro_nome}, tudo bem?');
        });
    }

    public function test_generate_returns_null_when_no_api_key_is_available(): void
    {
        config()->set('services.groq.key', null);

        $agent = WhatsAppAgent::query()->create([
            'name' => 'Prospecção',
            'type' => WhatsAppAgent::TYPE_PROSPECTING,
            'provider' => WhatsAppAgent::PROVIDER_GROQ,
            'is_active' => true,
        ]);
        $contact = Contact::factory()->create(['name' => 'Maria Silva']);

        Http::fake();

        $result = (new ProspectingMessageGenerator())->generate($agent, $contact, 'Oi');

        $this->assertNull($result);
        Http::assertNothingSent();
    }
}