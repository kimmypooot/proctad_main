<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class UsersImisDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.imis.sso_url' => 'https://imis.test/api/v1/sso/validate',
            'services.imis.directory_url' => 'https://imis.test/api/v1/proctad/users',
            'services.imis.directory_token' => 'secret',
        ]);
    }

    private function person(array $over = []): array
    {
        return $over + [
            'id' => 7, 'username' => 'jcruz', 'fname' => 'Juan', 'mname' => '', 'lname' => 'Cruz',
            'email' => 'juan@csc.test', 'position' => 'Administrative Officer', 'photo_url' => null,
            'role_code' => 'fo_admin', 'office_code' => 'LFO-I', 'office_type' => 'field_office', 'office_name' => 'Leyte FO I',
        ];
    }

    /**
     * IMIS holds everything a Commission employee's record needs, so
     * "Register as test administrator" asks for nothing: it makes the account
     * (if they never opened PROCTAD) and the record, from IMIS.
     */
    public function test_an_imis_person_is_registered_in_one_click_with_no_form(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $fo = FieldOffice::factory()->create(['imis_code' => 'LFO-I']);
        Http::fake(['imis.test/api/v1/proctad/users/7' => Http::response(['data' => $this->person([
            'given_name' => 'Juan', 'sex' => 'male', 'birthday' => '1988-06-15', 'mobile' => '09171234567',
        ])])]);

        $this->actingAs($admin)->post('/users/imis/7/register-member')
            ->assertRedirect()->assertSessionHas('success');

        $user = User::where('imis_user_id', 7)->firstOrFail();
        $member = Member::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(UserRole::FoAdmin, $user->role, 'they keep their IMIS role');
        $this->assertSame('ADMINISTRATIVE OFFICER', mb_strtoupper($member->position));
        $this->assertSame('male', $member->sex);
        $this->assertSame('1988-06-15', $member->date_of_birth);
        $this->assertSame('09171234567', $member->mobile_number);
        $this->assertSame($fo->id, $member->field_office_id);
        $this->assertNull($member->testing_center_id);

        // A second click registers nobody twice.
        $this->actingAs($admin)->post('/users/imis/7/register-member')->assertSessionHas('success');
        $this->assertSame(1, Member::count());
    }

    public function test_registering_from_imis_creates_nothing_when_imis_cannot_answer(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        Http::fake(['imis.test/*' => Http::response([], 404)]);

        $this->actingAs($admin)->post('/users/imis/7/register-member')->assertSessionHas('error');
        $this->assertSame(0, Member::count());
    }

    /** A promotion recorded in IMIS reaches PROCTAD overnight, not only at that person's next sign-in. */
    public function test_the_sync_command_updates_records_without_waiting_for_a_sign_in(): void
    {
        $fo = FieldOffice::factory()->create(['imis_code' => 'LFO-I']);
        $staff = User::factory()->create(['role' => UserRole::FoAdmin, 'username' => 'jcruz', 'email' => 'juan@csc.test', 'field_office_id' => $fo->id]);
        $record = Member::factory()->create(['user_id' => $staff->id, 'position' => 'ADMIN. ASST. III', 'field_office_id' => $fo->id]);

        Http::fake([
            'imis.test/api/v1/proctad/users/7' => Http::response(['data' => $this->person(['position' => 'Administrative Officer II', 'birthday' => '1990-01-02', 'mobile' => null])]),
            'imis.test/api/v1/proctad/users' => Http::response(['data' => [$this->person(['position' => 'Administrative Officer II'])]]),
        ]);

        $this->artisan('proctad:sync-imis-members --dry-run')->assertSuccessful();
        $this->assertSame('ADMIN. ASST. III', mb_strtoupper($record->fresh()->position), 'a dry run saves nothing');

        $this->artisan('proctad:sync-imis-members')->assertSuccessful();
        $record->refresh();
        $this->assertSame('ADMINISTRATIVE OFFICER II', mb_strtoupper($record->position));
        $this->assertSame('1990-01-02', $record->date_of_birth);
        $this->assertSame(7, $staff->fresh()->imis_user_id, 'the account is linked as signing in would');
    }

    /** The Users page's "Sync from IMIS" pulls the hub's latest now, and says what changed. */
    public function test_sync_from_imis_button_updates_records_and_reports_the_changes(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $fo = FieldOffice::factory()->create(['imis_code' => 'LFO-I']);
        $staff = User::factory()->create(['role' => UserRole::FoAdmin, 'username' => 'jcruz', 'email' => 'juan@csc.test', 'field_office_id' => $fo->id]);
        $record = Member::factory()->create(['user_id' => $staff->id, 'position' => 'ADMIN. ASST. III', 'field_office_id' => $fo->id]);

        Http::fake([
            'imis.test/api/v1/proctad/users/7' => Http::response(['data' => $this->person(['position' => 'Administrative Officer II'])]),
            'imis.test/api/v1/proctad/users' => Http::response(['data' => [$this->person(['position' => 'Administrative Officer II'])]]),
        ]);

        $this->actingAs($admin)->post('/users/sync-imis', ['tab' => 'staff'])
            ->assertRedirect('/users?tab=staff')
            ->assertSessionHas('success');

        $this->assertSame('ADMINISTRATIVE OFFICER II', mb_strtoupper($record->fresh()->position));

        $this->actingAs($admin)->get('/users?tab=staff')->assertInertia(fn (Assert $page) => $page
            ->where('imisSync.last.updated', 1)
            ->where('imisSync.last.by', $admin->name));
    }

    public function test_sync_from_imis_changes_nothing_when_imis_is_down(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        Http::fake(['imis.test/*' => Http::response([], 500)]);

        $this->actingAs($admin)->post('/users/sync-imis')->assertSessionHas('error');
    }

    public function test_staff_tab_lists_imis_people_including_those_never_signed_in(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $fo = FieldOffice::factory()->create(['imis_code' => 'LFO-I']);
        Http::fake(['imis.test/*' => Http::response(['data' => [
            $this->person(),
            $this->person(['id' => 8, 'username' => 'nobody', 'email' => 'x@csc.test', 'role_code' => 'bogus_role']),
        ]])]);

        $this->actingAs($admin)->get('/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('source', 'imis')
            ->where('directoryDown', false)
            ->where('users.data.0.name', 'Juan Cruz')   // IMIS person with no local stub
            ->where('users.data.0.id', null)
            ->where('users.data.0.signed_in', false)
            ->where('users.data.0.field_office.id', $fo->id)
            // the unknown role is dropped; the break-glass admin stays visible
            ->has('users.data', 2)
            ->where('users.data.1.source', 'local'));

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer secret'));
    }

    public function test_imis_person_is_joined_to_their_local_stub(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $stub = User::factory()->create(['role' => UserRole::FoAdmin, 'imis_user_id' => 7, 'is_active' => false]);
        Http::fake(['imis.test/*' => Http::response(['data' => [$this->person()]])]);

        $this->actingAs($admin)->get('/users')->assertInertia(fn (Assert $page) => $page
            ->where('users.data.0.id', $stub->id)
            ->where('users.data.0.signed_in', true)
            ->where('users.data.0.is_active', false));
    }

    public function test_search_and_role_filters_apply_to_the_imis_list(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        Http::fake(['imis.test/*' => Http::response(['data' => [
            $this->person(),
            $this->person(['id' => 9, 'username' => 'mreyes', 'fname' => 'Maria', 'lname' => 'Reyes', 'email' => 'm@csc.test', 'role_code' => 'esd_admin']),
        ]])]);

        $this->actingAs($admin)->get('/users?search=reyes')->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 1)->where('users.data.0.username', 'mreyes'));

        $this->actingAs($admin)->get('/users?role=fo_admin')->assertInertia(fn (Assert $page) => $page
            ->where('users.data.0.username', 'jcruz'));
    }

    public function test_falls_back_to_local_accounts_when_imis_is_down(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        Http::fake(['imis.test/*' => Http::response('boom', 500)]);

        $this->actingAs($admin)->get('/users')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('source', 'local')->where('directoryDown', true)->has('users.data', 1));
    }

    public function test_imis_managed_account_can_only_be_activated_or_deactivated_here(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $stub = User::factory()->create(['role' => UserRole::FoAdmin, 'imis_user_id' => 7, 'first_name' => 'Juan', 'last_name' => 'Cruz']);

        $this->actingAs($admin)->put("/users/{$stub->id}", ['is_active' => false, 'role' => 'esd_admin', 'first_name' => 'Hacked'])
            ->assertRedirect();

        $stub->refresh();
        $this->assertFalse($stub->is_active);
        $this->assertSame(UserRole::FoAdmin, $stub->role);
        $this->assertSame('Juan', $stub->first_name);

        $this->actingAs($admin)->post("/users/{$stub->id}/send-password-reset")->assertStatus(422);
        $this->actingAs($admin)->post('/users', ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@b.test', 'role' => 'fo_admin'])->assertStatus(422);
    }

    public function test_command_registers_cleared_test_administrators_before_they_sign_in(): void
    {
        $regional = FieldOffice::factory()->create(['is_regional' => true]);
        $existing = User::factory()->create(['role' => UserRole::Member, 'username' => 'old1', 'email' => 'old@csc.test']);
        Http::fake(['imis.test/*' => Http::response(['data' => [
            $this->person(['id' => 30, 'username' => 'new1', 'email' => 'new@csc.test', 'fname' => 'Atty. Ana', 'given_name' => 'Ana', 'lname' => 'Lopez', 'sex' => 'female', 'role_code' => 'member', 'office_type' => 'regional_support_unit']),
            $this->person(['id' => 31, 'username' => 'old1', 'email' => 'old@csc.test', 'role_code' => 'member', 'office_type' => 'regional_support_unit']),
            $this->person(['id' => 32, 'username' => 'staff1', 'email' => 's@csc.test', 'role_code' => 'fo_admin']),   // staff: not touched
        ]])]);

        $this->artisan('proctad:register-imis-members', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Member::count());

        $this->artisan('proctad:register-imis-members')->assertSuccessful();

        $new = User::where('imis_user_id', 30)->firstOrFail();
        $this->assertSame(UserRole::Member, $new->role);
        $this->assertSame($regional->id, $new->field_office_id);
        $this->assertNull($new->last_login_at);                       // they have not signed in
        $member = Member::where('user_id', $new->id)->firstOrFail();
        $this->assertSame('ANA', $member->first_name);
        $this->assertSame('female', $member->sex);
        $this->assertTrue($member->isRegionWide());
        $this->assertSame(1, Member::where('user_id', $existing->id)->count());
        $this->assertNull(User::where('imis_user_id', 32)->first());   // staff are left to sign in
        $this->assertSame(2, Member::count());

        // Running again changes nothing.
        $this->artisan('proctad:register-imis-members')->assertSuccessful();
        $this->assertSame(2, Member::count());
    }

    public function test_only_external_members_are_told_they_need_a_testing_center(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $regional = FieldOffice::factory()->create(['is_regional' => true]);
        $field = FieldOffice::factory()->create(['is_regional' => false]);

        // CSC employees cleared by IMIS (the `member` role), region-wide and field-office placed.
        foreach ([$regional, $field] as $i => $office) {
            $u = User::factory()->create(['role' => UserRole::Member, 'imis_user_id' => 100 + $i, 'field_office_id' => $office->id]);
            Member::factory()->create(['user_id' => $u->id, 'testing_center_id' => null, 'field_office_id' => $office->id]);
        }
        // An external test administrator with no center: genuinely incomplete.
        $ext = User::factory()->create(['role' => UserRole::Member]);
        Member::factory()->create(['user_id' => $ext->id, 'testing_center_id' => null, 'field_office_id' => null]);

        $flags = $this->actingAs($admin)->get('/members')->viewData('page')['props']['members']['data'];
        $byUser = collect($flags)->mapWithKeys(fn ($m) => [$m['email'] => $m['needs_testing_center']]);

        $this->assertSame(1, $byUser->filter()->count());
        $this->assertTrue($byUser[Member::where('user_id', $ext->id)->value('email')]);
    }

    public function test_members_page_lists_imis_test_administrators_not_in_the_registry(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $registered = User::factory()->create(['role' => UserRole::Member, 'imis_user_id' => 21]);
        Member::factory()->create(['user_id' => $registered->id]);
        $signedIn = User::factory()->create(['role' => UserRole::Member, 'imis_user_id' => 22]);
        Http::fake(['imis.test/*' => Http::response(['data' => [
            $this->person(['id' => 20, 'username' => 'new1', 'email' => 'n@csc.test', 'role_code' => 'member', 'office_type' => 'regional_support_unit']),
            $this->person(['id' => 21, 'username' => 'done', 'email' => 'd@csc.test', 'role_code' => 'member']),
            $this->person(['id' => 22, 'username' => 'nore', 'email' => 'r@csc.test', 'role_code' => 'member']),
        ]])]);

        $this->actingAs($admin)->get('/members')->assertInertia(fn (Assert $page) => $page
            ->where('unregistered.count', 2)
            ->where('unregistered.people', []));     // listed only when asked for

        $this->actingAs($admin)->get('/members?unregistered=1')->assertInertia(fn (Assert $page) => $page
            ->has('unregistered.people', 2)
            ->where('unregistered.people.0.user_id', null)           // never signed in
            ->where('unregistered.people.0.region_wide', true)
            ->where('unregistered.people.1.user_id', $signedIn->id)); // can be registered
    }

    public function test_imis_test_administrators_without_an_account_are_listed_as_pending(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        User::factory()->create(['role' => UserRole::Member, 'imis_user_id' => 21]);   // already signed in
        Http::fake(['imis.test/*' => Http::response(['data' => [
            $this->person(['id' => 20, 'username' => 'legal1', 'fname' => 'Ana', 'lname' => 'Lopez', 'email' => 'ana@csc.test', 'role_code' => 'member', 'office_type' => 'regional_support_unit', 'office_name' => 'Legal Services Division']),
            $this->person(['id' => 21, 'username' => 'signed', 'email' => 's@csc.test', 'role_code' => 'member', 'office_type' => 'regional_support_unit']),
            $this->person(['id' => 22, 'username' => 'leyte1', 'fname' => 'Pia', 'lname' => 'Uy', 'email' => 'pia@csc.test', 'role_code' => 'member', 'office_type' => 'field_office']),
        ]])]);

        // Not on the staff list, and counted as pending on the members tab.
        $this->actingAs($admin)->get('/users')->assertInertia(fn (Assert $page) => $page
            ->where('counts.pending', 2)
            ->has('users.data', 1));    // just the Super Administrator

        $this->actingAs($admin)->get('/users?tab=members&linked=pending')->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 2)
            ->where('users.data.0.name', 'Ana Lopez')
            ->where('users.data.0.region_wide', true)
            ->where('users.data.0.signed_in', false)
            ->where('users.data.1.region_wide', false));
    }
}
