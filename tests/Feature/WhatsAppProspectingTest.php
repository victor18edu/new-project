<?php

namespace Tests\Feature;

use App\Jobs\GenerateWhatsAppAgentReplyJob;
use App\Jobs\SendProspectingMessageJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\User;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppInstance;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppProspect;
use App\Support\ProspectingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppProspectingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.evolution.webhook_token', 'webhook-token');

        // Monday 10:00 in America/Sao_Paulo (UTC-3).
        Carbon::setTestNow(Carbon::parse('2026-12-07 13:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_support_job_never_uses_the_prospecting_agent(): void
    {
        Queue::fake();

        $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();

        $incoming = $this->inboundMessage($contact, $instance, 'Oi, tudo bem?');

        $this->runSupportJob($incoming);

        $this->assertSame(0, WhatsAppMessage::query()
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->count());
    }

    public function test_prospecting_page_renders_for_an_operator(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->prospectingAgent();
        $this->whatsappInstance();
        $this->contact();

        $this->actingAs($admin)
            ->get(route('web.whatsapp.prospecting.index'))
            ->assertOk()
            ->assertSee('Prospecção WhatsApp');
    }

    public function test_manual_start_creates_a_prospect_and_queues_the_first_message(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $agent = $this->prospectingAgent();
        $instance = $this->whatsappInstance();
        $contact = $this->contact();

        $this->actingAs($admin)
            ->post(route('web.whatsapp.prospecting.store'), [
                'contact_ids' => [$contact->id],
                'instance_id' => $instance->id,
                'use_ai' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $prospect = WhatsAppProspect::query()->firstOrFail();

        $this->assertSame($contact->id, $prospect->contact_id);
        $this->assertSame($instance->id, $prospect->whatsapp_instance_id);
        $this->assertSame($agent->id, $prospect->agent_id);
        $this->assertSame(WhatsAppProspect::STATUS_QUEUED, $prospect->status);
        $this->assertNotNull($prospect->batch_id);
        $this->assertTrue((bool) data_get($prospect->metadata, 'use_ai'));

        Queue::assertPushed(SendProspectingMessageJob::class, fn (SendProspectingMessageJob $job): bool => $job->prospectId === $prospect->id && $job->step === 0);
    }

    public function test_job_sends_the_rendered_template_and_schedules_the_first_follow_up(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance);

        $this->runProspectingJob($prospect);

        $message = WhatsAppMessage::query()
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->firstOrFail();

        $this->assertStringContainsString('Maria', $message->body);
        $this->assertStringContainsString('Empresa Teste', $message->body);
        $this->assertSame('prospecting_agent', data_get($message->metadata, 'source'));
        $this->assertSame($prospect->id, data_get($message->metadata, 'prospect_id'));
        $this->assertSame(0, data_get($message->metadata, 'step'));

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_ACTIVE, $prospect->status);
        $this->assertSame(1, $prospect->step);
        $this->assertSame(1, $prospect->attempts);
        $this->assertNotNull($prospect->last_sent_at);
        $this->assertTrue($prospect->next_send_at->equalTo(now()->addHours(24)));

        Queue::assertPushed(SendProspectingMessageJob::class, fn (SendProspectingMessageJob $job): bool => $job->prospectId === $prospect->id && $job->step === 1);
        Queue::assertPushed(SendWhatsAppMessageJob::class);
    }

    public function test_job_sends_the_follow_up_template(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 1,
            'attempts' => 1,
        ]);

        $this->runProspectingJob($prospect, 1);

        $message = WhatsAppMessage::query()
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->firstOrFail();

        $this->assertStringContainsString('chegou a ver minha mensagem', $message->body);
        $this->assertSame(1, data_get($message->metadata, 'step'));

        $prospect->refresh();

        $this->assertSame(2, $prospect->step);
        $this->assertTrue($prospect->next_send_at->equalTo(now()->addHours(72)));
    }

    public function test_inbound_reply_pauses_followups_and_dispatches_leo_without_letting_iris_intrude(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 1,
        ]);

        $this->postJson('/api/v1/whatsapp/webhook', $this->webhook('MSG-P1', '5511999999999', 'Oi, tenho interesse'), [
            'X-Evolution-Token' => 'webhook-token',
        ])->assertOk();

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_ACTIVE, $prospect->status);
        $this->assertNotNull($prospect->last_inbound_at);
        $this->assertNull($prospect->next_send_at);

        $incoming = WhatsAppMessage::query()->where('provider_message_id', 'MSG-P1')->firstOrFail();
        Queue::assertPushed(\App\Jobs\GenerateWhatsAppProspectingReplyJob::class, fn (\App\Jobs\GenerateWhatsAppProspectingReplyJob $job): bool => $job->messageId === $incoming->id);
        Queue::assertNotPushed(GenerateWhatsAppAgentReplyJob::class);
    }

    public function test_support_agent_takes_over_with_handoff_context_after_timeout(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);

        $support = $this->supportAgent();
        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 1,
            'last_inbound_at' => Carbon::parse('2026-12-04 19:00:00', 'UTC'), // Fri 16:00 BRT; 180 business minutes before Mon 10:00 BRT
            'metadata' => ['use_ai' => false],
        ]);

        $this->postJson('/api/v1/whatsapp/webhook', $this->webhook('MSG-P2', '5511999999999', 'Voltei, quero continuar'), [
            'X-Evolution-Token' => 'webhook-token',
        ])->assertOk();

        $prospect->refresh();
        $this->assertSame(WhatsAppProspect::STATUS_HANDED_OFF, $prospect->status);
        $this->assertSame('timeout', data_get($prospect->metadata, 'handoff_reason'));

        $incoming = WhatsAppMessage::query()->where('provider_message_id', 'MSG-P2')->firstOrFail();

        $reply = WhatsAppMessage::query()
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('user_id', $support->user_id)
            ->latest('id')
            ->first();

        $this->assertNotNull($reply);
        $this->assertSame('ai_agent', data_get($reply->metadata, 'source'));

        $replyAgent = $this->applyHandoffNote($support, $incoming);
        $this->assertStringContainsString('prospecção', (string) $replyAgent->system_prompt);
        $this->assertStringContainsString('Iris', (string) $replyAgent->system_prompt);
    }

    public function test_opt_out_blocks_the_prospect_and_sends_a_single_confirmation(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 1,
        ]);

        $this->postJson('/api/v1/whatsapp/webhook', $this->webhook('MSG-OPT1', '5511999999999', 'parar'), [
            'X-Evolution-Token' => 'webhook-token',
        ])->assertOk();

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_OPTED_OUT, $prospect->status);
        $this->assertNotNull($prospect->opted_out_at);
        $this->assertNull($prospect->next_send_at);

        $confirmation = WhatsAppMessage::query()
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('metadata->kind', 'opt_out_confirmation')
            ->firstOrFail();

        $this->assertStringContainsString('não receberá mais mensagens', $confirmation->body);
        $this->assertSame('prospecting_agent', data_get($confirmation->metadata, 'source'));
        Queue::assertNotPushed(GenerateWhatsAppAgentReplyJob::class);
    }

    public function test_incidental_word_does_not_trigger_opt_out(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 1,
        ]);

        $this->postJson('/api/v1/whatsapp/webhook', $this->webhook('MSG-OPT2', '5511999999999', 'Vou parar na sua loja amanhã'), [
            'X-Evolution-Token' => 'webhook-token',
        ])->assertOk();

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_ACTIVE, $prospect->status);
        $this->assertNull($prospect->opted_out_at);
        $this->assertNotNull($prospect->last_inbound_at);
        Queue::assertPushed(\App\Jobs\GenerateWhatsAppProspectingReplyJob::class);
        Queue::assertNotPushed(GenerateWhatsAppAgentReplyJob::class);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_opt_out_detection_handles_keywords_without_false_positives(): void
    {
        $settings = ProspectingSettings::fromAgent(null);

        $this->assertTrue($settings->isOptOut('parar'));
        $this->assertTrue($settings->isOptOut('PARAR!'));
        $this->assertTrue($settings->isOptOut('quero parar'));
        $this->assertTrue($settings->isOptOut('pode parar, por favor'));
        $this->assertTrue($settings->isOptOut('Não quero mais'));
        $this->assertFalse($settings->isOptOut('vou parar na sua loja amanhã'));
        $this->assertFalse($settings->isOptOut(''));
        $this->assertFalse($settings->isOptOut('Oi, tudo bem?'));
    }

    public function test_daily_cap_reschedules_instead_of_sending(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent(['daily_cap' => 1]);
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance);

        WhatsAppMessage::query()->create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status' => WhatsAppMessage::STATUS_SENT,
            'body' => 'Envio anterior da cadência',
            'sent_at' => now(),
            'metadata' => ['source' => 'prospecting_agent'],
        ]);

        $this->runProspectingJob($prospect);

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_ACTIVE, $prospect->status);
        $this->assertSame(0, $prospect->attempts);
        $this->assertSame(1, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count());
        $this->assertTrue($prospect->next_send_at->equalTo(Carbon::parse('2026-12-08 13:00:00', 'UTC')));

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_outside_business_hours_reschedules_to_the_next_business_start(): void
    {
        Queue::fake();

        Carbon::setTestNow(Carbon::parse('2026-12-07 23:30:00', 'UTC')); // Monday 20:30 local

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance);

        $this->runProspectingJob($prospect);

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_ACTIVE, $prospect->status);
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count());
        $this->assertTrue($prospect->next_send_at->equalTo(Carbon::parse('2026-12-08 12:00:00', 'UTC')));

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_open_human_attendance_pauses_the_prospect(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance);
        $human = User::factory()->create(['role' => 'sales_rep']);

        WhatsAppAttendance::query()->create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'operator_id' => $human->id,
            'status' => WhatsAppAttendance::STATUS_OPEN,
            'started_at' => now()->subMinutes(5),
        ]);

        $this->runProspectingJob($prospect);

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_PAUSED, $prospect->status);
        $this->assertStringContainsString('humano', (string) $prospect->error);
        $this->assertNull($prospect->next_send_at);
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count());

        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_opted_out_prospect_never_sends_again(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_OPTED_OUT,
            'opted_out_at' => now()->subDay(),
        ]);

        $this->runProspectingJob($prospect);

        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count());
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_follow_up_job_does_not_send_when_leo_conversation_started(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 1,
            'attempts' => 1,
            'last_inbound_at' => now()->subMinutes(5),
        ]);

        $this->runProspectingJob($prospect, 1);

        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count());
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_support_job_does_not_intrude_during_active_leo_conversation(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);

        $support = $this->supportAgent();
        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 0,
            'last_inbound_at' => now()->subMinutes(2),
        ]);

        $incoming = $this->inboundMessage($contact, $instance, 'Quero saber mais');

        $this->runSupportJob($incoming);

        $this->assertSame(0, WhatsAppMessage::query()
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->where('user_id', $support->user_id)
            ->count());
    }

    public function test_leo_reply_job_sends_normal_reply_without_handoff(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        \Illuminate\Support\Facades\Http::fake([
            'https://api.groq.test/*' => \Illuminate\Support\Facades\Http::response([
                'choices' => [['message' => ['content' => 'Legal! Qual desses serviços faz mais sentido para você?'], 'finish_reason' => 'stop']],
            ], 200),
        ]);
        config()->set('services.groq.key', 'test-key');
        config()->set('services.groq.base_url', 'https://api.groq.test/openai/v1');
        config()->set('services.groq.model', 'test-model');

        $support = $this->supportAgent();
        $agent = $this->prospectingAgent(['provider' => WhatsAppAgent::PROVIDER_GROQ]);
        $agent->forceFill(['provider' => WhatsAppAgent::PROVIDER_GROQ])->save();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 0,
            'last_inbound_at' => now()->subMinutes(1),
        ]);
        $incoming = $this->inboundMessage($contact, $instance, 'Oi, quero saber mais');

        (new \App\Jobs\GenerateWhatsAppProspectingReplyJob($incoming->id))->handle(
            app(\App\Services\WhatsAppAgent\AgentResponderFactory::class),
            app(\App\Actions\SendWhatsAppMessage::class),
            app(\App\Services\WhatsAppAgent\ProspectingReplyParser::class),
        );

        $prospect->refresh();
        $this->assertSame(WhatsAppProspect::STATUS_ACTIVE, $prospect->status);

        $reply = WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->where('metadata->source', 'prospecting_agent')->latest('id')->first();
        $this->assertNotNull($reply);
        $this->assertStringContainsString('Qual desses serviços', (string) $reply->body);
        $this->assertSame('prospecting_agent', data_get($reply->metadata, 'source'));
        $this->assertNull(data_get($reply->metadata, 'kind'));

        $iris = WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->where('user_id', $support->user_id)->count();
        $this->assertSame(0, $iris);
    }

    public function test_leo_reply_job_hands_off_to_iris_when_specific_product_interest_confirmed(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        \Illuminate\Support\Facades\Http::fake([
            'https://api.groq.test/*' => \Illuminate\Support\Facades\Http::sequence()
                ->push([
                    'choices' => [['message' => ['content' => "Espera só um instante que vou te passar para a Iris.\n[[HANDOFF_PRODUCTS: Site Estatico]]\n[[HANDOFF_SUMMARY: cliente quer site estático]]"], 'finish_reason' => 'stop']],
                ], 200)
                ->push([
                    'choices' => [['message' => ['content' => 'Olá! Sou a Iris, assistente virtual de atendimento. Vi que você tem interesse no Site Estatico. Tem alguma dúvida ou podemos continuar com o atendimento?'], 'finish_reason' => 'stop']],
                ], 200),
        ]);
        config()->set('services.groq.key', 'test-key');
        config()->set('services.groq.base_url', 'https://api.groq.test/openai/v1');
        config()->set('services.groq.model', 'test-model');

        $support = $this->supportAgent();
        $agent = $this->prospectingAgent();
        $agent->forceFill(['provider' => WhatsAppAgent::PROVIDER_GROQ])->save();
        $support->forceFill(['provider' => WhatsAppAgent::PROVIDER_GROQ])->save();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_ACTIVE,
            'step' => 0,
            'last_inbound_at' => now()->subMinutes(1),
        ]);
        $incoming = $this->inboundMessage($contact, $instance, 'Quero o site estático');

        (new \App\Jobs\GenerateWhatsAppProspectingReplyJob($incoming->id))->handle(
            app(\App\Services\WhatsAppAgent\AgentResponderFactory::class),
            app(\App\Actions\SendWhatsAppMessage::class),
            app(\App\Services\WhatsAppAgent\ProspectingReplyParser::class),
        );

        $prospect->refresh();
        $this->assertSame(WhatsAppProspect::STATUS_HANDED_OFF, $prospect->status);
        $this->assertSame('product_interest', data_get($prospect->metadata, 'handoff_reason'));
        $this->assertSame(['Site Estatico'], data_get($prospect->metadata, 'handoff_products'));

        $messages = WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->orderBy('id')->get();
        $this->assertCount(2, $messages);

        $leo = $messages[0];
        $this->assertSame('prospecting_agent', data_get($leo->metadata, 'source'));
        $this->assertSame('handoff_passover', data_get($leo->metadata, 'kind'));
        $this->assertStringContainsString('Iris', (string) $leo->body);
        $this->assertStringNotContainsString('[[HANDOFF', (string) $leo->body);

        $iris = $messages[1];
        $this->assertSame('ai_agent', data_get($iris->metadata, 'source'));
        $this->assertSame('handoff_intro', data_get($iris->metadata, 'kind'));
        $this->assertSame($support->user_id, $iris->user_id);
        $this->assertStringContainsString('Iris', (string) $iris->body);
    }

    private function runProspectingJob(WhatsAppProspect $prospect, int $step = 0): void
    {
        (new SendProspectingMessageJob($prospect->id, $step))->handle(
            app(\App\Actions\SendWhatsAppMessage::class),
            app(\App\Services\WhatsAppAgent\ProspectingMessageGenerator::class),
        );
    }

    private function runSupportJob(WhatsAppMessage $incoming): void
    {
        (new GenerateWhatsAppAgentReplyJob($incoming->id))->handle(
            app(\App\Services\WhatsAppAgent\AgentResponderFactory::class),
            app(\App\Actions\SendWhatsAppMessage::class),
        );
    }

    private function applyHandoffNote(WhatsAppAgent $agent, WhatsAppMessage $incoming): WhatsAppAgent
    {
        $job = new GenerateWhatsAppAgentReplyJob($incoming->id);
        $method = new \ReflectionMethod($job, 'withProspectingHandoff');
        $method->setAccessible(true);

        return $method->invoke($job, $agent, $incoming);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function prospectingAgent(array $config = []): WhatsAppAgent
    {
        $user = User::factory()->create([
            'name' => 'Agente de Prospecção',
            'email' => 'prospeccao-ia@local.test',
            'role' => 'sales_rep',
            'is_active' => true,
        ]);

        return WhatsAppAgent::query()->create([
            'name' => 'Agente de Prospecção',
            'type' => WhatsAppAgent::TYPE_PROSPECTING,
            'provider' => WhatsAppAgent::PROVIDER_RULES,
            'is_active' => true,
            'user_id' => $user->id,
            'inactivity_minutes' => 15,
            'reply_when_no_human_attendance' => true,
            'reply_when_human_inactive' => true,
            'cooldown_seconds' => 0,
            'context_messages' => 10,
            'fallback_message' => 'Ola!',
            'config' => ProspectingSettings::normalize($config),
        ]);
    }

    private function supportAgent(): WhatsAppAgent
    {
        $user = User::factory()->create([
            'name' => 'Agente IA',
            'email' => 'agente-ia@local.test',
            'role' => 'sales_rep',
            'is_active' => true,
        ]);

        return WhatsAppAgent::query()->create([
            'name' => 'Agente IA',
            'type' => WhatsAppAgent::TYPE_SUPPORT,
            'provider' => WhatsAppAgent::PROVIDER_RULES,
            'is_active' => true,
            'user_id' => $user->id,
            'inactivity_minutes' => 15,
            'reply_when_no_human_attendance' => true,
            'reply_when_human_inactive' => true,
            'cooldown_seconds' => 0,
            'context_messages' => 10,
            'fallback_message' => 'Ola! Sou o agente virtual e vou te ajudar.',
        ]);
    }

    private function contact(): Contact
    {
        $owner = User::factory()->create(['role' => 'admin']);
        $segment = Segment::query()->create([
            'name' => 'Teste',
            'slug' => 'teste',
            'is_active' => true,
        ]);

        $company = Company::query()->create([
            'segment_id' => $segment->id,
            'owner_id' => $owner->id,
            'trade_name' => 'Empresa Teste',
            'corporate_name' => 'Empresa Teste LTDA',
            'city' => 'Sao Paulo',
            'state' => 'SP',
            'status' => 'prospecting',
            'temperature' => 'cold',
        ]);

        return Contact::query()->create([
            'company_id' => $company->id,
            'name' => 'Maria Silva',
            'phone' => '+5511999999999',
            'whatsapp' => '+5511999999999',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function whatsappInstance(array $attributes = []): WhatsAppInstance
    {
        return WhatsAppInstance::query()->create(array_merge([
            'name' => 'crm-local',
            'label' => 'Canal Teste Local',
            'is_active' => true,
            'status' => 'open',
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function prospect(
        WhatsAppAgent $agent,
        Contact $contact,
        WhatsAppInstance $instance,
        array $attributes = [],
    ): WhatsAppProspect {
        return WhatsAppProspect::query()->create(array_merge([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'agent_id' => $agent->id,
            'batch_id' => 'batch-test',
            'status' => WhatsAppProspect::STATUS_QUEUED,
            'step' => 0,
            'attempts' => 0,
            'next_send_at' => now(),
            'metadata' => ['use_ai' => false],
        ], $attributes));
    }

    private function inboundMessage(Contact $contact, WhatsAppInstance $instance, string $body): WhatsAppMessage
    {
        return WhatsAppMessage::query()->create([
            'provider_message_id' => 'MSG-'.uniqid(),
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => WhatsAppMessage::DIRECTION_INBOUND,
            'status' => WhatsAppMessage::STATUS_RECEIVED,
            'body' => $body,
            'sent_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function webhook(string $id, string $from, string $text): array
    {
        return [
            'event' => 'messages.upsert',
            'instance' => 'crm-local',
            'data' => [
                'key' => [
                    'remoteJid' => $from.'@s.whatsapp.net',
                    'fromMe' => false,
                    'id' => $id,
                ],
                'pushName' => 'Teste',
                'messageType' => 'conversation',
                'message' => [
                    'conversation' => $text,
                ],
                'messageTimestamp' => now()->timestamp,
            ],
        ];
    }

    public function test_manual_start_rejects_a_disconnected_instance(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->prospectingAgent();
        $instance = $this->whatsappInstance(['status' => 'close', 'disconnected_at' => now()]);
        $contact = $this->contact();

        $this->actingAs($admin)
            ->post(route('web.whatsapp.prospecting.store'), [
                'contact_ids' => [$contact->id],
                'instance_id' => $instance->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseCount('whatsapp_prospects', 0);
        Queue::assertNotPushed(SendProspectingMessageJob::class);
    }

    public function test_job_pauses_when_instance_is_disconnected(): void
    {
        Queue::fake();

        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance(['status' => 'close', 'disconnected_at' => now()]);
        $prospect = $this->prospect($agent, $contact, $instance);

        $this->runProspectingJob($prospect);

        $prospect->refresh();

        $this->assertSame(WhatsAppProspect::STATUS_PAUSED, $prospect->status);
        $this->assertStringContainsString('desconectado', (string) $prospect->error);
        $this->assertNull($prospect->next_send_at);
        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->count());
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_resume_rejects_a_disconnected_instance(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $agent = $this->prospectingAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance(['status' => 'close', 'disconnected_at' => now()]);
        $prospect = $this->prospect($agent, $contact, $instance, [
            'status' => WhatsAppProspect::STATUS_PAUSED,
            'next_send_at' => null,
        ]);

        $this->actingAs($admin)
            ->patch(route('web.whatsapp.prospecting.resume', $prospect))
            ->assertRedirect()
            ->assertSessionHas('error');

        $prospect->refresh();
        $this->assertSame(WhatsAppProspect::STATUS_PAUSED, $prospect->status);
        Queue::assertNotPushed(SendProspectingMessageJob::class);
    }
}
