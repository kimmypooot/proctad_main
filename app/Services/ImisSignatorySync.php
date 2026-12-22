<?php

namespace App\Services;

use App\Models\FieldOffice;
use App\Models\Signatory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * IMIS says who signs: each field office's head, and the Regional Director
 * region-wide. PROCTAD keeps only what is its own, the uploaded e-signature
 * and any testing center a signatory is assigned to. Entries are deactivated,
 * never deleted.
 */
class ImisSignatorySync
{
    public function __construct(private readonly ImisDirectory $directory) {}

    /**
     * @return list<string>|null what changed; null when IMIS cannot be read or lists nobody
     */
    public function run(bool $dryRun = false): ?array
    {
        $heads = $this->directory->signatories();

        // An empty answer is far more likely a fault than a region with no heads.
        if ($heads === null || $heads->isEmpty()) {
            return null;
        }

        $changes = [];
        DB::beginTransaction();

        try {
            $this->apply($heads, $changes);
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $dryRun ? DB::rollBack() : DB::commit();

        return $changes;
    }

    private function apply(Collection $heads, array &$changes): void
    {
        $offices = FieldOffice::whereNotNull('imis_code')->pluck('id', 'imis_code');
        $current = [];
        $scopes = [];

        foreach ($heads as $head) {
            $regional = $head['office_type'] === 'regional_support_unit';
            $officeId = $regional ? null : ($offices[$head['office_code']] ?? null);

            if (! $regional && $officeId === null) {
                $changes[] = "Skipped {$head['name']}: no PROCTAD field office has IMIS code {$head['office_code']}.";

                continue;
            }

            $rows = Signatory::whereNull('testing_center_id')->where('field_office_id', $officeId)->latest('id')->get();
            // A hand-typed entry for the same person is taken over, keeping its e-signature.
            $signatory = $rows->firstWhere('imis_user_id', $head['id'])
                ?? $rows->first(fn (Signatory $row) => $row->imis_user_id === null && $this->sameName($row->name, $head['name']))
                ?? new Signatory(['field_office_id' => $officeId]);

            $this->save($signatory, $head, $changes);
            $current[] = $signatory->id;
            $scopes[] = $officeId;
        }

        // Testing center assignments follow their person, and end when they stop signing.
        $people = $heads->keyBy('id');
        foreach (Signatory::whereNotNull('testing_center_id')->whereNotNull('imis_user_id')->where('active', true)->get() as $row) {
            if ($person = $people->get($row->imis_user_id)) {
                $this->save($row, $person, $changes);
            } else {
                $this->retire($row, $changes);
            }
        }

        // Former heads anywhere, and hand-typed entries where IMIS now names someone.
        Signatory::whereNull('testing_center_id')->where('active', true)->whereKeyNot($current)->get()
            ->filter(fn (Signatory $row) => $row->imis_user_id !== null || in_array($row->field_office_id, $scopes, true))
            ->each(function (Signatory $row) use (&$changes) {
                $this->retire($row, $changes);
            });
    }

    private function save(Signatory $signatory, array $head, array &$changes): void
    {
        $signatory->fill([
            'imis_user_id' => $head['id'],
            'name' => $head['name'],
            'position' => $head['position'],
            'active' => true,
        ]);

        if ($signatory->isDirty()) {
            $changes[] = ($signatory->exists ? 'Updated ' : 'Added ')."{$head['name']}, {$head['position']} ({$head['office_code']}).";
            $signatory->save();
        }
    }

    private function retire(Signatory $signatory, array &$changes): void
    {
        $signatory->update(['active' => false]);
        $changes[] = "Deactivated {$signatory->name}, {$signatory->position}.";
    }

    private function sameName(string $a, string $b): bool
    {
        $plain = fn (string $name) => preg_replace('/[^\p{L}]+/u', '', mb_strtolower(
            preg_replace(['/,.*$/', '/\b(atty|dr|dra|engr|arch|hon|prof)\./i'], '', $name)
        ));

        return $plain($a) === $plain($b);
    }
}
