<?php

namespace Tests\Feature\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Notifications\AccessInvitation;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\InventoryData as Data;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserAccessManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $root;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'root']);
        $this->root = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550301']);
        $this->seed(AuthorizationSeeder::class);
        $this->person = User::factory()->create(['role_id' => Role::where('canonical_key', 'customer')->value('id'), 'phone' => '3125550302', 'password' => 'SameIdentityPass123']);
        $this->actingAs($this->root, 'api');
    }

    private function grant(string $key, array $extra = []): array
    {
        return array_replace(['kind' => 'role', 'role_id' => Role::where('canonical_key', $key)->value('id'), 'scope_type' => 'global', 'scope_id' => null, 'limits' => [], 'request_id' => (string) Str::uuid()], $extra);
    }

    private function body(?User $user = null, array $extra = []): array
    {
        $user ??= $this->person;

        return array_replace(['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'status' => $user->status, 'employee_id' => null, 'reason' => 'Revisión ficticia de accesos', 'grants' => [], 'revoke' => [], 'denials' => [], 'activate_scoped' => false], $extra);
    }

    private function save(array $body, ?User $user = null): array
    {
        $path = '/api/authorization/users/'.($user ?? $this->person)->id.'/access';
        $review = $this->postJson($path.'/preview', $body)->assertOk()->json('data');
        $this->putJson($path, $body + ['review_token' => $review['review_token']])->assertOk();

        return $review;
    }

    private function invitation(User $user, bool $activate = false): array
    {
        Notification::fake();
        $result = $this->postJson('/api/authorization/users/'.$user->id.'/invitations', ['reason' => 'Invitación ficticia individual', 'activate_on_accept' => $activate])->assertOk()->json('data');
        $url = null;
        Notification::assertSentTo($user, AccessInvitation::class, function ($notification) use ($user, &$url) {
            $url = $notification->toMail($user)->actionUrl;

            return true;
        });
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return $result + ['token' => $query['token'], 'url' => $url];
    }

    public function test_editor_reuses_settings_shell_and_searches_email_phone_and_status(): void
    {
        $this->actingAs($this->root, 'web')->get('/settings')->assertOk()->assertSee('Usuarios y accesos');
        $this->get('/authorization')->assertOk()->assertSee('data-preview-access', false)->assertSee('Vista previa de consolidación')->assertSee('id="app-sidebar"', false);
        $this->actingAs($this->root, 'api')->getJson('/api/authorization?q='.urlencode($this->person->email))->assertOk()->assertJsonCount(1, 'data.users.data')->assertJsonPath('data.users.data.0.id', $this->person->id)->assertJsonPath('data.users.data.0.last_access_at', null);
        $this->getJson('/api/authorization?q=3125550302&status=inactive')->assertOk()->assertJsonCount(0, 'data.users.data');
        $this->getJson('/api/authorization?q=3125550302&status=active')->assertOk()->assertJsonCount(1, 'data.users.data');
        $this->actingAs($this->person, 'api')->getJson('/api/authorization/users/'.$this->root->id)->assertForbidden();
    }

    public function test_review_rolls_back_and_confirm_is_atomic_and_replayable(): void
    {
        $body = $this->body(extra: ['email' => 'reviewed@example.test', 'grants' => [$this->grant('warehouse_manager'), $this->grant('technician')], 'activate_scoped' => true]);
        $hash = $this->person->password;
        $audits = DB::table('inventory_audits')->count();
        $path = '/api/authorization/users/'.$this->person->id.'/access';
        $review = $this->postJson($path.'/preview', $body)->assertOk()->assertJsonCount(2, 'data.after.assignments')->json('data');
        $this->assertDatabaseCount('authorization_role_assignments', 0);
        $this->assertSame($audits, DB::table('inventory_audits')->count());
        $this->assertSame(1, (int) $this->person->fresh()->authorization_version);
        $payload = $body + ['review_token' => $review['review_token']];
        $this->putJson($path, $payload)->assertOk()->assertJsonPath('data.replayed', false);
        $this->putJson($path, $payload)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertDatabaseCount('authorization_role_assignments', 2);
        $audit = DB::table('inventory_audits')->where('action', 'authorization_user_saved')->first();
        $this->assertNotSame(json_decode($audit->old_values, true)['contact_fingerprints']['email'], json_decode($audit->new_values, true)['contact_fingerprints']['email']);
        $this->assertStringNotContainsString('reviewed@example.test', $audit->new_values);
        $this->assertSame($hash, $this->person->fresh()->password);
        $this->assertTrue(app(AuthorizationService::class)->allows($this->person, 'inventory.dispatch'));
        $this->assertTrue(app(AuthorizationService::class)->allows($this->person, 'mobile.receive'));
    }

    public function test_three_roles_combine_in_mobile_contract_and_revoking_one_preserves_the_others(): void
    {
        $this->save($this->body(extra: [
            'grants' => [$this->grant('warehouse_manager'), $this->grant('technician'), $this->grant('cashier')],
            'activate_scoped' => true,
            'denials' => ['inventory.view'],
        ]));
        $auth = app(AuthorizationService::class);
        $contract = $auth->contract($this->person->fresh());
        $this->assertCount(3, $contract['roles']);
        $this->assertContains('mobile.receive', $contract['permissions']);
        $this->assertContains('sales.record_own', $contract['permissions']);
        $this->assertContains('inventory.capture', $contract['permissions']);
        $this->assertNotContains('inventory.view', $contract['permissions']);
        $this->assertNotContains('inventory', array_column($contract['modules'], 'id'));
        $this->assertContains('cashier', array_column($contract['modules'], 'id'));
        $assignment = DB::table('authorization_role_assignments')
            ->where('user_id', $this->person->id)
            ->where('role_id', Role::where('canonical_key', 'technician')->value('id'))->first();
        $this->save($this->body(extra: [
            'denials' => ['inventory.view'],
            'revoke' => [['kind' => 'role', 'id' => $assignment->id]],
        ]));
        $after = $auth->contract($this->person->fresh());
        $this->assertCount(2, $after['roles']);
        $this->assertNotSame($contract['revision'], $after['revision']);
        $this->assertNotContains('mobile.receive', $after['permissions']);
        $this->assertNotContains('events.view_assigned', $after['permissions']);
        $this->assertContains('inventory.capture', $after['permissions']);
        $this->assertContains('sales.record_own', $after['permissions']);
    }

    public function test_reviews_reject_tampering_stale_roles_actor_or_expiry_without_writes(): void
    {
        $path = '/api/authorization/users/'.$this->person->id.'/access';
        $body = $this->body(extra: ['name' => 'Nombre revisado']);
        $review = $this->postJson($path.'/preview', $body)->assertOk()->json('data.review_token');
        $this->putJson($path, array_replace($body, ['name' => 'Nombre distinto', 'review_token' => $review]))->assertConflict();
        DB::table('roles')->where('canonical_key', 'technician')->update(['description' => 'Otra definición']);
        $this->putJson($path, $body + ['review_token' => $review])->assertConflict();
        $review = $this->postJson($path.'/preview', $body)->assertOk()->json('data.review_token');
        $this->travel(16)->minutes();
        $this->putJson($path, $body + ['review_token' => $review])->assertConflict();
        $this->assertNotSame('Nombre revisado', $this->person->fresh()->name);
    }

    public function test_family_pilot_logs_in_once_per_person_with_two_functions_and_original_accounts_intact(): void
    {
        $brothers = [$this->person, User::factory()->create(['phone' => '3125550303', 'password' => 'SameIdentityPass123', 'role_id' => $this->person->role_id])];
        $profiles = [['warehouse_manager', 'technician'], ['cashier', 'event_coordinator']];
        $checks = [['inventory.dispatch', 'mobile.receive'], ['sales.record_own', 'events.reschedule']];
        $rootPassword = $this->root->password;
        foreach ($brothers as $i => $brother) {
            $this->actingAs($this->root, 'api');
            $this->save($this->body($brother, ['grants' => array_map(fn ($role) => $this->grant($role), $profiles[$i]), 'activate_scoped' => true]), $brother);
            Auth::shouldUse('web');
            Auth::guard('web')->logout();
            $this->post('/login', ['email' => $brother->email, 'password' => 'SameIdentityPass123'])->assertRedirect('/workspace');
            $this->assertAuthenticatedAs($brother, 'web');
            $this->get('/workspace')->assertOk();
            foreach ($checks[$i] as $permission) {
                $this->assertTrue(app(AuthorizationService::class)->allows(Auth::guard('web')->user(), $permission));
            }
            $this->assertSame(2, app(AuthorizationService::class)->roles($brother)->count());
            Auth::guard('web')->logout();
        }
        $this->assertDatabaseCount('users', 3);
        $this->assertSame($rootPassword, $this->root->fresh()->password);
        $this->assertSame(1, (int) $this->root->fresh()->authorization_version);
    }

    public function test_creation_reuses_explicit_employee_and_customer_without_contact_matching_or_new_profiles(): void
    {
        $employee = Data::insert('employees', ['name' => 'Empleado ficticio', 'email' => 'linked@example.test', 'phone' => '3125550304', 'salary' => 0]);
        $client = Data::insert('clients', ['name' => 'Cliente ficticio', 'email' => 'linked@example.test', 'phone' => '3125550304', 'active' => true]);
        $body = $this->body(extra: ['name' => 'Cuenta nueva ficticia', 'email' => 'linked@example.test', 'phone' => '3125550304', 'status' => 'inactive', 'employee_id' => $employee, 'client_id' => $client, 'activate_scoped' => true]);
        $review = $this->postJson('/api/authorization/access/preview', $body)->assertOk()->json('data.review_token');
        $this->assertDatabaseCount('users', 2);
        $id = $this->postJson('/api/authorization/access', $body + ['review_token' => $review])->assertOk()->json('data.id');
        $this->assertSame($id, DB::table('employees')->where('id', $employee)->value('user_id'));
        $this->assertDatabaseHas('website_customer_links', ['user_id' => $id, 'client_id' => $client]);
        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseCount('employees', 1);
        $this->assertNull(User::find($id)->role_id);
        $this->assertSame('inactive', User::find($id)->status);
    }

    public function test_employee_already_linked_or_customer_collision_rolls_back_all_changes(): void
    {
        $employee = Data::insert('employees', ['name' => 'Otro empleado', 'email' => 'other@example.test', 'phone' => '3125550305', 'salary' => 0, 'user_id' => $this->root->id]);
        $body = $this->body(extra: ['employee_id' => $employee, 'grants' => [$this->grant('technician')]]);
        $this->postJson('/api/authorization/users/'.$this->person->id.'/access/preview', $body)->assertUnprocessable();
        $this->assertDatabaseCount('authorization_role_assignments', 0);
        $this->assertSame($this->root->id, DB::table('employees')->where('id', $employee)->value('user_id'));
        $client = Data::insert('clients', ['name' => 'Cliente con cuenta', 'phone' => '3125550315', 'active' => true]);
        Data::insert('website_customer_links', ['user_id' => $this->root->id, 'client_id' => $client, 'granted_by' => $this->root->id]);
        $this->postJson('/api/authorization/users/'.$this->person->id.'/access/preview', $this->body(extra: ['client_id' => $client]))->assertUnprocessable();
        $this->assertDatabaseMissing('website_customer_links', ['user_id' => $this->person->id]);
    }

    public function test_editor_delegates_only_within_the_actors_scope_limits_and_lifetime(): void
    {
        $operator = User::factory()->create(['role_id' => $this->person->role_id, 'phone' => '3125550316']);
        $role = Role::create(['name' => 'access_operator', 'active' => true, 'permissions_configured' => true]);
        foreach (['users.view', 'users.update', 'permissions.assign'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => $permission]);
        }
        $warehouse = Data::insert('inventory_locations', ['name' => 'Matriz sintética', 'code' => 'DEL-M', 'type' => 'warehouse']);
        $branch = Data::insert('inventory_locations', ['name' => 'Sucursal sintética', 'code' => 'DEL-S', 'type' => 'stand']);
        $base = ['scope_type' => 'global', 'reason' => 'Autoridad delegada ficticia'];
        $this->postJson('/api/authorization/users/'.$operator->id.'/assignments', $base + ['kind' => 'role', 'role_id' => $role->id, 'request_id' => (string) Str::uuid()])->assertOk();
        $this->postJson('/api/authorization/users/'.$operator->id.'/assignments', ['kind' => 'permission', 'permission' => 'sales.price.override', 'scope_type' => 'sale_location', 'scope_id' => $warehouse, 'limits' => ['discount_bps' => 1000], 'expires_at' => now()->addHour()->toIso8601String(), 'reason' => 'Límite delegado ficticio', 'request_id' => (string) Str::uuid()])->assertOk();
        $this->postJson('/api/authorization/users/'.$operator->id.'/activate-scoped', ['reason' => 'Activación de operador de prueba'])->assertOk();
        $grant = ['kind' => 'permission', 'permission' => 'sales.price.override', 'scope_type' => 'sale_location', 'scope_id' => $warehouse, 'limits' => ['discount_bps' => 500], 'expires_at' => now()->addMinutes(30)->toIso8601String(), 'request_id' => (string) Str::uuid()];
        $this->actingAs($operator, 'api');
        $this->save($this->body(extra: ['grants' => [$grant], 'activate_scoped' => true]));
        $bad = $grant;
        $bad['scope_id'] = $branch;
        $bad['request_id'] = (string) Str::uuid();
        $this->postJson('/api/authorization/users/'.$this->person->id.'/access/preview', $this->body(extra: ['grants' => [$bad]]))->assertForbidden();
        $this->assertDatabaseCount('authorization_permission_assignments', 2);
    }

    public function test_invitation_is_one_use_bound_to_email_and_does_not_expose_credentials(): void
    {
        $invitation = $this->invitation($this->person);
        $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/acceso/invitacion/', $invitation['url']);
        $row = DB::table('access_invitations')->where('id', $invitation['id'])->first();
        $this->assertNotSame($invitation['token'], $row->token_hash);
        $this->assertStringNotContainsString($invitation['token'], DB::table('inventory_audits')->get()->toJson());
        Auth::shouldUse('web');
        Auth::guard('web')->logout();
        $this->get($invitation['url'])->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('autocomplete="new-password"', false);
        $body = ['token' => $invitation['token'], 'password' => 'NewInvitedPassword123', 'password_confirmation' => 'NewInvitedPassword123'];
        $this->post('/acceso/invitacion/'.$invitation['id'], $body)->assertRedirect('/workspace');
        $this->assertAuthenticatedAs($this->person, 'web');
        $this->assertTrue(Hash::check('NewInvitedPassword123', $this->person->fresh()->password));
        $this->assertNotNull($this->person->fresh()->email_verified_at);
        $this->post('/acceso/invitacion/'.$invitation['id'], $body)->assertGone();
        $this->assertStringNotContainsString('NewInvitedPassword123', DB::table('inventory_audits')->get()->toJson());
    }

    public function test_revoked_expired_or_changed_email_invitation_cannot_be_used(): void
    {
        $first = $this->invitation($this->person);
        $this->deleteJson('/api/authorization/users/'.$this->person->id.'/invitations/'.$first['id'], ['reason' => 'Revocación de prueba'])->assertOk();
        Auth::shouldUse('web');
        $this->get($first['url'])->assertGone();
        $this->actingAs($this->root, 'api');
        $second = $this->invitation($this->person);
        DB::table('users')->where('id', $this->person->id)->update(['email' => 'changed@example.test']);
        Auth::shouldUse('web');
        $this->get($second['url'])->assertGone();
        $this->actingAs($this->root, 'api');
        $third = $this->invitation($this->person->fresh());
        $this->travel(49)->hours();
        Auth::shouldUse('web');
        $this->get($third['url'])->assertGone();
    }

    public function test_invitation_reactivation_requires_explicit_authorization_and_suspension_revokes_old_links(): void
    {
        DB::table('users')->where('id', $this->person->id)->update(['status' => 'inactive']);
        $invitation = $this->invitation($this->person->fresh(), true);
        Auth::shouldUse('web');
        $this->post('/acceso/invitacion/'.$invitation['id'], ['token' => $invitation['token'], 'password' => 'ActivatedPassword123', 'password_confirmation' => 'ActivatedPassword123'])->assertRedirect('/workspace');
        $this->assertSame('active', $this->person->fresh()->status);
        $this->actingAs($this->root, 'api');
        $other = $this->invitation($this->person->fresh(), true);
        $this->putJson('/api/authorization/users/'.$this->person->id, $this->body(extra: ['status' => 'inactive']))->assertOk();
        Auth::shouldUse('web');
        Auth::guard('web')->logout();
        $this->get($other['url'])->assertGone();
        $this->from('/login')->post('/login', ['email' => $this->person->email, 'password' => 'ActivatedPassword123'])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_valid_invitation_can_open_after_a_web_session_was_revoked(): void
    {
        $this->postJson('/api/authorization/users/'.$this->person->id.'/revoke-sessions', ['reason' => 'Sesión anterior retirada'])->assertOk();
        $invitation = $this->invitation($this->person);
        $this->actingAs($this->person, 'web')->withSession(['authorization_session_version' => 0])->get($invitation['url'])->assertOk();
        $this->assertGuest('web');
        $this->assertSame('active', $this->person->fresh()->status);
    }

    public function test_session_epoch_invalidates_old_web_session_and_login_records_current_epoch(): void
    {
        $this->actingAs($this->root, 'api')->postJson('/api/authorization/users/'.$this->person->id.'/revoke-sessions', ['reason' => 'Revocar acceso de dispositivos'])->assertOk();
        $this->assertSame(1, (int) $this->person->fresh()->session_version);
        $this->actingAs($this->person, 'web')->withSession(['authorization_session_version' => 0])->get('/workspace')->assertUnauthorized();
        Auth::shouldUse('web');
        $this->post('/login', ['email' => $this->person->email, 'password' => 'SameIdentityPass123'])->assertRedirect();
        $this->assertSame(1, session('authorization_session_version'));
        $this->get('/workspace')->assertOk();
    }

    public function test_revocation_invalidates_all_refresh_tokens_and_only_the_targets_sessions(): void
    {
        foreach ([[$this->person, false, 'a'], [$this->person, true, 'b'], [$this->root, false, 'c']] as [$user, $revoked, $suffix]) {
            $id = str_repeat($suffix, 80);
            DB::table('oauth_access_tokens')->insert(['id' => $id, 'user_id' => $user->id, 'client_id' => (string) Str::uuid(), 'name' => 'synthetic', 'scopes' => '[]', 'revoked' => $revoked]);
            DB::table('oauth_refresh_tokens')->insert(['id' => str_repeat(strtoupper($suffix), 80), 'access_token_id' => $id, 'revoked' => false]);
            if ($suffix !== 'b') {
                DB::table('sessions')->insert(['id' => $suffix, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
            }
        }
        $this->postJson('/api/authorization/users/'.$this->person->id.'/revoke-sessions', ['reason' => 'Cerrar todos los dispositivos'])->assertOk();
        $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => str_repeat('B', 80), 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => str_repeat('A', 80), 'revoked' => true]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => str_repeat('c', 80), 'revoked' => false]);
        $this->assertDatabaseHas('sessions', ['id' => 'c', 'user_id' => $this->root->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $this->person->id]);
        $this->assertArrayNotHasKey('session_version', $this->person->fresh()->toArray());
    }

    public function test_matching_contacts_alone_do_not_link_employee_or_customer(): void
    {
        Data::insert('employees', ['name' => 'Contacto idéntico', 'email' => $this->person->email, 'phone' => $this->person->phone, 'salary' => 0]);
        Data::insert('clients', ['name' => 'Contacto idéntico', 'email' => $this->person->email, 'phone' => $this->person->phone, 'active' => true]);
        $this->save($this->body(extra: ['grants' => [$this->grant('technician')], 'activate_scoped' => true]));
        $this->assertDatabaseMissing('employees', ['user_id' => $this->person->id]);
        $this->assertDatabaseMissing('website_customer_links', ['user_id' => $this->person->id]);
    }

    public function test_reserved_role_bypass_and_modification_of_superior_definitions_are_denied(): void
    {
        $admin = User::factory()->create(['phone' => '3125550310', 'role_id' => Role::firstOrCreate(['name' => 'admin'])->id]);
        $custom = Role::create(['name' => 'technical_custom', 'active' => true, 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $custom->id, 'permission' => 'platform.admin']);
        $this->actingAs($admin, 'api')->putJson('/api/authorization/users/'.$this->person->id, $this->body(extra: ['roles' => [$custom->id]]))->assertForbidden();
        $this->putJson('/api/authorization/roles/'.$custom->id, ['name' => $custom->name, 'permissions' => [], 'active' => false, 'reason' => 'No administrar privilegios técnicos'])->assertForbidden();
        $this->actingAs($this->person, 'api')->postJson('/api/authorization/users/'.$this->person->id.'/access/preview', $this->body(extra: ['grants' => [$this->grant('root')]]))->assertForbidden();
    }

    public function test_role_revision_prevents_lost_updates_and_audit_keeps_before_permissions(): void
    {
        $role = Role::where('canonical_key', 'technician')->firstOrFail();
        $revision = app(\App\Services\Authorization\AuthorizationAdmin::class)->roleRevision($role);
        DB::table('roles')->where('id', $role->id)->update(['description' => 'Editado por otro administrador']);
        $body = ['name' => $role->name, 'description' => 'Nueva descripción', 'active' => true, 'permissions' => [], 'reason' => 'Revisión de definición técnica', 'expected_revision' => $revision];
        $this->putJson('/api/authorization/roles/'.$role->id, $body)->assertConflict();
        $body['expected_revision'] = app(\App\Services\Authorization\AuthorizationAdmin::class)->roleRevision($role->fresh());
        $this->putJson('/api/authorization/roles/'.$role->id, $body)->assertOk();
        $audit = DB::table('inventory_audits')->where('action', 'authorization_role_saved')->first();
        $this->assertContains('mobile.receive', json_decode($audit->old_values, true)['permissions']);
    }

    public function test_consolidation_only_reports_conflicts_and_never_moves_or_combines_accounts(): void
    {
        foreach ([$this->root, $this->person] as $index => $user) {
            Data::insert('employees', ['name' => 'Empleado '.$index, 'email' => 'e'.$index.'@example.test', 'phone' => '312555031'.($index + 1), 'salary' => 0, 'user_id' => $user->id]);
            $client = Data::insert('clients', ['name' => 'Cliente '.$index, 'phone' => '312555032'.($index + 1), 'active' => true]);
            Data::insert('website_customer_links', ['user_id' => $user->id, 'client_id' => $client, 'granted_by' => $this->root->id]);
        }
        Data::insert('inventory_capture_drafts', ['user_id' => $this->person->id, 'request_id' => (string) Str::uuid(), 'status' => 'submitted', 'conversation' => []]);
        Data::insert('event_operation_documents', ['kind' => 'test', 'resource_id' => 1, 'revision' => 1, 'fingerprint' => str_repeat('f', 64), 'snapshot' => [], 'generated_by' => $this->person->id]);
        $before = [DB::table('users')->get()->toJson(), DB::table('employees')->get()->toJson(), DB::table('website_customer_links')->get()->toJson()];
        $body = ['source_id' => $this->person->id, 'target_id' => $this->root->id, 'classification' => 'same_person', 'identity_evidence' => 'Identidad revisada con evidencia ficticia'];
        $response = $this->postJson('/api/authorization/consolidation/preview', $body)->assertOk()->assertJsonPath('data.can_execute', false)->assertJsonPath('data.source.references.documents.count', 1)->assertJsonPath('data.source.references.pending_captures.count', 1)->assertJsonPath('data.source.references.shifts.available', false);
        $this->assertGreaterThanOrEqual(5, count($response->json('data.conflicts')));
        $this->assertSame($before, [DB::table('users')->get()->toJson(), DB::table('employees')->get()->toJson(), DB::table('website_customer_links')->get()->toJson()]);
        $this->postJson('/api/authorization/consolidation/preview', array_replace($body, ['classification' => 'shared']))->assertOk()->assertJsonPath('data.can_execute', false)->assertJsonFragment(['decision' => 'Cuenta compartida: crear cuentas personales independientes para cada familiar. Nunca fusionarla con una persona.']);
        $this->actingAs($this->person, 'api')->postJson('/api/authorization/consolidation/preview', $body)->assertForbidden();
    }
}
