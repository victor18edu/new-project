<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppAttendance;
use App\Models\WhatsAppInstance;
use App\Models\WhatsAppMessage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbox_requires_authentication(): void
    {
        $this->get(route('web.whatsapp.inbox'))->assertRedirect('/login');
    }

    public function test_sales_rep_sees_only_conversations_of_their_own_number(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $mineInstance = $this->instanceFor($user, ['name' => 'meu-numero', 'label' => 'Meu número']);
        $theirInstance = $this->instanceFor($other, ['name' => 'numero-alheio', 'label' => 'Número alheio']);
        $unownedInstance = $this->instanceFor(null, ['name' => 'sem-dono', 'label' => 'Sem responsável']);

        $mine = $this->contactWithWhatsapp($user, ['name' => 'Contato Meu']);
        $this->messageFor($mine, 'Mensagem minha', now(), $mineInstance);

        $theirs = $this->contactWithWhatsapp($other, ['name' => 'Contato Alheio']);
        $this->messageFor($theirs, 'Mensagem alheia', now(), $theirInstance);

        $unowned = $this->contactWithWhatsapp(null, ['name' => 'Contato Sem Responsavel']);
        $this->messageFor($unowned, 'Mensagem sem responsável', now(), $unownedInstance);

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox'))
            ->assertOk()
            ->assertSee('Contato Meu')
            ->assertDontSee('Contato Alheio')
            ->assertDontSee('Contato Sem Responsavel');

        $this->assertSame($user->id, $mineInstance->owner_id);
        $this->assertSame($other->id, $theirInstance->owner_id);
        $this->assertNull($unownedInstance->owner_id);
    }

    public function test_same_contact_is_split_into_one_conversation_per_number(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        $instanceA = $this->instanceFor($ownerA, ['name' => 'numero-a', 'label' => 'Número A']);
        $instanceB = $this->instanceFor($ownerB, ['name' => 'numero-b', 'label' => 'Número B']);

        $contact = $this->contactWithWhatsapp($ownerA, ['name' => 'Contato Compartilhado']);
        $this->messageFor($contact, 'Mensagem do número A', now()->subMinute(), $instanceA);
        $this->messageFor($contact, 'Mensagem do número B', now(), $instanceB);

        $this->actingAs($ownerA)
            ->get(route('web.whatsapp.inbox'))
            ->assertOk()
            ->assertViewHas('contacts', function (LengthAwarePaginator $contacts) use ($instanceA): bool {
                return $contacts->total() === 1
                    && (int) $contacts->first()->conversation_instance_id === $instanceA->id
                    && $contacts->first()->latest_body === 'Mensagem do número A';
            });

        $this->actingAs($admin)
            ->get(route('web.whatsapp.inbox'))
            ->assertOk()
            ->assertViewHas('contacts', function (LengthAwarePaginator $contacts) use ($instanceA, $instanceB): bool {
                $instances = $contacts->getCollection()
                    ->pluck('conversation_instance_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                sort($instances);

                return $contacts->total() === 2
                    && $instances === [$instanceA->id, $instanceB->id];
            });
    }

    public function test_admin_and_manager_see_all_conversations(): void
    {
        $first = $this->instanceFor(User::factory()->create(), ['name' => 'primeiro', 'label' => 'Primeiro']);
        $second = $this->instanceFor(User::factory()->create(), ['name' => 'segundo', 'label' => 'Segundo']);
        $unowned = $this->instanceFor(null, ['name' => 'sem-dono', 'label' => 'Sem responsável']);

        $mine = $this->contactWithWhatsapp(User::factory()->create(), ['name' => 'Contato Meu']);
        $this->messageFor($mine, 'Mensagem do primeiro', now(), $first);

        $theirs = $this->contactWithWhatsapp(User::factory()->create(), ['name' => 'Contato Alheio']);
        $this->messageFor($theirs, 'Mensagem do segundo', now(), $second);

        $unassigned = $this->contactWithWhatsapp(null, ['name' => 'Contato Sem Responsavel']);
        $this->messageFor($unassigned, 'Mensagem sem responsável', now(), $unowned);

        foreach (['admin', 'manager'] as $role) {
            $manager = User::factory()->create(['role' => $role]);

            $this->actingAs($manager)
                ->get(route('web.whatsapp.inbox'))
                ->assertOk()
                ->assertSee('Contato Meu')
                ->assertSee('Contato Alheio')
                ->assertSee('Contato Sem Responsavel');
        }

        $this->assertNotNull($mine->id);
        $this->assertNotNull($theirs->id);
        $this->assertNotNull($unassigned->id);
    }

    public function test_inbox_orders_by_latest_message_and_paginates(): void
    {
        $user = User::factory()->create();
        $instance = $this->instanceFor($user, ['name' => 'meu-numero', 'label' => 'Meu número']);

        $recent = $this->contactWithWhatsapp($user, ['name' => 'Contato Recente']);
        $this->messageFor($recent, 'Mensagem recente', now(), $instance);

        $old = $this->contactWithWhatsapp($user, ['name' => 'Contato Antigo']);
        $this->messageFor($old, 'Mensagem antiga', now()->subDays(3), $instance);

        foreach (range(1, 14) as $index) {
            $extra = $this->contactWithWhatsapp($user, ['name' => "Contato Extra {$index}"]);
            $this->messageFor($extra, "Mensagem extra {$index}", now()->subDays(4)->subMinutes($index), $instance);
        }

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox'))
            ->assertOk()
            ->assertViewHas('contacts', function (LengthAwarePaginator $contacts) use ($recent, $old): bool {
                $ids = $contacts->pluck('id')->all();

                return $contacts->total() === 16
                    && $contacts->perPage() === 15
                    && $ids[0] === $recent->id
                    && $ids[1] === $old->id;
            });

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox', ['page' => 2]))
            ->assertOk()
            ->assertSee('Contato Extra 14');
    }

    public function test_inbox_search_filters_by_contact_name_and_company(): void
    {
        $user = User::factory()->create();
        $instance = $this->instanceFor($user, ['name' => 'meu-numero', 'label' => 'Meu número']);
        $company = $this->createCompany(['trade_name' => 'Acme Inbox']);

        $searched = $this->contactWithWhatsapp($user, ['name' => 'Contato Buscado']);
        $this->messageFor($searched, 'Mensagem buscada', now(), $instance);

        $byCompany = $this->contactWithWhatsapp($user, [
            'name' => 'Outro Contato',
            'company_id' => $company->id,
        ]);
        $this->messageFor($byCompany, 'Mensagem da empresa', now(), $instance);

        $hidden = $this->contactWithWhatsapp($user, ['name' => 'Contato Oculto']);
        $this->messageFor($hidden, 'Mensagem oculta', now(), $instance);

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox', ['q' => 'Acme Inbox']))
            ->assertOk()
            ->assertSee('Outro Contato')
            ->assertDontSee('Contato Buscado')
            ->assertDontSee('Contato Oculto');

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox', ['q' => 'Buscado']))
            ->assertOk()
            ->assertSee('Contato Buscado')
            ->assertDontSee('Contato Oculto');
    }

    public function test_operator_cannot_open_a_conversation_of_another_number(): void
    {
        $user = User::factory()->create();
        $this->instanceFor($user, ['name' => 'meu-numero', 'label' => 'Meu número']);

        $otherInstance = $this->instanceFor(
            User::factory()->create(),
            ['name' => 'numero-alheio', 'label' => 'Número alheio'],
        );

        $contact = $this->contactWithWhatsapp(User::factory()->create(), ['name' => 'Contato Alheio']);
        $this->messageFor($contact, 'Mensagem alheia', now(), $otherInstance);

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox.contact', $contact))
            ->assertNotFound();
    }

    public function test_inbox_renders_conversation_and_sends_message(): void
    {
        config()->set('services.evolution.url', 'http://evolution.test');
        config()->set('services.evolution.api_key', 'test-key');
        config()->set('services.evolution.instance', 'crm');

        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/message/sendText/crm' => Http::response([
                'key' => ['id' => 'BAEINBOX'],
            ]),
        ]);

        $user = User::factory()->create();
        $instance = $this->defaultInstance();
        $instance->forceFill(['owner_id' => $user->id])->save();

        $contact = $this->contactWithWhatsapp($user, ['name' => 'Contato Inbox']);
        $this->messageFor($contact, '<script>alert("xss")</script>', now(), $instance);

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox.contact', $contact))
            ->assertOk()
            ->assertSee('Contato Inbox')
            ->assertSee('Enviar mensagem')
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<script>alert("xss")</script>', false);

        $this->actingAs($user)
            ->post(route('web.whatsapp.inbox.store', $contact), ['body' => 'Mensagem pela inbox'])
            ->assertRedirect(route('web.whatsapp.inbox.contact', [
                'contact' => $contact,
                'instance_id' => $instance->id,
            ]))
            ->assertSessionHas('status', 'Mensagem enfileirada para envio.');

        $this->assertDatabaseHas('whatsapp_messages', [
            'contact_id' => $contact->id,
            'user_id' => $user->id,
            'whatsapp_instance_id' => $instance->id,
            'body' => 'Mensagem pela inbox',
            'provider_message_id' => 'BAEINBOX',
            'status' => WhatsAppMessage::STATUS_SENT,
        ]);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://evolution.test/message/sendText/crm'
                && $request->hasHeader('apikey', 'test-key')
                && $request['number'] === '5511999999999'
                && $request['text'] === 'Mensagem pela inbox';
        });
    }

    public function test_inbox_shows_latest_message_at_the_bottom(): void
    {
        $user = User::factory()->create();
        $instance = $this->instanceFor($user, ['name' => 'meu-numero', 'label' => 'Meu número']);
        $contact = $this->contactWithWhatsapp($user);
        $this->messageFor($contact, 'Mensagem antiga da inbox', now()->subMinutes(2), $instance);
        $this->messageFor($contact, 'Mensagem recente da inbox', now(), $instance);

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox.contact', $contact))
            ->assertOk()
            ->assertSeeInOrder(['Mensagem antiga da inbox', 'Mensagem recente da inbox']);
    }

    public function test_contact_form_defaults_responsible_to_authenticated_user(): void
    {
        $user = User::factory()->create();
        $company = $this->createCompany();

        $this->actingAs($user)
            ->post('/contacts', [
                'name' => 'Contato Novo',
                'company_id' => $company->id,
                'whatsapp' => '11999999999',
            ])
            ->assertRedirect(route('web.contacts.index'));

        $this->assertDatabaseHas('contacts', [
            'name' => 'Contato Novo',
            'assigned_user_id' => $user->id,
        ]);
    }

    public function test_contact_form_can_set_responsible(): void
    {
        $user = User::factory()->create();
        $responsible = User::factory()->create();
        $company = $this->createCompany();

        $this->actingAs($user)
            ->post('/contacts', [
                'name' => 'Contato Atribuido',
                'company_id' => $company->id,
                'whatsapp' => '11999999999',
                'assigned_user_id' => $responsible->id,
            ])
            ->assertRedirect(route('web.contacts.index'));

        $this->assertDatabaseHas('contacts', [
            'name' => 'Contato Atribuido',
            'assigned_user_id' => $responsible->id,
        ]);
    }

    public function test_inbox_shows_pending_human_handoff_details(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $instance = $this->instanceFor($user, ['name' => 'meu-numero', 'label' => 'Meu numero']);
        $contact = $this->contactWithWhatsapp($user, ['name' => 'Contato Handoff']);
        $this->messageFor($contact, 'Quero falar com um atendente', now(), $instance);

        WhatsAppAttendance::query()->create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'status' => WhatsAppAttendance::STATUS_PENDING_HUMAN,
            'started_at' => now()->subMinutes(5),
            'metadata' => [
                'summary' => 'Pedido de atendimento humano',
                'preview' => 'Quero falar com um atendente',
                'reason' => 'manual_handoff',
            ],
        ]);

        $this->actingAs($user)
            ->get(route('web.whatsapp.inbox.contact', [$contact, 'instance' => $instance->id]))
            ->assertOk()
            ->assertSee('Aguardando atendimento humano')
            ->assertSee('Pedido de atendimento humano')
            ->assertSee('Última mensagem do cliente:')
            ->assertSee('Quero falar com um atendente');
    }

    private function defaultInstance(): WhatsAppInstance
    {
        return WhatsAppInstance::query()
            ->where('name', config('services.evolution.instance', 'crm'))
            ->firstOrFail();
    }

    private function instanceFor(?User $owner, array $attributes = []): WhatsAppInstance
    {
        return WhatsAppInstance::create(array_merge([
            'name' => 'instancia-'.fake()->unique()->numerify('######'),
            'label' => 'Instância '.fake()->unique()->numerify('######'),
            'owner_id' => $owner?->id,
            'is_active' => true,
        ], $attributes));
    }

    private function contactWithWhatsapp(?User $assigned, array $attributes = []): Contact
    {
        return Contact::create(array_merge([
            'name' => 'Contato '.fake()->unique()->numberBetween(1, 999999),
            'company_id' => $this->createCompany()->id,
            'whatsapp' => '11999999999',
            'assigned_user_id' => $assigned?->id,
        ], $attributes));
    }

    private function messageFor(
        Contact $contact,
        string $body,
        Carbon $timestamp,
        ?WhatsAppInstance $instance = null,
    ): WhatsAppMessage {
        $message = WhatsAppMessage::create([
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance?->id,
            'direction' => WhatsAppMessage::DIRECTION_INBOUND,
            'status' => WhatsAppMessage::STATUS_RECEIVED,
            'body' => $body,
            'sent_at' => $timestamp,
        ]);

        $message->forceFill(['created_at' => $timestamp])->save();

        return $message;
    }
}
