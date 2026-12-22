<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['field_office_id', 'testing_center_id', 'name', 'position', 'signature_path', 'active', 'imis_user_id'])]
class Signatory extends Model
{
    use Auditable;

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function fieldOffice(): BelongsTo
    {
        return $this->belongsTo(FieldOffice::class);
    }

    /**
     * The signatory in effect: the testing center's own, else the field
     * office's, else the region-wide default.
     */
    public static function currentFor(?int $fieldOfficeId, ?int $testingCenterId = null): ?self
    {
        $latest = fn () => self::where('active', true)->latest('id');

        return ($testingCenterId !== null ? $latest()->where('testing_center_id', $testingCenterId)->first() : null)
            ?? ($fieldOfficeId !== null ? $latest()->whereNull('testing_center_id')->where('field_office_id', $fieldOfficeId)->first() : null)
            ?? $latest()->whereNull('testing_center_id')->whereNull('field_office_id')->first();
    }

    public function testingCenter(): BelongsTo
    {
        return $this->belongsTo(TestingCenter::class);
    }
}
