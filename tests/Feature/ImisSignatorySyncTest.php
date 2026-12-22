<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\FieldOffice;
use App\Models\Signatory;
use App\Models\TestingCenter;
use App\Models\User;
use App\Services\ImisSignatorySync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImisSignatorySyncTest extends TestCase
{
    use RefreshDatabase;

    private array $heads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.imis.directory_url' => 'http://imis.test/api/v1/proctad/users', 'services.imis.directory_token' => 't']);
        Http::fake(['imis.test/api/v1/proctad/signatories' => fn () => Http::response(['data' => $this->heads])]);
    }

    private function officeHead(int $id, string $name, string $code = 'BFO', string $type = 'field_office'): array
    {
        return ['id' => $id, 'name' => $name, 'position' => 'Director II', 'office_code' => $code, 'office_type' => $type];
    }

    public function test_it_takes_over_matching_entries_and_retires_former_heads(): void
    {
        $office = FieldOffice::factory()->create(['imis_code' => 'BFO']);
        $typed = Signatory::create(['field_office_id' => $office->id, 'name' => 'ATTY. JUAN D. CRUZ, CPA', 'position' => 'Director', 'active' => true, 'signature_path' => 'signatures/a.png']);
        $stale = Signatory::create(['name' => 'Someone Else', 'position' => 'OIC', 'active' => true]);
        $sync = app(ImisSignatorySync::class);

        $this->heads = [$this->officeHead(7, 'Atty. Juan D. Cruz'), $this->officeHead(1, 'Regional Head', 'ORD', 'regional_support_unit')];
        $sync->run();

        $this->assertSame([7, 'signatures/a.png'], [$typed->refresh()->imis_user_id, $typed->signature_path]);
        $this->assertFalse($stale->refresh()->active);
        $this->assertSame('Regional Head', Signatory::currentFor(null)->name);
        $this->assertSame([], $sync->run());

        $this->heads = [$this->officeHead(8, 'New Head'), $this->officeHead(1, 'Regional Head', 'ORD', 'regional_support_unit')];
        $sync->run();

        $this->assertFalse($typed->refresh()->active);
        $this->assertSame('New Head', Signatory::currentFor($office->id)->name);
    }

    public function test_nothing_changes_when_imis_lists_nobody(): void
    {
        $typed = Signatory::create(['name' => 'Kept', 'position' => 'Director', 'active' => true]);

        $this->assertNull(app(ImisSignatorySync::class)->run());
        $this->assertTrue($typed->refresh()->active);
    }

    public function test_only_a_testing_center_assignment_is_made_by_hand(): void
    {
        $this->heads = [$this->officeHead(1, 'Regional Head', 'ORD', 'regional_support_unit')];
        app(ImisSignatorySync::class)->run();
        $head = Signatory::sole();
        $center = TestingCenter::factory()->create();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);

        $this->actingAs($admin)->post('/signatories', ['name' => 'Typed', 'position' => 'X', 'active' => true])
            ->assertSessionHasErrors('source_id');
        $this->actingAs($admin)->post('/signatories', ['source_id' => $head->id, 'testing_center_id' => $center->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('Regional Head', Signatory::currentFor(null, $center->id)->name);

        // The name is IMIS's; a delete of the office entry would only be undone.
        $this->actingAs($admin)->put("/signatories/{$head->id}", ['name' => 'Renamed'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->delete("/signatories/{$head->id}")->assertSessionHas('error');
        $this->assertSame('Regional Head', $head->refresh()->name);
    }
}
