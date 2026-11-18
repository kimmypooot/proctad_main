<?php

namespace Tests\Feature;

use App\Models\FieldOffice;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VerifyTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_id_shows_limited_info_without_authentication(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);

        $this->get("/verify/{$member->proctad_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Verify')
                ->where('result.proctad_id', $member->proctad_id)
                ->where('result.name', $member->name)
                ->where('result.field_office', $office->name)
                // Limited info only: no email, mobile, or agency exposure.
                ->missing('result.email')
                ->missing('result.mobile_number'));
    }

    public function test_legacy_pipe_suffixed_code_is_normalized_and_resolves(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);

        $this->get("/verify/{$member->proctad_id}|attendance")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('result.proctad_id', $member->proctad_id)
                ->where('code', $member->proctad_id));
    }

    /**
     * Imported members were renamed PROCTAD-2026-… → PROCTAD-CSCRO8-…, but
     * their old ID is printed on cards and encoded in QR codes people still
     * carry, so it must keep resolving — to the member, under the new ID.
     */
    public function test_pre_standardisation_id_on_old_cards_still_resolves(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        // Not mass assignable: only the legacy import sets it.
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $member->forceFill(['proctad_id' => 'PROCTAD-CSCRO8-2A90C', 'legacy_proctad_id' => 'PROCTAD-2026-2A90C'])->save();

        // As a legacy card's QR code encodes it: raw text with a pipe suffix.
        $this->get('/verify/PROCTAD-2026-2A90C|attendance')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('result.proctad_id', 'PROCTAD-CSCRO8-2A90C')
                ->where('result.name', $member->name));
    }

    public function test_names_show_the_middle_name_as_its_initial(): void
    {
        $member = Member::factory()->make([
            'first_name' => 'Juan', 'middle_name' => 'dela Rosa', 'last_name' => 'Cruz', 'suffix' => 'Jr.',
        ]);

        $this->assertSame('CRUZ, JUAN D. JR.', $member->name);
        $this->assertSame('JUAN D. CRUZ JR.', $member->nameFirstLast());
        // The full middle name is still what is recorded.
        $this->assertSame('DELA ROSA', $member->middle_name);
    }

    /**
     * A disqualified member's ID still resolves, so the page keys its headline off
     * `result.status` to avoid showing "Verified PROCTAD Member" over one. That only
     * works while the raw status reaches the page.
     */
    public function test_status_is_exposed_so_the_page_can_flag_non_active_members(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);

        foreach (['active', 'inactive', 'disqualified'] as $status) {
            $member = Member::factory()->create([
                'field_office_id' => $office->id,
                'status' => $status,
            ]);

            $this->get("/verify/{$member->proctad_id}")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('result.status', $status)
                    ->has('result.status_label')
                    ->has('result.status_variant'));
        }
    }

    /**
     * Certificate numbers are sequential, so an unthrottled public lookup lets
     * anyone walk the range and harvest every releasee's details.
     */
    public function test_public_verification_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->get('/verify/PROCTAD-CSCRO8-XXXXXX')->assertOk();
        }

        $this->get('/verify/PROCTAD-CSCRO8-XXXXXX')->assertStatus(429);
    }

    public function test_unknown_or_removed_id_shows_invalid_state(): void
    {
        $this->get('/verify/PROCTAD-CSCRO8-XXXXXX')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('result', null));

        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $member->delete();

        $this->get("/verify/{$member->proctad_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('result', null));
    }
}
