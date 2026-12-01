<?php

namespace Tests\Feature;

use App\Enums\AssignmentStatus;
use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Enums\MemberStatus;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\Examination;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\TestingCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ImisSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_feed_is_off_without_a_key_and_refuses_a_wrong_one(): void
    {
        config(['services.imis.feed_key' => null]);
        $this->getJson('/api/imis/summary')->assertNotFound();

        config(['services.imis.feed_key' => 'secret']);
        $this->getJson('/api/imis/summary', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
    }

    public function test_the_feed_reports_totals_in_the_imis_format(): void
    {
        Carbon::setTestNow('2026-10-08 09:00:00');
        config(['services.imis.feed_key' => 'secret']);

        $tacloban = TestingCenter::factory()->create(['name' => 'Tacloban City']);
        $ormoc = TestingCenter::factory()->create(['name' => 'Ormoc City']);

        $memberA = Member::factory()->create(['status' => MemberStatus::Active, 'testing_center_id' => $tacloban->id]);
        $memberB = Member::factory()->create(['status' => MemberStatus::Active, 'testing_center_id' => $tacloban->id]);
        $memberC = Member::factory()->create(['status' => MemberStatus::Active, 'testing_center_id' => $ormoc->id]);
        Member::factory()->regional()->create(['status' => MemberStatus::Active]);
        Member::factory()->create(['status' => MemberStatus::Inactive, 'testing_center_id' => $tacloban->id]);

        $exam = Examination::factory()->create(['title' => 'October 2026 CSE-PPT', 'exam_date' => '2026-10-20']);
        Examination::factory()->create(['exam_date' => '2026-09-01']);

        $confirmed = ExamAssignment::factory()->create(['examination_id' => $exam->id, 'member_id' => $memberA->id, 'status' => AssignmentStatus::Confirmed]);
        ExamAssignment::factory()->create(['examination_id' => $exam->id, 'member_id' => $memberB->id, 'status' => AssignmentStatus::Confirmed]);
        ExamAssignment::factory()->create(['examination_id' => $exam->id, 'member_id' => $memberC->id, 'status' => AssignmentStatus::Pending]);

        Certificate::create([
            'type' => CertificateType::Appreciation,
            'member_id' => $confirmed->member_id,
            'field_office_id' => FieldOffice::factory()->create()->id,
            'certifiable_type' => ExamAssignment::class,
            'certifiable_id' => $confirmed->id,
            'status' => CertificateStatus::Pending,
        ]);

        $response = $this->getJson('/api/imis/summary', ['Authorization' => 'Bearer secret'])
            ->assertOk()
            ->assertJsonPath('version', 1);

        $metrics = collect($response->json('metrics'))->keyBy('key');

        $this->assertSame(1, $metrics['examinations.upcoming']['value']);
        $this->assertStringContainsString('October 2026 CSE-PPT', $metrics['examinations.upcoming']['note']);
        $this->assertEqualsWithDelta(66.7, $metrics['assignments.confirmed_rate']['value'], 0.1);
        $this->assertSame(
            ['Pending Confirmation' => 1, 'Confirmed' => 2, 'Declined' => 0, 'Cancelled' => 0, 'Expired' => 0],
            collect($metrics['assignments.confirmed_rate']['breakdown'])->pluck('value', 'label')->all(),
        );
        $this->assertSame(4, $metrics['members.active']['value']);
        $this->assertSame(
            ['Ormoc City' => 1, 'Tacloban City' => 2, 'No testing center' => 1],
            collect($metrics['members.active']['breakdown'])->pluck('value', 'label')->all(),
        );
        $this->assertSame(1, $metrics['certificates.pending']['value']);
    }
}
