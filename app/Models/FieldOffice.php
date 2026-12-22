<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Database\Factories\FieldOfficeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'code', 'address', 'is_active', 'is_regional'])]
class FieldOffice extends Model
{
    /** @use HasFactory<FieldOfficeFactory> */
    use Auditable, HasFactory;

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_regional' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    public function testingCenters(): BelongsToMany
    {
        return $this->belongsToMany(TestingCenter::class)->withTimestamps();
    }
}
