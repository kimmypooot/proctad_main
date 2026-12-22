<?php

namespace Tests\Feature;

use App\Enums\CertificateType;
use App\Enums\EligibilityRequirement;
use App\Enums\TrainingType;
use App\Enums\UserRole;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\Signatory;
use App\Models\Training;
use App\Models\TrainingAssignment;
use App\Models\User;
use App\Services\CertificateService;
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
}
