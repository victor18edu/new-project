<?php

namespace Tests\Unit;

use App\Services\WhatsApp\EvolutionApiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class EvolutionApiClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.evolution.url', 'http://evolution.test');
        config()->set('services.evolution.api_key', 'test-key');
        config()->set('services.evolution.instance', 'crm');
        config()->set('services.evolution.webhook_url', 'https://crm.test/api/v1/whatsapp/webhook');
        config()->set('services.evolution.webhook_token', 'webhook-token');

        Http::preventStrayRequests();
    }

    public function test_instance_state_returns_the_state_from_evolution(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response([
                'instance' => ['state' => 'open'],
            ]),
        ]);

        $this->assertSame('open', (new EvolutionApiClient)->instanceState('crm'));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://evolution.test/instance/connectionState/crm'
            && $request->method() === 'GET'
            && $request->hasHeader('apikey', 'test-key'));
    }

    public function test_instance_state_returns_null_when_instance_does_not_exist(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response([], 404),
        ]);

        $this->assertNull((new EvolutionApiClient)->instanceState('crm'));
    }

    public function test_instance_state_returns_null_when_state_is_missing(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => []]),
        ]);

        $this->assertNull((new EvolutionApiClient)->instanceState('crm'));
    }

    public function test_create_instance_posts_expected_payload(): void
    {
        Http::fake([
            'evolution.test/instance/create' => Http::response([], 201),
        ]);

        (new EvolutionApiClient)->createInstance('crm');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://evolution.test/instance/create'
            && $request->method() === 'POST'
            && $request['instanceName'] === 'crm'
            && $request['integration'] === 'WHATSAPP-BAILEYS'
            && $request['qrcode'] === true);
    }

    public function test_connect_instance_requests_the_connect_endpoint(): void
    {
        Http::fake([
            'evolution.test/instance/connect/crm' => Http::response(['base64' => 'data:image/png;base64,QRCODE']),
        ]);

        (new EvolutionApiClient)->connectInstance('crm');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'http://evolution.test/instance/connect/crm');
    }

    public function test_logout_instance_disconnects_an_open_instance(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['status' => 'SUCCESS']),
        ]);

        $this->assertTrue((new EvolutionApiClient)->logoutInstance('crm'));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'http://evolution.test/instance/logout/crm');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/fetchInstances'));
    }

    public function test_logout_instance_accepts_not_connected_response_as_success(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response([
                'message' => 'The "crm" instance is not connected',
            ], 400),
        ]);

        $this->assertTrue((new EvolutionApiClient)->logoutInstance('crm'));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'http://evolution.test/instance/logout/crm');
    }

    public function test_logout_instance_returns_false_when_server_error_but_session_stays_connected(): void
    {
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

        $this->assertFalse((new EvolutionApiClient)->logoutInstance('crm'));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), 'http://evolution.test/instance/fetchInstances')
            && $request['instanceName'] === 'crm');
    }

    public function test_logout_instance_accepts_server_error_when_remote_state_becomes_close(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'prisma error'], 500),
            'evolution.test/instance/fetchInstances*' => Http::response([
                ['name' => 'crm', 'connectionStatus' => 'close'],
            ]),
        ]);

        $this->assertTrue((new EvolutionApiClient)->logoutInstance('crm'));
    }

    public function test_logout_instance_accepts_server_error_when_the_session_is_a_ghost(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'Connection Closed'], 500),
            'evolution.test/instance/fetchInstances*' => Http::response([
                [
                    'name' => 'crm',
                    'connectionStatus' => 'open',
                    'disconnectionReasonCode' => 401,
                    'disconnectionAt' => '2026-12-04T15:03:30.000Z',
                ],
            ]),
        ]);

        $this->assertTrue((new EvolutionApiClient)->logoutInstance('crm'));
    }

    public function test_logout_instance_accepts_server_error_when_the_instance_no_longer_exists(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'Connection Closed'], 500),
            'evolution.test/instance/fetchInstances*' => Http::response([]),
        ]);

        $this->assertTrue((new EvolutionApiClient)->logoutInstance('crm'));
    }

    public function test_logout_instance_throws_when_remote_state_cannot_be_verified(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'Connection Closed'], 500),
            'evolution.test/instance/fetchInstances*' => fn () => throw new ConnectionException('Evolution indisponível'),
        ]);

        $this->expectException(ConnectionException::class);

        (new EvolutionApiClient)->logoutInstance('crm');
    }

    public function test_logout_instance_throws_on_authentication_errors(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/logout/crm' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        $this->expectException(RequestException::class);

        (new EvolutionApiClient)->logoutInstance('crm');
    }

    public function test_logout_instance_throws_when_evolution_is_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $this->expectException(ConnectionException::class);

        (new EvolutionApiClient)->logoutInstance('crm');
    }

    public function test_logout_instance_skips_the_request_when_already_closed(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'close']]),
        ]);

        $this->assertTrue((new EvolutionApiClient)->logoutInstance('crm'));

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/logout/'));
    }

    public function test_qr_code_returns_valid_data_uri(): void
    {
        Http::fake([
            'evolution.test/instance/connect/crm' => Http::response([
                'base64' => 'data:image/png;base64,QRCODE',
            ]),
        ]);

        $this->assertSame('data:image/png;base64,QRCODE', (new EvolutionApiClient)->qrCode('crm'));
    }

    public function test_qr_code_rejects_invalid_payload(): void
    {
        Http::fake([
            'evolution.test/instance/connect/crm' => Http::response(['base64' => 'not-a-qr']),
        ]);

        $this->assertNull((new EvolutionApiClient)->qrCode('crm'));
    }

    public function test_configure_webhook_posts_token_and_expected_events(): void
    {
        Http::fake([
            'evolution.test/webhook/set/crm' => Http::response([]),
        ]);

        (new EvolutionApiClient)->configureWebhook('crm');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://evolution.test/webhook/set/crm'
            && $request->method() === 'POST'
            && data_get($request->data(), 'webhook.enabled') === true
            && data_get($request->data(), 'webhook.url') === 'https://crm.test/api/v1/whatsapp/webhook'
            && data_get($request->data(), 'webhook.headers.X-Evolution-Token') === 'webhook-token'
            && data_get($request->data(), 'webhook.events') === [
                'MESSAGES_UPSERT',
                'MESSAGES_UPDATE',
                'MESSAGES_DELETE',
                'MESSAGES_EDITED',
            ]);
    }

    public function test_send_text_strips_the_plus_and_returns_provider_message_id(): void
    {
        Http::fake([
            'evolution.test/message/sendText/crm' => Http::response([
                'key' => ['id' => 'BAE123'],
            ]),
        ]);

        $id = (new EvolutionApiClient)->sendText('crm', '+5511999999999', 'Olá');

        $this->assertSame('BAE123', $id);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://evolution.test/message/sendText/crm'
            && $request->method() === 'POST'
            && $request['number'] === '5511999999999'
            && $request['text'] === 'Olá');
    }

    public function test_send_text_throws_when_provider_message_id_is_missing(): void
    {
        Http::fake([
            'evolution.test/message/sendText/crm' => Http::response(['key' => []]),
        ]);

        $this->expectException(RuntimeException::class);

        (new EvolutionApiClient)->sendText('crm', '5511999999999', 'Olá');
    }

    public function test_update_message_posts_the_message_key_and_new_text_to_evolution(): void
    {
        Http::fake([
            'evolution.test/chat/updateMessage/crm' => Http::response([], 200),
        ]);

        (new EvolutionApiClient)->updateMessage(
            'crm',
            'BAE123',
            '5511999999999@s.whatsapp.net',
            '5511999999999',
            'Texto novo',
        );

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://evolution.test/chat/updateMessage/crm'
            && $request->method() === 'POST'
            && $request['number'] === '5511999999999'
            && data_get($request->data(), 'key.remoteJid') === '5511999999999@s.whatsapp.net'
            && data_get($request->data(), 'key.fromMe') === true
            && data_get($request->data(), 'key.id') === 'BAE123'
            && $request['text'] === 'Texto novo'
            && $request->hasHeader('apikey', 'test-key'));
    }

    public function test_delete_for_everyone_sends_the_message_key_to_evolution(): void
    {
        Http::fake([
            'evolution.test/chat/deleteMessageForEveryone/crm' => Http::response([], 200),
        ]);

        (new EvolutionApiClient)->deleteForEveryone('crm', 'BAE123', '5511999999999@s.whatsapp.net', true);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://evolution.test/chat/deleteMessageForEveryone/crm'
            && $request->method() === 'DELETE'
            && $request['id'] === 'BAE123'
            && $request['remoteJid'] === '5511999999999@s.whatsapp.net'
            && $request['fromMe'] === true
            && $request->hasHeader('apikey', 'test-key'));
    }

    public function test_delete_instance_returns_true_when_evolution_deletes_the_instance(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/delete/crm' => Http::response(['status' => 'SUCCESS']),
        ]);

        $this->assertTrue((new EvolutionApiClient)->deleteInstance('crm'));
    }

    public function test_delete_instance_returns_true_when_the_instance_is_absent(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response([], 404),
        ]);

        $this->assertTrue((new EvolutionApiClient)->deleteInstance('crm'));

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/instance/delete/'));
    }

    public function test_delete_instance_returns_false_when_evolution_keeps_the_instance_after_a_failure(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/delete/crm' => Http::response(['message' => 'Connection Closed'], 500),
        ]);

        $this->assertFalse((new EvolutionApiClient)->deleteInstance('crm'));
    }

    public function test_delete_instance_returns_true_when_the_remote_instance_disappears_after_a_failure(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::sequence()
                ->push(['instance' => ['state' => 'open']])
                ->push([], 404),
            'evolution.test/instance/delete/crm' => Http::response(['message' => 'boom'], 500),
        ]);

        $this->assertTrue((new EvolutionApiClient)->deleteInstance('crm'));
    }

    public function test_delete_instance_throws_on_authentication_errors(): void
    {
        Http::fake([
            'evolution.test/instance/connectionState/crm' => Http::response(['instance' => ['state' => 'open']]),
            'evolution.test/instance/delete/crm' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        $this->expectException(RequestException::class);

        (new EvolutionApiClient)->deleteInstance('crm');
    }

    public function test_delete_instance_throws_when_evolution_is_unreachable(): void
    {
        Http::fake(fn () => throw new ConnectionException('Evolution indisponível'));

        $this->expectException(ConnectionException::class);

        (new EvolutionApiClient)->deleteInstance('crm');
    }

    public function test_requests_are_rejected_when_evolution_is_not_configured(): void
    {
        config()->set('services.evolution.api_key', null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Evolution API não está configurada.');

        (new EvolutionApiClient)->instanceState('crm');
    }
}
