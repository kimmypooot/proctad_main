<?php

namespace Tests\Feature;

use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Enums\TrainingType;
use App\Enums\UserRole;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\Training;
use App\Models\TrainingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettleLegacyBacklogTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->director = User::factory()->create(['role' => UserRole::DirectorIv, 'email' => 'director@example.test']);
    }

    private function pending(): Certificate
    {
        $assignment = ExamAssignment::factory()->create();

        return Certificate::create([
            'type' => CertificateType::Appearance,
            'member_id' => $assignment->member_id,
            'field_office_id' => $assignment->field_office_id,
            'certifiable_type' => ExamAssignment::class,
            'certifiable_id' => $assignment->id,
            'status' => CertificateStatus::Pending,
        ]);
    }

    public function test_releases_pending_certificates_into_accounts_without_emailing_anyone(): void
    {
        $certificates = collect([$this->pending(), $this->pending()]);

        $this->artisan('proctad:settle-legacy-backlog', ['--by' => 'director@example.test'])->assertSuccessful();

        foreach ($certificates as $certificate) {
            $certificate->refresh();
            $this->assertSame(CertificateStatus::Released, $certificate->status);
            $this->assertNotNull($certificate->certificate_no);
            $this->assertSame($this->director->id, $certificate->approved_by);
            $this->assertNull($certificate->pdf_path);
        }

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public function test_closes_past_trainings_and_issues_owed_completion_certificates_quietly(): void
    {
        $past = Training::factory()->create(['type' => TrainingType::Tea, 'training_date' => now()->subMonth(), 'completed_at' => null]);
        $upcoming = Training::factory()->create(['training_date' => now()->addWeek(), 'completed_at' => null]);
        $attended = TrainingAssignment::factory()->create(['training_id' => $past->id, 'attendance_confirmed_at' => now()->subMonth()]);

        $this->artisan('proctad:settle-legacy-backlog', ['--by' => 'director@example.test'])->assertSuccessful();

        $this->assertTrue($past->fresh()->completed_at->isSameDay($past->training_date));
        $this->assertNull($upcoming->fresh()->completed_at);
        $completion = Certificate::where('type', CertificateType::Completion)->where('certifiable_id', $attended->id)->first();
        $this->assertSame(CertificateStatus::Released, $completion?->status);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $certificate = $this->pending();
        $training = Training::factory()->create(['training_date' => now()->subMonth(), 'completed_at' => null]);

        $this->artisan('proctad:settle-legacy-backlog', ['--by' => 'director@example.test', '--dry-run' => true])->assertSuccessful();

        $this->assertSame(CertificateStatus::Pending, $certificate->fresh()->status);
        $this->assertNull($training->fresh()->completed_at);
    }

    public function test_refuses_without_an_active_staff_approver(): void
    {
        User::factory()->create(['role' => UserRole::Member, 'email' => 'member@example.test']);

        $this->artisan('proctad:settle-legacy-backlog')->assertFailed();
        $this->artisan('proctad:settle-legacy-backlog', ['--by' => 'member@example.test'])->assertFailed();
    }
}
