<?php

namespace Tests\Feature;

use App\Enums\CertificateType;
use App\Enums\EligibilityRequirement;
use App\Enums\TrainingType;
use App\Enums\UserRole;
use App\Mail\TemplatedMail;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\Signatory;
use App\Models\TestingCenter;
use App\Models\Training;
use App\Models\TrainingAssignment;
use App\Models\User;
use App\Services\CertificateService;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SpecGapsTest extends TestCase
{
    use RefreshDatabase;

    private function teaAssignment(array $training = []): TrainingAssignment
    {
        return TrainingAssignment::factory()->create([
            'training_id' => Training::factory()->create(['type' => TrainingType::Tea, ...$training])->id,
        ]);
    }

    private function complied(TrainingAssignment $assignment): bool
    {
        return (bool) $assignment->member->requirements()
            ->where('requirement', EligibilityRequirement::ProctadTraining)->value('complied');
    }

    public function test_tea_attendance_ticks_eligibility_and_undoing_it_unticks(): void
    {
        $assignment = $this->teaAssignment();
        $this->assertFalse($this->complied($assignment));

        $assignment->update(['attendance_confirmed_at' => now()]);
        $this->assertTrue($this->complied($assignment));

        $assignment->update(['attendance_confirmed_at' => null]);
        $this->assertFalse($this->complied($assignment));
    }

    public function test_a_training_signatory_signs_its_certificates(): void
    {
        Mail::fake();
        Signatory::create(['name' => 'Office Default', 'position' => 'Director', 'active' => true]);
        $chosen = Signatory::create(['name' => 'Session Signatory', 'position' => 'Director', 'active' => true]);
        $assignment = $this->teaAssignment(['signatory_id' => $chosen->id]);
        // The default is the newer record, so only the choice can select this one.
        Signatory::create(['name' => 'Newer Default', 'position' => 'Director', 'active' => true]);

        $certificate = app(CertificateService::class)->generatePending(
            CertificateType::Completion, $assignment, User::factory()->create(['role' => UserRole::SuperAdmin]),
        );

        $this->assertSame('Session Signatory', $certificate->signatory_name);
    }

    public function test_statistics_download_as_pdf(): void
    {
        ExamAssignment::factory()->create(['attendance_confirmed_at' => now()]);

        $response = $this->actingAs(User::factory()->create(['role' => UserRole::EsdAdmin]))
            ->get('/reports/export/statistics')
            ->assertOk();

        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_backfill_queues_missing_appearance_certificates_quietly_and_only_once(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $attended = ExamAssignment::factory()->create(['attendance_confirmed_at' => now()]);
        ExamAssignment::factory()->create();

        $this->artisan('proctad:backfill-attendance', ['--by' => $admin->email, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Certificate::count());

        $this->artisan('proctad:backfill-attendance', ['--by' => $admin->email])->assertSuccessful();
        $this->artisan('proctad:backfill-attendance', ['--by' => $admin->email])->assertSuccessful();

        $certificate = Certificate::sole();
        $this->assertSame($attended->id, $certificate->certifiable_id);
        $this->assertSame(CertificateType::Appearance, $certificate->type);
        Notification::assertNothingSent();
    }

    public function test_editing_training_attendance_issues_and_withdraws_certificates(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $assignment = $this->teaAssignment();

        $this->actingAs($admin)->put("/training-assignments/{$assignment->id}", ['attended' => true]);
        $this->assertEqualsCanonicalizing(
            ['appearance', 'completion'],
            Certificate::all()->map(fn (Certificate $c) => $c->type->value)->all(),
        );

        // The released Completion stays; the unapproved Appearance is taken back.
        $this->actingAs($admin)->put("/training-assignments/{$assignment->id}", ['attended' => false]);
        $this->assertSame(CertificateType::Completion, Certificate::sole()->type);
    }

    public function test_the_proctad_id_is_emailed_as_a_pdf(): void
    {
        Mail::fake();
        $this->seed(EmailTemplateSeeder::class);
        $member = Member::factory()->create();

        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]))
            ->post("/members/{$member->id}/id-card/email")
            ->assertSessionHas('success');

        Mail::assertSent(TemplatedMail::class, fn (TemplatedMail $mail) => $mail->hasTo($member->email)
            && count($mail->attachments()) === 1);
    }

    public function test_a_testing_center_signatory_wins_only_at_its_center(): void
    {
        $center = TestingCenter::factory()->create();
        $default = Signatory::create(['name' => 'Region', 'position' => 'Director', 'active' => true]);
        $local = Signatory::create(['name' => 'Center', 'position' => 'Director', 'active' => true, 'testing_center_id' => $center->id]);

        $this->assertSame($local->id, Signatory::currentFor(null, $center->id)->id);
        $this->assertSame($default->id, Signatory::currentFor(null)->id);
    }

    public function test_member_list_and_details_show_service(): void
    {
        $assignment = ExamAssignment::factory()->create(['attendance_confirmed_at' => now()]);
        $admin = User::factory()->create(['role' => UserRole::EsdAdmin]);
        $year = (string) $assignment->examination->exam_date->year;

        $this->actingAs($admin)->get('/members')->assertInertia(fn ($page) => $page
            ->where('members.data.0.times_served', 1));
        $this->actingAs($admin)->getJson("/members/{$assignment->member_id}/details")
            ->assertJsonPath('member.periods_of_service', $year);
    }

    public function test_approvers_see_service_details_and_office_changes_are_audited(): void
    {
        Mail::fake();
        $office = FieldOffice::factory()->create();
        $assignment = ExamAssignment::factory()->create(['attendance_confirmed_at' => now(), 'field_office_id' => $office->id]);
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        app(CertificateService::class)->generatePending(CertificateType::Appearance, $assignment, $admin);

        $this->actingAs($admin)->get('/approvals')->assertInertia(fn ($page) => $page
            ->where('pending.data.0.service', fn (string $line) => str_contains($line, 'Attendance confirmed')));
        $this->actingAs($admin)->getJson("/members/{$assignment->member_id}/details")
            ->assertJsonPath('serviceHistory.0.field_office', $office->name);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => FieldOffice::class, 'auditable_id' => $office->id]);
    }

    public function test_attendance_sheet_lists_the_assigned_and_lists_export_as_pdf(): void
    {
        $assignment = ExamAssignment::factory()->create();
        $admin = User::factory()->create(['role' => UserRole::EsdAdmin]);

        $this->actingAs($admin)->get("/examinations/{$assignment->examination_id}/attendance-sheet")
            ->assertOk()
            ->assertSee($assignment->member->proctad_id);

        foreach (['members', 'service-records', 'training-attendance'] as $list) {
            $response = $this->actingAs($admin)->get("/reports/export/{$list}?format=pdf")->assertOk();
            $this->assertStringStartsWith('%PDF', $response->getContent());
        }
    }
}
