<?php

namespace App\Models;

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
