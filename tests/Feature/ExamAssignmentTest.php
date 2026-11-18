<?php

namespace Tests\Feature;

use App\Enums\AssignmentStatus;
use App\Enums\ExamRole;
use App\Enums\PerformanceRating;
use App\Enums\UserRole;
use App\Jobs\SendAssignmentConfirmation;
use App\Models\AuditLog;
use App\Models\ExamAssignment;
use App\Models\Examination;
use App\Models\ExaminationSchool;
use App\Models\ExamRoom;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ExamAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private FieldOffice $leyte;

    private FieldOffice $samar;

    private Examination $exam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leyte = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $this->samar = FieldOffice::create(['name' => 'Samar Field Office', 'code' => 'SAM']);
        $this->exam = Examination::factory()->create();
    }

    /** Room-role assignments must stay inside the venue's field office, which
     *  the venue inherits from its school — so the school drives the match. */
    private function venueIn(FieldOffice $office): ExaminationSchool
    {
        return ExaminationSchool::factory()->create([
            'examination_id' => $this->exam->id,
            'school_id' => School::factory()->forFieldOffice($office->id)->create()->id,
        ]);
    }

    public function test_fo_admin_assigns_only_own_fo_members(): void
    {
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $this->leyte->id]);
        $ownMember = Member::factory()->create(['field_office_id' => $this->leyte->id]);
        $otherMember = Member::factory()->create(['field_office_id' => $this->samar->id]);

        $this->actingAs($admin)
            ->post("/examinations/{$this->exam->id}/assignments", [
                'member_id' => $ownMember->id,
                'role' => ExamRole::RoomExaminer->value,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('exam_assignments', [
            'examination_id' => $this->exam->id,
            'member_id' => $ownMember->id,
            'field_office_id' => $this->leyte->id,
        ]);

        $this->actingAs($admin)
            ->post("/examinations/{$this->exam->id}/assignments", [
                'member_id' => $otherMember->id,
                'role' => ExamRole::Proctor->value,
            ])
            ->assertForbidden();
    }

    public function test_duplicate_assignment_is_rejected(): void
    {
        $esd = User::factory()->create(['role' => UserRole::EsdAdmin]);
        $member = Member::factory()->create(['field_office_id' => $this->leyte->id]);

        ExamAssignment::factory()->create([
            'examination_id' => $this->exam->id,
            'member_id' => $member->id,
            'field_office_id' => $this->leyte->id,
        ]);

        $this->actingAs($esd)
            ->post("/examinations/{$this->exam->id}/assignments", [
                'member_id' => $member->id,
                'role' => ExamRole::Proctor->value,
            ])
            ->assertSessionHasErrors('member_id');
    }

    public function test_update_sets_rating_and_manual_attendance_and_writes_audit(): void
    {
        $esd = User::factory()->create(['role' => UserRole::EsdAdmin]);
        $assignment = ExamAssignment::factory()->create([
            'examination_id' => $this->exam->id,
            'member_id' => Member::factory()->create(['field_office_id' => $this->leyte->id])->id,
            'field_office_id' => $this->leyte->id,
            'role' => ExamRole::Proctor,
        ]);

        $this->actingAs($esd)
            ->put("/assignments/{$assignment->id}", [
                'role' => ExamRole::RoomExaminer->value,
                'performance_rating' => PerformanceRating::Outstanding->value,
                'remarks' => 'Excellent handling of the room.',
                'attended' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $assignment->refresh();
        $this->assertTrue($assignment->role->is(ExamRole::RoomExaminer));
        $this->assertSame(PerformanceRating::Outstanding, $assignment->performance_rating);
        $this->assertNotNull($assignment->attendance_confirmed_at);
        $this->assertSame($esd->id, $assignment->attendance_confirmed_by);

        $this->assertTrue(AuditLog::where('auditable_type', ExamAssignment::class)
            ->where('auditable_id', $assignment->id)
            ->where('action', 'updated')
            ->where('user_id', $esd->id)
            ->exists());
    }

    public function test_fo_admin_cannot_modify_other_fo_assignments(): void
    {
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $this->leyte->id]);
        $assignment = ExamAssignment::factory()->create([
            'examination_id' => $this->exam->id,
            'member_id' => Member::factory()->create(['field_office_id' => $this->samar->id])->id,
            'field_office_id' => $this->samar->id,
        ]);

        $this->actingAs($admin)
            ->put("/assignments/{$assignment->id}", [
                'role' => ExamRole::Proctor->value,
                'attended' => true,
            ])
            ->assertForbidden();

        $this->actingAs($admin)->delete("/assignments/{$assignment->id}")->assertForbidden();
    }

    /** A second examination on the same day, run by another office. */
    private function otherExamSameDay(Member $member, array $assignment = []): Examination
    {
        $other = Examination::factory()->create(['title' => 'Samar CSE', 'exam_date' => $this->exam->exam_date]);
        ExamAssignment::factory()->create([
            'examination_id' => $other->id,
            'member_id' => $member->id,
            'examination_school_id' => ExaminationSchool::factory()->create([
                'examination_id' => $other->id,
                'school_id' => School::factory()->forFieldOffice($this->samar->id)->create(['name' => 'Samar State U'])->id,
            ])->id,
        ] + $assignment);

        return $other;
    }

    public function test_a_member_cannot_be_assigned_twice_on_the_same_day(): void
    {
        $esd = User::factory()->create(['role' => UserRole::EsdAdmin]);
        $member = Member::factory()->create();
        $this->otherExamSameDay($member);

        $response = $this->actingAs($esd)->post("/examinations/{$this->exam->id}/assignments", [
            'member_id' => $member->id,
            'role' => ExamRole::Proctor->value,
        ])->assertSessionHasErrors('member_id');

        // Names where they already are, so the assigner knows who to talk to.
        $this->assertStringContainsString('Samar CSE', session('errors')->first('member_id'));
        $this->assertStringContainsString('Samar State U', session('errors')->first('member_id'));
        $this->assertSame(0, ExamAssignment::where('examination_id', $this->exam->id)->count());
    }

    public function test_an_assignment_that_no_longer_holds_the_member_does_not_block_that_day(): void
    {
        $esd = User::factory()->create(['role' => UserRole::EsdAdmin]);
        $declined = Member::factory()->create();
        $absent = Member::factory()->create();
        $this->otherExamSameDay($declined, ['status' => AssignmentStatus::Declined]);
        $this->otherExamSameDay($absent, ['marked_absent_at' => now()]);

        foreach ([$declined, $absent] as $member) {
            $this->actingAs($esd)->post("/examinations/{$this->exam->id}/assignments", [
                'member_id' => $member->id,
                'role' => ExamRole::Proctor->value,
            ])->assertSessionHasNoErrors();
        }
    }

    public function test_an_assignment_on_another_day_does_not_block(): void
    {
        $esd = User::factory()->create(['role' => UserRole::EsdAdmin]);
        $member = Member::factory()->create();
        $other = Examination::factory()->create(['exam_date' => $this->exam->exam_date->copy()->addDay()]);
        ExamAssignment::factory()->create(['examination_id' => $other->id, 'member_id' => $member->id]);

        $this->actingAs($esd)->post("/examinations/{$this->exam->id}/assignments", [
            'member_id' => $member->id,
            'role' => ExamRole::Proctor->value,
        ])->assertSessionHasNoErrors();
    }

    public function test_bulk_assign_skips_members_already_held_that_day_and_says_where(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $free = Member::factory()->create();
        $busy = Member::factory()->create();
        $this->otherExamSameDay($busy);

        $this->actingAs($admin)->post("/examinations/{$this->exam->id}/assignments/bulk", [
            'member_ids' => [$free->id, $busy->id],
            'role' => ExamRole::Proctor->value,
        ])->assertRedirect();

        $this->assertDatabaseHas('exam_assignments', ['examination_id' => $this->exam->id, 'member_id' => $free->id]);
        $this->assertDatabaseMissing('exam_assignments', ['examination_id' => $this->exam->id, 'member_id' => $busy->id]);
        $this->assertStringContainsString('already assigned that day to Samar CSE', session('success'));
    }

    public function test_bulk_assign_deploys_multiple_members_and_skips_already_assigned(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $a = Member::factory()->create();
        $b = Member::factory()->create();
        $alreadyAssigned = Member::factory()->create();
        ExamAssignment::factory()->create(['examination_id' => $this->exam->id, 'member_id' => $alreadyAssigned->id]);

        $this->actingAs($admin)
            ->post("/examinations/{$this->exam->id}/assignments/bulk", [
                'member_ids' => [$a->id, $b->id, $alreadyAssigned->id],
                'role' => ExamRole::Proctor->value,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(3, ExamAssignment::where('examination_id', $this->exam->id)->count());
        $this->assertDatabaseHas('exam_assignments', ['examination_id' => $this->exam->id, 'member_id' => $a->id]);
        $this->assertDatabaseHas('exam_assignments', ['examination_id' => $this->exam->id, 'member_id' => $b->id]);
    }

    /**
     * Batch deployment queues its confirmations rather than sending one SMTP
     * round-trip per member inside the request. Only members who got a venue
     * need confirming, so a bulk assign without one queues nothing.
     */
    public function test_bulk_assign_queues_a_confirmation_per_member_given_a_venue(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $venue = $this->venueIn($this->leyte);
        $a = Member::factory()->create(['field_office_id' => $this->leyte->id]);
        $b = Member::factory()->create(['field_office_id' => $this->leyte->id]);

        $this->actingAs($admin)
            ->post("/examinations/{$this->exam->id}/assignments/bulk", [
                'member_ids' => [$a->id, $b->id],
                'role' => ExamRole::Proctor->value,
                'examination_school_id' => $venue->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Queue::assertPushed(SendAssignmentConfirmation::class, 2);
    }

    public function test_bulk_assign_without_a_venue_queues_nothing(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);

        $this->actingAs($admin)
            ->post("/examinations/{$this->exam->id}/assignments/bulk", [
                'member_ids' => [Member::factory()->create()->id],
                'role' => ExamRole::Proctor->value,
            ])
            ->assertRedirect();

        Queue::assertNothingPushed();
    }

    /**
     * Single sends stay synchronous so the caller can still report a bounce
     * inline — see AssignmentConfirmationController's `status === 'failed'`
     * branch, which a queued send could never reach.
     */
    public function test_single_assignment_sends_its_confirmation_synchronously(): void
    {
        Queue::fake();

        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $venue = $this->venueIn($this->leyte);

        $this->actingAs($admin)
            ->post("/examinations/{$this->exam->id}/assignments", [
                'member_id' => Member::factory()->create(['field_office_id' => $this->leyte->id])->id,
                'role' => ExamRole::Proctor->value,
                'examination_school_id' => $venue->id,
            ])
            ->assertRedirect();

        Queue::assertNotPushed(SendAssignmentConfirmation::class);
    }

    public function test_bulk_confirm_only_confirms_pending_assignments(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $pending = ExamAssignment::factory()->create(['examination_id' => $this->exam->id, 'status' => 'pending']);
        $declined = ExamAssignment::factory()->create(['examination_id' => $this->exam->id, 'status' => 'declined']);

        $this->actingAs($admin)
            ->post('/assignments/bulk-confirm', ['assignment_ids' => [$pending->id, $declined->id]])
            ->assertRedirect();

        $this->assertSame('confirmed', $pending->fresh()->status->value);
        $this->assertSame('declined', $declined->fresh()->status->value);
    }

    public function test_assign_room_updates_only_the_room_link(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $venue = ExaminationSchool::factory()->create(['examination_id' => $this->exam->id]);
        $room = ExamRoom::factory()->create(['examination_school_id' => $venue->id]);
        $assignment = ExamAssignment::factory()->create([
            'examination_id' => $this->exam->id,
            'examination_school_id' => $venue->id,
            'role' => ExamRole::Proctor->value,
            // Room assignment requires the member to have already confirmed.
            'status' => AssignmentStatus::Confirmed->value,
        ]);

        $this->actingAs($admin)
            ->patch("/assignments/{$assignment->id}/room", ['exam_room_id' => $room->id])
            ->assertRedirect();

        $this->assertSame($room->id, $assignment->fresh()->exam_room_id);

        $this->actingAs($admin)
            ->patch("/assignments/{$assignment->id}/room", ['exam_room_id' => null])
            ->assertRedirect();

        $this->assertNull($assignment->fresh()->exam_room_id);
    }
}
