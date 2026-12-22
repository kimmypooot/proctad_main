<?php

namespace App\Models;

use App\Enums\EligibilityRequirement;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\ScopedByTestingCenter;
use Database\Factories\TrainingAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'training_id', 'member_id', 'field_office_id', 'testing_center_id',
    'attendance_confirmed_at', 'attendance_confirmed_by',
])]
class TrainingAssignment extends Model
{
    /** @use HasFactory<TrainingAssignmentFactory> */
    use Auditable, HasFactory, ScopedByTestingCenter;

    /** Remark on a tick this model made, so it only ever takes back its own. */
    private const AUTO_REMARK = 'Ticked automatically from TEA attendance';

    protected static function booted(): void
    {
        static::saved(function (TrainingAssignment $assignment) {
            if ($assignment->wasChanged('attendance_confirmed_at')
                || ($assignment->wasRecentlyCreated && $assignment->attendance_confirmed_at)) {
                $assignment->syncEligibility();
            }
        });
    }

    /** "Completion of PROCTAD training" (spec 3.2): attending a TEA complies it. */
    public function syncEligibility(): void
    {
        if (! $this->training?->type->issuesCompletionCertificate() || ! $this->member) {
            return;
        }

        $record = $this->member->requirements()
            ->firstOrCreate(['requirement' => EligibilityRequirement::ProctadTraining]);

        if ($this->attendance_confirmed_at) {
            if (! $record->complied) {
                $record->update(['complied' => true, 'remarks' => self::AUTO_REMARK]);
            }

            return;
        }

        $attendedAnother = static::where('member_id', $this->member_id)
            ->whereKeyNot($this->getKey())
            ->whereNotNull('attendance_confirmed_at')
            ->with('training')
            ->get()
            ->contains(fn (TrainingAssignment $other) => $other->training?->type->issuesCompletionCertificate());

        if ($record->remarks === self::AUTO_REMARK && ! $attendedAnother) {
            $record->update(['complied' => false, 'remarks' => null]);
        }
    }

    protected function casts(): array
    {
        return [
            'attendance_confirmed_at' => 'datetime',
        ];
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(Training::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function fieldOffice(): BelongsTo
    {
        return $this->belongsTo(FieldOffice::class);
    }
}
