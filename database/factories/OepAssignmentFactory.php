<?php

namespace Database\Factories;

use App\Models\ExaminationSchool;
use App\Models\OepAssignment;
use App\Models\OtherExaminationPersonnel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OepAssignment>
 */
class OepAssignmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'other_examination_personnel_id' => OtherExaminationPersonnel::factory(),
            'examination_school_id' => ExaminationSchool::factory(),
            'status' => 'confirmed',
        ];
    }
}
