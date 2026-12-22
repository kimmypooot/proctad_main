<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\Examination;
use App\Models\ExaminationSchool;
use App\Models\ExamRoom;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ScannerTest extends TestCase
{
    use RefreshDatabase;

    public function test_accepts_raw_id_and_full_verify_url(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $esd = User::factory()->create(['role' => UserRole::EsdAdmin]);

        foreach ([$member->proctad_id, url("/verify/{$member->proctad_id}")] as $code) {
            $this->actingAs($esd)
                ->get('/scanner?code='.urlencode($code))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Scanner/Index')
                    ->where('result.proctad_id', $member->proctad_id));
        }
    }

    public function test_fo_admin_cannot_look_up_members_of_other_field_offices(): void
    {
        $leyte = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $samar = FieldOffice::create(['name' => 'Samar Field Office', 'code' => 'SAM']);
        $member = Member::factory()->create(['field_office_id' => $samar->id]);
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $leyte->id]);

        $this->actingAs($admin)
            ->get("/scanner?code={$member->proctad_id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                // Withheld as before; the scan now says the record is outside
                // this office rather than claiming it does not exist.
                ->where('result', null)
                ->where('outOfReach', true)
                ->where('notFound', false));
    }

    public function test_scan_with_examination_confirms_attendance_once(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $exam = Examination::factory()->create();
        $assignment = ExamAssignment::factory()->create([
            'examination_id' => $exam->id,
            'member_id' => $member->id,
            'field_office_id' => $office->id,
            'role' => 'proctor', // a non-coverage role: no venue selection required to confirm
        ]);
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $office->id]);

        $this->actingAs($admin)
            ->get("/scanner?code={$member->proctad_id}&examination_id={$exam->id}")
            ->assertInertia(fn (Assert $page) => $page->where('attendance.outcome', 'confirmed'));

        $assignment->refresh();
        $this->assertNotNull($assignment->attendance_confirmed_at);
        $this->assertSame($admin->id, $assignment->attendance_confirmed_by);

        $this->actingAs($admin)
            ->get("/scanner?code={$member->proctad_id}&examination_id={$exam->id}")
            ->assertInertia(fn (Assert $page) => $page->where('attendance.outcome', 'already_confirmed'));

        $this->assertExamCertificatesPending($assignment);
    }

    public function test_scan_confirmation_reports_venue_and_room(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $exam = Examination::factory()->create();
        $school = School::factory()->create(['name' => 'Leyte National High School']);
        $venue = ExaminationSchool::factory()->create([
            'examination_id' => $exam->id,
            'school_id' => $school->id,
        ]);
        $room = ExamRoom::factory()->create([
            'examination_school_id' => $venue->id,
            'room_number' => 'Room-07',
            'designation' => 'Professional',
        ]);
        ExamAssignment::factory()->create([
            'examination_id' => $exam->id,
            'member_id' => $member->id,
            'field_office_id' => $office->id,
            'examination_school_id' => $venue->id,
            'exam_room_id' => $room->id,
            'role' => 'proctor',
        ]);
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $office->id]);

        $this->actingAs($admin)
            ->get("/scanner?code={$member->proctad_id}&examination_id={$exam->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('attendance.outcome', 'confirmed')
                ->where('attendance.venue', 'Leyte National High School')
                ->where('attendance.room', 'Room-07')
                ->where('attendance.designation', 'Professional')
                ->where('result.venue', 'Leyte National High School')
                ->where('result.room', 'Room-07')
                ->where('result.designation', 'Professional')
                ->where('attendanceSummary.recent.0.venue', 'Leyte National High School')
                ->where('attendanceSummary.recent.0.room', 'Room-07')
                ->where('attendanceSummary.recent.0.designation', 'Professional'));
    }

    /**
     * A Proctor staffs one venue. Scanning them at a different one used to
     * confirm anyway — recording attendance and queueing a certificate from a
     * gate they were never deployed to.
     */
    public function test_scan_at_a_venue_other_than_the_assigned_one_records_nothing(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $exam = Examination::factory()->create();
        $school = School::factory()->create(['name' => 'Leyte National High School']);
        $assignedVenue = ExaminationSchool::factory()->create([
            'examination_id' => $exam->id,
            'school_id' => $school->id,
        ]);
        $otherVenue = ExaminationSchool::factory()->create(['examination_id' => $exam->id]);
        $assignment = ExamAssignment::factory()->create([
            'examination_id' => $exam->id,
            'member_id' => $member->id,
            'field_office_id' => $office->id,
            'examination_school_id' => $assignedVenue->id,
            'role' => 'proctor',
        ]);
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $office->id]);

        $this->actingAs($admin)
            ->get("/scanner?code={$member->proctad_id}&examination_id={$exam->id}&examination_school_id={$otherVenue->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('attendance.outcome', 'wrong_venue')
                // Names where they SHOULD be, so the operator can redirect them.
                ->where('attendance.venue', 'Leyte National High School'));

        $this->assertNull($assignment->fresh()->attendance_confirmed_at);
    }

    /** An assignment with no venue yet has no "right" venue to be wrong about. */
    public function test_scan_still_confirms_when_the_assignment_has_no_venue_yet(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $exam = Examination::factory()->create();
        $venue = ExaminationSchool::factory()->create(['examination_id' => $exam->id]);
        ExamAssignment::factory()->create([
            'examination_id' => $exam->id,
            'member_id' => $member->id,
            'field_office_id' => $office->id,
            'examination_school_id' => null,
            'role' => 'proctor',
        ]);
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $office->id]);

        $this->actingAs($admin)
            ->get("/scanner?code={$member->proctad_id}&examination_id={$exam->id}&examination_school_id={$venue->id}")
            ->assertInertia(fn (Assert $page) => $page->where('attendance.outcome', 'confirmed'));
    }

    public function test_scan_reports_not_assigned_when_member_has_no_assignment(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $member = Member::factory()->create(['field_office_id' => $office->id]);
        $exam = Examination::factory()->create();
        $admin = User::factory()->create(['role' => UserRole::FoAdmin, 'field_office_id' => $office->id]);

        $this->actingAs($admin)
            ->get("/scanner?code={$member->proctad_id}&examination_id={$exam->id}")
            ->assertInertia(fn (Assert $page) => $page->where('attendance.outcome', 'not_assigned'));
    }

    public function test_scanner_is_limited_to_scanning_roles(): void
    {
        // Field Directors run their Field Office's operations, so they scan too.
        // Management is region-wide oversight and Members are not staff at all.
        foreach ([UserRole::Member, UserRole::DirectorIv, UserRole::DirectorIii] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))
                ->get('/scanner')
                ->assertForbidden();
        }

        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);

        $this->actingAs(User::factory()->create([
            'role' => UserRole::FieldDirector,
            'field_office_id' => $office->id,
        ]))->get('/scanner')->assertOk();
    }

    /**
     * "Awaiting" is not-yet-scanned. Real absence is a separate, deliberate
     * judgement (marked_absent_at) — see AlternateActivator.
     */
    public function test_attendance_summary_reflects_present_and_awaiting_counts(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $exam = Examination::factory()->create();
        $present = ExamAssignment::factory()->create([
            'examination_id' => $exam->id,
            'field_office_id' => $office->id,
            'attendance_confirmed_at' => now(),
        ]);
        $absent = ExamAssignment::factory()->create([
            'examination_id' => $exam->id,
            'field_office_id' => $office->id,
        ]);
        $admin = User::factory()->create(['role' => UserRole::EsdAdmin]);

        $this->actingAs($admin)
            ->get("/scanner?examination_id={$exam->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('attendanceSummary.total', 2)
                ->where('attendanceSummary.present', 1)
                ->where('attendanceSummary.awaiting', 1)
                ->where('attendanceSummary.recent.0.id', "member:{$present->id}")
                ->where('attendanceSummary.roster.0.code', $absent->member->proctad_id));
    }

    public function test_bulk_mark_attendance_marks_only_unconfirmed_members(): void
    {
        $office = FieldOffice::create(['name' => 'Leyte Field Office', 'code' => 'LEY']);
        $exam = Examination::factory()->create();
        $a = ExamAssignment::factory()->create(['examination_id' => $exam->id, 'field_office_id' => $office->id]);
        $b = ExamAssignment::factory()->create(['examination_id' => $exam->id, 'field_office_id' => $office->id]);
        $admin = User::factory()->create(['role' => UserRole::EsdAdmin]);

        $this->actingAs($admin)
            ->post('/scanner/mark-attendance', [
                'type' => 'exam',
                'examination_id' => $exam->id,
                'member_ids' => [$a->member_id, $b->member_id],
            ])
            ->assertRedirect();

        $this->assertNotNull($a->fresh()->attendance_confirmed_at);
        $this->assertNotNull($b->fresh()->attendance_confirmed_at);
        $this->assertExamCertificatesPending($a);
        $this->assertExamCertificatesPending($b);
    }

    private function assertExamCertificatesPending(ExamAssignment $assignment): void
    {
        $this->assertEqualsCanonicalizing(
            ['appearance:pending', 'appreciation:pending'],
            Certificate::whereMorphedTo('certifiable', $assignment)->get()
                ->map(fn (Certificate $c) => "{$c->type->value}:{$c->status->value}")->all(),
        );
    }
}
