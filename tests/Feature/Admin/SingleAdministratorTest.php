<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SingleAdministratorTest extends TestCase
{
    use RefreshDatabase;

    private User $administrator;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['ADMINISTRADOR', 'DOCENTE', 'ESTUDIANTE'] as $name) {
            Role::create(['name' => $name, 'status' => 'ACTIVE']);
        }
        $this->administrator = $this->account('ADMINISTRADOR');
        $this->administrator->forceFill(['password' => Hash::make('Clave-Actual-2026')])->save();
        Sanctum::actingAs($this->administrator);
    }

    private function account(?string $role = null): User
    {
        $user = User::factory()->create(['status' => 'ACTIVE', 'must_change_password' => false]);
        if ($role) {
            $user->roles()->attach(Role::where('name', $role)->value('id'), ['status' => 'ACTIVE', 'assigned_at' => now()]);
        }

        return $user;
    }

    private function activeAdministrators(): array
    {
        return DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('roles.name', 'ADMINISTRADOR')->where('role_user.status', 'ACTIVE')->pluck('user_id')->all();
    }

    public function test_administrator_role_cannot_be_assigned_to_a_second_user(): void
    {
        $other = $this->account();
        $this->postJson("/api/v1/admin/users/{$other->id}/roles", ['role_id' => Role::where('name', 'ADMINISTRADOR')->value('id')])
            ->assertStatus(409)->assertJsonPath('message', 'El rol de administrador solo puede tenerlo un usuario. Usa «Transferir administración».');
        $this->assertSame([$this->administrator->id], $this->activeAdministrators());
    }

    public function test_administrator_role_cannot_be_revoked_and_account_cannot_be_deactivated(): void
    {
        $adminRole = Role::where('name', 'ADMINISTRADOR')->value('id');
        $this->deleteJson("/api/v1/admin/users/{$this->administrator->id}/roles/{$adminRole}")->assertStatus(409);
        $this->patchJson("/api/v1/admin/users/{$this->administrator->id}/status", ['status' => 'INACTIVE'])->assertStatus(409);
        $this->assertSame('ACTIVE', $this->administrator->refresh()->status);
        $this->assertSame([$this->administrator->id], $this->activeAdministrators());
    }

    public function test_transfer_moves_the_single_role_and_requires_the_current_password(): void
    {
        $next = $this->account('DOCENTE');
        $this->postJson("/api/v1/admin/users/{$next->id}/transfer-administration", ['password' => 'incorrecta'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertSame([$this->administrator->id], $this->activeAdministrators());

        $this->postJson("/api/v1/admin/users/{$next->id}/transfer-administration", ['password' => 'Clave-Actual-2026'])->assertOk();
        $this->assertSame([$next->id], $this->activeAdministrators());
        $this->assertTrue(AuditLog::where('action', 'ADMINISTRATION_TRANSFERRED')->where('entity_id', $next->id)->exists());
    }

    public function test_transfer_rejects_inactive_accounts(): void
    {
        $inactive = $this->account();
        $inactive->forceFill(['status' => 'INACTIVE'])->save();
        $this->postJson("/api/v1/admin/users/{$inactive->id}/transfer-administration", ['password' => 'Clave-Actual-2026'])
            ->assertStatus(409);
        $this->assertSame([$this->administrator->id], $this->activeAdministrators());
    }
}
