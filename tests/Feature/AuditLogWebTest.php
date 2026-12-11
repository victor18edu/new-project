<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Segment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogWebTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeLog(array $attributes = []): AuditLog
    {
        $createdAt = $attributes['created_at'] ?? null;
        unset($attributes['created_at']);

        $log = AuditLog::query()->create(array_merge([
            'user_id' => null,
            'auditable_type' => Segment::class,
            'auditable_id' => 10,
            'event' => 'updated',
            'old_values' => ['name' => 'Antigo'],
            'new_values' => ['name' => 'Novo'],
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
        ], $attributes));

        if ($createdAt !== null) {
            $log->forceFill(['created_at' => $createdAt])->save();
        }

        return $log->refresh();
    }

    public function test_guest_is_redirected_from_audit_logs(): void
    {
        $this->get('/auditoria')->assertRedirect('/login');
    }

    public function test_non_admin_cannot_view_audit_logs(): void
    {
        $log = $this->makeLog();

        $this->actingAs(User::factory()->create(['role' => 'manager']));

        $this->get('/auditoria')->assertForbidden();
        $this->get("/auditoria/{$log->id}")->assertForbidden();
    }

    public function test_admin_can_view_audit_logs_and_details(): void
    {
        $admin = $this->actingAsAdmin();
        $log = $this->makeLog(['user_id' => $admin->id]);

        $this->get('/auditoria')
            ->assertOk()
            ->assertSee('Auditoria')
            ->assertSee('Segmentos')
            ->assertSee($admin->name)
            ->assertSee('Atualizado');

        $this->get("/auditoria/{$log->id}")
            ->assertOk()
            ->assertSee('Valores anteriores')
            ->assertSee('Valores novos')
            ->assertSee('Antigo')
            ->assertSee('Novo')
            ->assertSee('127.0.0.1')
            ->assertSee('PHPUnit');
    }

    public function test_admin_can_filter_audit_logs(): void
    {
        $admin = $this->actingAsAdmin();
        $other = User::factory()->create(['role' => 'manager']);

        $this->makeLog([
            'user_id' => $admin->id,
            'event' => 'created',
            'ip_address' => '10.0.0.1',
            'created_at' => '2026-12-10 10:00:00',
        ]);

        $this->makeLog([
            'user_id' => $other->id,
            'event' => 'deleted',
            'ip_address' => '10.0.0.2',
            'created_at' => '2026-12-10 11:00:00',
        ]);

        $this->makeLog([
            'user_id' => $admin->id,
            'event' => 'updated',
            'auditable_type' => User::class,
            'ip_address' => '10.0.0.3',
            'created_at' => '2020-01-01 09:00:00',
        ]);

        $this->get("/auditoria?user_id={$admin->id}")
            ->assertOk()
            ->assertSee('10.0.0.1')
            ->assertDontSee('10.0.0.2')
            ->assertSee('10.0.0.3');

        $this->get('/auditoria?event=created')
            ->assertOk()
            ->assertSee('10.0.0.1')
            ->assertDontSee('10.0.0.2')
            ->assertDontSee('10.0.0.3');

        $this->get('/auditoria?auditable_type='.urlencode(User::class))
            ->assertOk()
            ->assertSee('10.0.0.3')
            ->assertDontSee('10.0.0.1')
            ->assertDontSee('10.0.0.2');

        $this->get('/auditoria?from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertSee('10.0.0.1')
            ->assertSee('10.0.0.2')
            ->assertDontSee('10.0.0.3');
    }

    public function test_audit_log_details_hide_sensitive_values(): void
    {
        $this->actingAsAdmin();

        $log = $this->makeLog([
            'old_values' => ['api_key' => 'chave-antiga', 'name' => 'Antigo'],
            'new_values' => ['password' => 'segredo-novo', 'name' => 'Novo'],
        ]);

        $this->get("/auditoria/{$log->id}")
            ->assertOk()
            ->assertSee('Antigo')
            ->assertSee('Novo')
            ->assertDontSee('chave-antiga')
            ->assertDontSee('segredo-novo')
            ->assertDontSee('api_key')
            ->assertDontSee('password');
    }
}
