<?php

namespace Tests\Feature;

use App\Jobs\ConfigureWhatsAppInstanceJob;
use App\Models\User;
use App\Models\WhatsAppInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.evolution.url', 'http://evolution.test');
        config()->set('services.evolution.api_key', 'test-key');
        config()->set('services.evolution.instance', 'crm');
        config()->set('services.evolution.webhook_token', 'webhook-token');
        config()->set('services.evolution.webhook_url', 'http://host.test/api/v1/whatsapp/webhook');
    }

    public function test_connection_requires_authentication(): void
    {
        $this->get(route('web.whatsapp.connection'))->assertRedirect('/login');
    }

    public function test_manager_cannot_access_connection(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']))
            ->get(route('web.whatsapp.connection'))
            ->assertForbidden();
    }

    public function test_sales_rep_cannot_access_connection(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'sales_rep']))
            ->get(route('web.whatsapp.connection'))
            ->assertForbidden();
    }

    public function test_admin_sees_status_and_qr_code(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'connecting']]),
            'evolution.test/instance/connect/crm' => Http::response(['base64' => 'data:image/png;base64,QUJD']),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertViewHas('state', 'connecting')
            ->assertSee('QUJD', false);
    }

    public function test_admin_sees_connected_state_without_fetching_qr_code(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertViewHas('state', 'open')
            ->assertViewHas('qr', null);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/'));
    }

    public function test_admin_sees_status_for_multiple_instances(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'connecting']]),
            'evolution.test/instance/connect/crm' => Http::response(['base64' => 'data:image/png;base64,QUJD']),
            'evolution.test/instance/connectionState/comercial' => Http::response(['instance' => ['state' => 'open']]),
        ]);

        WhatsAppInstance::create([
            'name' => 'comercial',
            'label' => 'Comercial',
            'is_active' => true,
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertSee('QUJD', false)
            ->assertViewHas('instances', function (array $instances): bool {
                return count($instances) === 2
                    && $instances[0]['state'] === 'connecting'
                    && $instances[0]['qr'] === 'data:image/png;base64,QUJD'
                    && $instances[1]['state'] === 'open'
                    && $instances[1]['qr'] === null;
            });

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/comercial'));
    }

    public function test_admin_can_create_instance_and_configure_webhook(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response([], 404),
            'evolution.test/instance/create' => Http::response(['instance' => ['instanceName' => 'crm']], 201),
            'evolution.test/instance/connect/crm' => Http::response(['base64' => 'data:image/png;base64,QUJD']),
            'evolution.test/webhook/set/crm' => Http::response(['webhook' => ['enabled' => true]]),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.store'))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'Configuração iniciada. O status do WhatsApp atualiza automaticamente.');

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://evolution.test/instance/create'
                && $request->hasHeader('apikey', 'test-key')
                && $request['instanceName'] === 'crm'
                && $request['qrcode'] === true;
        });

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://evolution.test/webhook/set/crm'
                && $request['webhook']['url'] === 'http://host.test/api/v1/whatsapp/webhook'
                && $request['webhook']['byEvents'] === false
                && $request['webhook']['base64'] === false
                && $request['webhook']['events'] === [
                    'MESSAGES_UPSERT',
                    'MESSAGES_UPDATE',
                    'MESSAGES_DELETE',
                    'MESSAGES_EDITED',
                ]
                && $request['webhook']['headers']['X-Evolution-Token'] === 'webhook-token';
        });

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'http://evolution.test/instance/connect/crm');
    }

    public function test_creating_instance_dispatches_configuration_job(): void
    {
        Queue::fake();
        Http::preventStrayRequests();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.store'), ['label' => 'Comercial'])
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'Instância criada. A configuração está sendo concluída; o status atualiza automaticamente.');

        $instance = WhatsAppInstance::query()->where('name', 'comercial')->firstOrFail();

        Queue::assertPushed(
            ConfigureWhatsAppInstanceJob::class,
            fn (ConfigureWhatsAppInstanceJob $job): bool => $job->instanceId === $instance->id,
        );
    }

    public function test_configure_button_dispatches_configuration_job(): void
    {
        Queue::fake();
        Http::preventStrayRequests();

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.configure', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'Configuração iniciada. O status atualiza automaticamente.');

        Queue::assertPushed(
            ConfigureWhatsAppInstanceJob::class,
            fn (ConfigureWhatsAppInstanceJob $job): bool => $job->instanceId === $instance->id,
        );
    }

    public function test_existing_instance_is_not_created_again(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/webhook/set/crm' => Http::response(['webhook' => ['enabled' => true]]),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.store'))
            ->assertRedirect(route('web.whatsapp.connection'));

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/create'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/'));
    }

    public function test_qr_endpoint_returns_json_for_admin(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'connecting']]),
            'evolution.test/instance/connect/crm' => Http::response(['base64' => 'data:image/png;base64,WVg=']),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson(route('web.whatsapp.connection.qr'))
            ->assertOk()
            ->assertJsonPath('state', 'connecting')
            ->assertJsonPath('qr', 'data:image/png;base64,WVg=');
    }

    public function test_qr_endpoint_is_admin_only(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'sales_rep']))
            ->getJson(route('web.whatsapp.connection.qr'))
            ->assertForbidden();
    }

    public function test_admin_can_disconnect_instance(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::sequence()
                ->push(['instance' => ['state' => 'open']])
                ->push(['instance' => ['state' => 'close']]),
            'evolution.test/instance/logout/crm' => Http::response(['status' => 'SUCCESS']),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'WhatsApp desconectado. Use "Reconectar / gerar QR" para reconectar.');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'http://evolution.test/instance/logout/crm');

        $instance->refresh();

        $this->assertSame('close', $instance->status);
        $this->assertNotNull($instance->disconnected_at);
    }

    public function test_disconnect_treats_not_connected_response_as_success_even_with_ghost_open_state(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response([
                'message' => 'The "crm" instance is not connected',
            ], 400),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'WhatsApp desconectado. Use "Reconectar / gerar QR" para reconectar.');

        $instance->refresh();

        $this->assertSame('close', $instance->status);
        $this->assertNotNull($instance->disconnected_at);
    }

    public function test_disconnect_succeeds_when_logout_returns_500_but_state_becomes_close(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'prisma error'], 500),
            'evolution.test/instance/fetchInstances*' => Http::response([
                ['name' => 'crm', 'connectionStatus' => 'close'],
            ]),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'WhatsApp desconectado. Use "Reconectar / gerar QR" para reconectar.');

        $instance->refresh();

        $this->assertSame('close', $instance->status);
        $this->assertNotNull($instance->disconnected_at);
    }

    public function test_disconnecting_already_closed_instance_skips_evolution_logout(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'close']]),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'WhatsApp desconectado. Use "Reconectar / gerar QR" para reconectar.');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/logout/'));

        $instance->refresh();

        $this->assertSame('close', $instance->status);
        $this->assertNotNull($instance->disconnected_at);
    }

    public function test_sales_rep_cannot_disconnect_instance(): void
    {
        Http::preventStrayRequests();

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'sales_rep']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertForbidden();

        Http::assertNothingSent();

        $this->assertNull($instance->fresh()->status);
        $this->assertNull($instance->fresh()->disconnected_at);
    }

    public function test_disconnect_keeps_instance_connected_when_logout_fails_and_session_stays_open(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'Connection Closed'], 500),
            'evolution.test/instance/fetchInstances*' => Http::response([
                [
                    'name' => 'crm',
                    'connectionStatus' => 'open',
                    'disconnectionReasonCode' => null,
                    'disconnectionAt' => null,
                ],
            ]),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['status' => 'open'])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('error', 'A Evolution não confirmou a desconexão e a sessão continua conectada. Tente novamente. Se persistir, remova o dispositivo em WhatsApp → Dispositivos conectados.');

        $instance->refresh();

        $this->assertSame('open', $instance->status);
        $this->assertNull($instance->disconnected_at);
    }

    public function test_disconnect_clears_a_stale_disconnected_flag_when_session_stays_connected(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'Connection Closed'], 500),
            'evolution.test/instance/fetchInstances*' => Http::response([
                ['name' => 'crm', 'connectionStatus' => 'open'],
            ]),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['status' => 'close', 'disconnected_at' => now()])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('error');

        $instance->refresh();

        $this->assertSame('open', $instance->status);
        $this->assertNull($instance->disconnected_at);
    }

    public function test_disconnect_keeps_instance_unconfirmed_when_remote_state_cannot_be_verified(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'Connection Closed'], 500),
            'evolution.test/instance/fetchInstances*' => fn () => throw new ConnectionException('Evolution indisponível'),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['status' => 'open'])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('error', 'Não foi possível desconectar o WhatsApp. Verifique os logs e tente novamente.');

        $instance->refresh();

        $this->assertSame('open', $instance->status);
        $this->assertNull($instance->disconnected_at);
    }

    public function test_disconnect_failure_keeps_status_and_returns_error(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['status' => 'open'])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.disconnect', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('error', 'Não foi possível desconectar o WhatsApp. Verifique os logs e tente novamente.');

        $instance->refresh();

        $this->assertSame('open', $instance->status);
        $this->assertNull($instance->disconnected_at);
    }

    public function test_disconnected_instance_stays_disconnected_even_when_evolution_reports_open(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill([
            'status' => 'open',
            'disconnected_at' => now(),
        ])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertViewHas('state', 'close')
            ->assertViewHas('instances', function (array $instances): bool {
                return $instances[0]['state'] === 'close'
                    && $instances[0]['qr'] === null;
            });

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/'));

        $this->assertSame('close', $instance->fresh()->status);
    }

    public function test_connection_failure_falls_back_to_last_known_open_state(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['status' => 'open', 'disconnected_at' => null])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertViewHas('state', 'open')
            ->assertViewHas('instances', function (array $instances): bool {
                return $instances[0]['state'] === 'open'
                    && $instances[0]['qr'] === null
                    && $instances[0]['stale'] === true;
            });

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/'));
    }

    public function test_connection_failure_without_known_state_shows_unavailable(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['status' => null, 'disconnected_at' => null])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertViewHas('state', 'error')
            ->assertViewHas('instances', function (array $instances): bool {
                return $instances[0]['state'] === 'error'
                    && $instances[0]['qr'] === null
                    && $instances[0]['stale'] === true;
            });
    }

    public function test_disconnected_instance_stays_disconnected_when_evolution_is_unreachable(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill([
            'status' => 'open',
            'disconnected_at' => now(),
        ])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertViewHas('state', 'close')
            ->assertViewHas('instances', function (array $instances): bool {
                return $instances[0]['state'] === 'close'
                    && $instances[0]['qr'] === null
                    && $instances[0]['stale'] === false;
            });

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/'));

        $this->assertSame('close', $instance->fresh()->status);
    }

    public function test_qr_endpoint_falls_back_to_last_known_state_when_evolution_is_unreachable(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['status' => 'open', 'disconnected_at' => null])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson(route('web.whatsapp.connection.qr', ['instance' => $instance]))
            ->assertOk()
            ->assertJsonPath('state', 'open')
            ->assertJsonPath('qr', null)
            ->assertJsonPath('stale', true);
    }

    public function test_closed_instance_does_not_start_connection_automatically(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'close']]),
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('web.whatsapp.connection'))
            ->assertOk()
            ->assertViewHas('state', 'close')
            ->assertViewHas('qr', null);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/'));
    }

    public function test_disconnected_instance_qr_endpoint_does_not_start_connection(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill(['disconnected_at' => now()])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson(route('web.whatsapp.connection.qr', ['instance' => $instance]))
            ->assertOk()
            ->assertJsonPath('state', 'close')
            ->assertJsonPath('qr', null);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/connect/'));
    }

    public function test_reconfigure_clears_disconnected_flag_and_starts_connection(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/connect/crm' => Http::response(['base64' => 'data:image/png;base64,QUJD']),
            'evolution.test/webhook/set/crm' => Http::response(['webhook' => ['enabled' => true]]),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();
        $instance->forceFill([
            'status' => 'close',
            'disconnected_at' => now(),
        ])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('web.whatsapp.connection.configure', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'Configuração iniciada. O status atualiza automaticamente.');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'http://evolution.test/instance/connect/crm');

        $instance->refresh();

        $this->assertNull($instance->disconnected_at);
        $this->assertSame('connecting', $instance->status);
    }

    public function test_admin_can_delete_instance(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/delete/crm' => Http::response(['status' => 'SUCCESS']),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->delete(route('web.whatsapp.connection.destroy', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'Instância do WhatsApp removida com sucesso.');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'http://evolution.test/instance/delete/crm');

        $this->assertModelMissing($instance);
    }

    public function test_deleting_instance_absent_from_evolution_removes_local_record(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response([], 404),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->delete(route('web.whatsapp.connection.destroy', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('status', 'Instância do WhatsApp removida com sucesso.');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/delete/'));

        $this->assertModelMissing($instance);
    }

    public function test_deleting_ghost_instance_removes_local_record_and_shows_warning(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/delete/crm' => Http::response(['message' => 'Connection Closed'], 500),
        ]);

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->delete(route('web.whatsapp.connection.destroy', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('warning', 'Instância removida do CRM, mas a Evolution não confirmou a exclusão. Se ela ainda aparecer lá, reinicie a Evolution ou remova-a manualmente.');

        $this->assertModelMissing($instance);
    }

    public function test_delete_transport_failure_keeps_local_record(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->delete(route('web.whatsapp.connection.destroy', ['instance' => $instance]))
            ->assertRedirect(route('web.whatsapp.connection'))
            ->assertSessionHas('error', 'Não foi possível excluir a instância do WhatsApp. Verifique os logs e tente novamente.');

        $this->assertModelExists($instance);
    }

    public function test_sales_rep_cannot_delete_instance(): void
    {
        Http::preventStrayRequests();

        $instance = WhatsAppInstance::query()->where('name', 'crm')->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'sales_rep']))
            ->delete(route('web.whatsapp.connection.destroy', ['instance' => $instance]))
            ->assertForbidden();

        Http::assertNothingSent();

        $this->assertModelExists($instance);
    }
}
