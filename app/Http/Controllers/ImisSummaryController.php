<?php

namespace App\Http\Controllers;

use App\Enums\AssignmentStatus;
use App\Enums\CertificateStatus;
use App\Enums\MemberStatus;
use App\Models\Certificate;
use App\Models\ExamAssignment;
use App\Models\Examination;
use App\Models\Member;
use App\Models\TestingCenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PROCTAD's summary for the IMIS Executive Dashboard: totals only, in the
 * IMIS summary feed format (version 1, ../new-imis docs/executive-feed.md,
 * where PROCTAD is the model implementation for the other systems). IMIS
 * calls it every 30 minutes with the key generated in IMIS as a bearer
 * token (IMIS_FEED_KEY). The figures are starters until management agrees
 * which ones to track.
 */
class ImisSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) config('services.imis.feed_key');
        abort_if($key === '', 404);
        abort_unless(hash_equals($key, (string) $request->bearerToken()), 401);

        $upcoming = Examination::query()->whereDate('exam_date', '>=', today());
        $upcomingIds = (clone $upcoming)->pluck('id');
        $nextExam = (clone $upcoming)->orderBy('exam_date')->first();

        $assignments = ExamAssignment::query()->whereIn('examination_id', $upcomingIds);
        $totalAssignments = (clone $assignments)->count();
        $confirmedAssignments = (clone $assignments)->where('status', AssignmentStatus::Confirmed)->count();

        return response()->json([
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'metrics' => [
                [
                    'key' => 'examinations.upcoming',
                    'label' => 'Upcoming examinations',
                    'value' => $upcomingIds->count(),
                    'unit' => 'count',
                    'note' => $nextExam ? 'Next: '.$nextExam->title.', '.$nextExam->exam_date->toFormattedDateString() : null,
                ],
                [
                    'key' => 'assignments.confirmed_rate',
                    'label' => 'Share of assignments confirmed for upcoming examinations',
                    'value' => $totalAssignments > 0 ? round($confirmedAssignments / $totalAssignments * 100, 1) : null,
                    'unit' => 'percent',
                    'breakdown' => $this->byAssignmentStatus(clone $assignments),
                ],
                [
                    'key' => 'members.active',
                    'label' => 'Active test administrators',
                    'value' => Member::query()->where('status', MemberStatus::Active)->count(),
                    'unit' => 'count',
                    'breakdown' => $this->activeByTestingCenter(),
                ],
                [
                    'key' => 'certificates.pending',
                    'label' => 'Certificates awaiting approval',
                    'value' => Certificate::query()->where('status', CertificateStatus::Pending)->count(),
                    'unit' => 'count',
                ],
            ],
        ]);
    }

    /**
     * @param  Builder<ExamAssignment>  $query
     * @return list<array{label: string, value: int}>
     */
    private function byAssignmentStatus($query): array
    {
        // `toBase()`: a plain query, not Eloquent-cast, so pluck's keys are
        // the raw column values IMIS can safely count by.
        $totals = $query->toBase()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return array_map(fn (AssignmentStatus $status) => [
            'label' => $status->label(),
            'value' => (int) ($totals[$status->value] ?? 0),
        ], AssignmentStatus::cases());
    }

    /**
     * Most test administrators have no field office, but do have a testing
     * center (their jurisdiction); the handful region-wide members fall under
     * "No testing center".
     *
     * @return list<array{label: string, value: int}>
     */
    private function activeByTestingCenter(): array
    {
        $activeMembers = fn () => DB::table('members')->where('status', MemberStatus::Active->value)->whereNull('deleted_at');

        $totals = $activeMembers()
            ->selectRaw('testing_center_id, COUNT(*) as total')
            ->groupBy('testing_center_id')
            ->pluck('total', 'testing_center_id');

        $breakdown = TestingCenter::query()->orderBy('name')->get(['id', 'name'])
            ->map(fn (TestingCenter $center) => [
                'label' => $center->name,
                'value' => (int) ($totals[$center->id] ?? 0),
            ])->all();

        $noCenter = (int) $activeMembers()->whereNull('testing_center_id')->count();

        if ($noCenter > 0) {
            $breakdown[] = ['label' => 'No testing center', 'value' => $noCenter];
        }

        return $breakdown;
    }
}
