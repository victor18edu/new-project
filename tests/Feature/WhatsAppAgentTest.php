<?php

namespace Tests\Feature;

use App\Jobs\GenerateWhatsAppAgentReplyJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Company;
use App\Models\Segment;
use App\Models\User;
use App\Models\WhatsAppAgent;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppInstance;
use App\Models\WhatsAppMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppAgentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.evolution.webhook_token', 'webhook-token');
    }

    public function test_inbound_message_dispatches_agent_reply_job(): void
    {
        Queue::fake();
        $this->seedAgent();
        $this->whatsappInstance();
        User::factory()->create(['role' => 'admin']); // owner for auto-created contact/company

        $response = $this->postJson('/api/v1/whatsapp/webhook', $this->upsert('MSG-1', '5511999999999', 'Oi'), [
            'X-Evolution-Token' => 'webhook-token',
        ]);

        $response->assertOk();
        $message = WhatsAppMessage::query()->where('provider_message_id', 'MSG-1')->firstOrFail();

        Queue::assertPushed(GenerateWhatsAppAgentReplyJob::class, fn ($job) => $job->messageId === $message->id);
    }

    public function test_agent_replies_when_no_human_attendance(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $agent = $this->seedAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();

        $incoming = WhatsAppMessage::query()->create([
            'provider_message_id' => 'MSG-2',
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => WhatsAppMessage::DIRECTION_INBOUND,
            'status' => WhatsAppMessage::STATUS_RECEIVED,
            'body' => 'Oi, preciso de ajuda',
            'sent_at' => now(),
            'metadata' => ['from' => '+5511999999999'],
        ]);

        (new GenerateWhatsAppAgentReplyJob($incoming->id))->handle(app(\App\Services\WhatsAppAgent\AgentResponderFactory::class), app(\App\Actions\SendWhatsAppMessage::class));

        $reply = WhatsAppMessage::query()
            ->where('contact_id', $contact->id)
            ->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)
            ->latest('id')
            ->first();

        $this->assertNotNull($reply);
        $this->assertSame('ai_agent', $reply->metadata['source'] ?? null);
        $this->assertSame($agent->user_id, $reply->user_id);
        Queue::assertPushed(SendWhatsAppMessageJob::class);
    }

    public function test_agent_does_not_reply_when_human_attendance_is_active(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $agent = $this->seedAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $human = User::factory()->create(['role' => 'sales_rep']);

        WhatsAppAttendance::query()->create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'operator_id' => $human->id,
            'status' => WhatsAppAttendance::STATUS_OPEN,
            'started_at' => now()->subMinutes(5),
        ]);

        WhatsAppMessage::query()->create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'user_id' => $human->id,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status' => WhatsAppMessage::STATUS_SENT,
            'body' => 'Oi, sou humano',
            'sent_at' => now()->subMinutes(2),
        ]);

        $incoming = WhatsAppMessage::query()->create([
            'provider_message_id' => 'MSG-3',
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => WhatsAppMessage::DIRECTION_INBOUND,
            'status' => WhatsAppMessage::STATUS_RECEIVED,
            'body' => 'Ainda esta ai?',
            'sent_at' => now(),
        ]);

        (new GenerateWhatsAppAgentReplyJob($incoming->id))->handle(app(\App\Services\WhatsAppAgent\AgentResponderFactory::class), app(\App\Actions\SendWhatsAppMessage::class));

        $this->assertSame(0, WhatsAppMessage::query()->where('direction', WhatsAppMessage::DIRECTION_OUTBOUND)->where('user_id', $agent->user_id)->count());
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_agent_replies_and_closes_when_human_attendance_is_inactive(): void
    {
        Queue::fake([SendWhatsAppMessageJob::class]);
        $agent = $this->seedAgent();
        $contact = $this->contact();
        $instance = $this->whatsappInstance();
        $human = User::factory()->create(['role' => 'sales_rep']);

        $attendance = WhatsAppAttendance::query()->create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'operator_id' => $human->id,
            'status' => WhatsAppAttendance::STATUS_OPEN,
            'started_at' => now()->subMinutes(30),
        ]);

        WhatsAppMessage::query()->create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'user_id' => $human->id,
            'direction' => WhatsAppMessage::DIRECTION_OUTBOUND,
            'status' => WhatsAppMessage::STATUS_SENT,
            'body' => 'Posso ajudar?',
            'sent_at' => Carbon::now()->subMinutes(20),
        ]);

        $incoming = WhatsAppMessage::query()->create([
            'provider_message_id' => 'MSG-4',
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => WhatsAppMessage::DIRECTION_INBOUND,
            'status' => WhatsAppMessage::STATUS_RECEIVED,
            'body' => 'Oi?',
            'sent_at' => now(),
        ]);

        (new GenerateWhatsAppAgentReplyJob($incoming->id))->handle(app(\App\Services\WhatsAppAgent\AgentResponderFactory::class), app(\App\Actions\SendWhatsAppMessage::class));

        $attendance->refresh();
        $this->assertSame(WhatsAppAttendance::STATUS_CLOSED, $attendance->status);
        $this->assertStringContainsString('inatividade', (string) $attendance->outcome_notes);

        $reply = WhatsAppMessage::query()->where('user_id', $agent->user_id)->latest('id')->first();
        $this->assertNotNull($reply);
        $this->assertSame('ai_agent', $reply->metadata['source'] ?? null);
    }

    private function seedAgent(): WhatsAppAgent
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
            'name' => 'Contato Teste',
            'phone' => '+5511999999999',
            'whatsapp' => '+5511999999999',
        ]);
    }

    private function whatsappInstance(): WhatsAppInstance
    {
        return WhatsAppInstance::query()->create([
            'name' => 'crm-local',
            'label' => 'Canal Teste Local',
            'is_active' => true,
            'status' => 'open',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function upsert(string $id, string $from, string $text): array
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
}
