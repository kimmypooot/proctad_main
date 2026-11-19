<?php

namespace App\Console\Commands;

use App\Enums\CertificateStatus;
use App\Enums\CertificateType;
use App\Enums\ExamRole;
use App\Enums\PersonnelType;
use App\Enums\TrainingSession;
use App\Enums\TrainingType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\ExamAssignment;
use App\Models\Letterhead;
use App\Models\Member;
use App\Models\TrainingAssignment;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * One-off import of the legacy PHP/PDO database (see DATABASE_AUDIT.md §8 and
 * MIGRATION_CHECKPOINT.md Phase 5) into the new schema.
 *
 * Legacy source is read from the `legacy` connection (LEGACY_DB_* env vars).
 * Run with --dry-run to execute the full import inside a rolled-back
 * transaction and get the reconciliation report without writing anything.
 *
 * The target must be freshly migrated and seeded with the CSC RO VIII
 * baseline (InitialDataSeeder): legacy "field offices" are cities, which this
 * maps onto the seeded testing centers and the CSC offices that administer
 * them, rather than creating offices IMIS would not recognise. It is not a
 * repeatable sync — it refuses a target that already holds examinations or
 * members.
 */
class MigrateLegacyData extends Command
{
    protected $signature = 'proctad:migrate-legacy
        {--dry-run : Roll back everything, report only}
        {--files= : The legacy application folder, to copy its uploaded files (signatures, letterheads, photos)}';

    /** The legacy application folder uploaded files are copied from (--files). */
    private ?string $filesRoot = null;

    /** @var array<string, string> signatory name key → copied signature path */
    private array $signatureByName = [];

    protected $description = 'Import data from the legacy PROCTAD database into the new schema';

    private ConnectionInterface $legacy;

    /**
     * Legacy office code → the seeded testing center it is. Legacy offices
     * were one per city; an unknown code falls back to matching its name.
     */
    private const LEGACY_OFFICE_CENTERS = [
        'TC-01' => 'Tacloban City',
        'NB-02' => 'Naval',
        'CC-03' => 'Catbalogan City',
        'BC-04' => 'Borongan City',
        'CM-05' => 'Catarman',
        'MC-06' => 'Maasin City',
        'OC-07' => 'Ormoc City, Leyte',
        'CC-01' => 'Calbayog City',
    ];

    /** @var array<string, array{imported: int, matched: int, skipped: int}> */
    private array $stats = [];

    /** @var list<string> */
    private array $warnings = [];

    // Legacy PK → new PK maps.
    private array $foMap = [];

    private array $examTypeMap = [];

    private array $userMap = [];

    private array $schoolMap = [];

    private array $centerMap = [];       // legacy field_office_id → testing_centers.id

    /** @var array<string, int> normalized place name → testing_centers.id */
    private array $centerByPlace = [];

    /** @var array<int, int|null> members.id → testing_centers.id */
    private array $memberCenter = [];

    /** @var array<int, int|null> members.id → field_offices.id (CSC employees only) */
    private array $memberOffice = [];

    /** @var array<string, true> PROCTAD IDs issued so far in this import */
    private array $issuedIds = [];

    /** @var array<int, object> members.id → legacy member row, for externals with no login */
    private array $externalLogins = [];

    private array $examMap = [];

    private array $venueMap = [];        // legacy exam_school_id → examination_school.id

    private array $venueByPair = [];     // "legacyExamId|legacySchoolId" → examination_school.id

    private array $roomMap = [];

    private array $trainingMap = [];

    private array $memberMap = [];       // legacy proctad_id (string) → members.id

    private array $serviceMap = [];      // legacy service_id → exam_assignments.id

    private array $oepMap = [];          // legacy nep_id (string) → other_examination_personnel.id

    private ?int $regionalOfficeId = null;

    /** @var array<int, int|null> field office id → the center its personnel are placed in */
    private array $centerByOffice = [];

    public function handle(): int
    {
        $this->legacy = DB::connection('legacy');

        try {
            $this->legacy->getPdo();
        } catch (\Throwable $e) {
            $this->error('Cannot connect to the legacy database: '.$e->getMessage());

            return self::FAILURE;
        }

        if (filled($this->option('files'))) {
            $this->filesRoot = rtrim((string) $this->option('files'), '/\\');

            if (! is_dir($this->filesRoot)) {
                $this->error("--files: {$this->filesRoot} is not a folder.");

                return self::FAILURE;
            }
        } else {
            $this->warn('No --files given: signatures, letterheads and photos keep their records but not their images.');
        }

        if (! DB::table('field_office_testing_center')->exists()) {
            $this->error('The target has no field offices or testing centers. Seed the baseline first: php artisan db:seed --class=InitialDataSeeder');

            return self::FAILURE;
        }

        if (DB::table('examinations')->exists() || DB::table('members')->exists()) {
            $this->error('The target already holds examinations or members. This import runs once, into a freshly migrated and seeded database.');

            return self::FAILURE;
        }

        DB::beginTransaction();

        try {
            // Suppress Auditable model events; imported rows are historical,
            // not edits performed today.
            Model::withoutEvents(function () {
                $this->mapFieldOffices();
                $this->importExamTypes();
                $this->importUsers();
                $this->linkUsersToTestingCenters();
                $this->importSchools();
                $this->importSignatories();
                $this->importExaminations();
                $this->importExamVenues();
                $this->importExamRooms();
                $this->importTrainings();
                $this->importMembers();
                $this->createExternalMemberLogins();
                $this->importMemberRequirements();
                $this->importExamAssignments();
                $this->importTrainingAssignments();
                $this->importCertificates();
                $this->importOtherExaminationPersonnel();
                $this->importOepAssignments();
                $this->importOepAttendances();
                $this->importSettings();
                $this->importLetterheads();
                $this->importEmailTemplates();
                $this->importEmailLogs();
                $this->importSecurityLogs();
            });

            if ($this->option('dry-run')) {
                DB::rollBack();
                $this->warn('DRY RUN — all changes rolled back.');
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error("Import failed and was rolled back: {$e->getMessage()}");
            $this->line($e->getTraceAsString());

            return self::FAILURE;
        }

        $this->report();

        return self::SUCCESS;
    }

    // ─── Reference data ────────────────────────────────────────────────

    /**
     * Legacy "field offices" are what PROCTAD calls testing centers — one per
     * city — while PROCTAD's field offices are the CSC offices IMIS knows.
     * Each legacy office becomes its seeded testing center plus the office
     * that administers it (is_primary). Nothing is created; an office that
     * matches no center stops the import rather than landing records nowhere.
     */
    private function mapFieldOffices(): void
    {
        $centers = DB::table('testing_centers')->pluck('id', 'name');
        $administering = DB::table('field_office_testing_center')
            ->where('is_primary', true)
            ->pluck('field_office_id', 'testing_center_id');

        foreach ($centers as $name => $id) {
            $this->centerByPlace[$this->placeKey($name)] = $id;
        }

        foreach ($this->legacy->table('proctad_field_offices')->orderBy('field_office_id')->get() as $row) {
            $centerName = self::LEGACY_OFFICE_CENTERS[$row->office_code] ?? null;
            $centerId = $centerName !== null ? ($centers[$centerName] ?? null) : $this->centerForPlace($row->office_name);

            if ($centerId === null || ! isset($administering[$centerId])) {
                throw new \RuntimeException("Legacy field office {$row->office_code} ({$row->office_name}) matches no seeded testing center with an administering office.");
            }

            $this->centerMap[$row->field_office_id] = $centerId;
            $this->foMap[$row->field_office_id] = $administering[$centerId];
            $this->tally('field_offices (mapped to centers)', matched: true);
        }
    }

    private function importExamTypes(): void
    {
        $existing = DB::table('exam_types')->pluck('id', 'name');

        foreach ($this->legacy->table('proctad_exam_types')->orderBy('exam_type_id')->get() as $row) {
            if (isset($existing[$row->exam_name])) {
                $this->examTypeMap[$row->exam_type_id] = $existing[$row->exam_name];
                $this->tally('exam_types', matched: true);

                continue;
            }

            $id = DB::table('exam_types')->insertGetId([
                'name' => $row->exam_name,
                'is_active' => (bool) $row->is_active,
                'created_at' => $row->created_at,
                'updated_at' => $row->created_at,
            ]);
            $this->examTypeMap[$row->exam_type_id] = $id;
            $this->tally('exam_types');
        }
    }

    // ─── Users ─────────────────────────────────────────────────────────

    /**
     * users_cscro8 is the obsolete employee table that IMIS's own user
     * database has replaced. It is imported only so the legacy history keeps
     * its people — who approved a certificate, who scanned an attendance,
     * which login a CSC employee's member record belongs to. These rows are
     * stubs: IMIS links each one by username or email at sign-in (or
     * proctad:register-imis-members) and rewrites its name, role and office.
     *
     * Their legacy passwords are not carried over. Staff sign in through IMIS,
     * so a password from the retired system would only be a way around it.
     * The one exception is the Super Administrator, PROCTAD's break-glass
     * account (CUTOVER_RUNBOOK §10).
     */
    private function importUsers(): void
    {
        $rows = $this->legacy->table('users_cscro8')->orderBy('id')->get();

        // FO staff are identified by the legacy user↔field-office pivot.
        $foByUser = $this->legacy->table('proctad_user_field_office')->pluck('field_office_id', 'user_id');

        $emailToNewId = [];

        foreach ($rows as $row) {
            $email = mb_strtolower(trim($row->email));

            if ($email !== '' && isset($emailToNewId[$email])) {
                // Duplicate person (e.g. one account per field office in the
                // legacy system). Map to the kept account so FKs still resolve.
                $this->userMap[$row->id] = $emailToNewId[$email];
                $this->tally('users', skipped: true);
                $this->warnings[] = "users: '{$row->username}' merged into existing account for {$email}";

                continue;
            }

            $role = match (true) {
                $row->role === 'superadmin' => UserRole::SuperAdmin,
                $row->role === 'admin' => UserRole::EsdAdmin,
                isset($foByUser[$row->id]) => UserRole::FoAdmin,
                default => UserRole::Member,
            };

            $user = new User;
            $user->forceFill([
                'name' => trim("{$row->fname} {$row->lname}"),
                'first_name' => $row->fname,
                'middle_name' => $row->mname ?: null,
                'last_name' => $row->lname,
                'email' => $email,
                'username' => $row->username,
                'password' => $role === UserRole::SuperAdmin
                    ? $row->password // already bcrypt; the hashed cast keeps it
                    : $this->unusablePassword(),
                'must_change_password' => false,
                'role' => $role,
                'field_office_id' => isset($foByUser[$row->id])
                    ? ($this->foMap[$foByUser[$row->id]] ?? null)
                    : null,
                'last_login_at' => $this->date($row->last_login),
            ])->save();

            $this->userMap[$row->id] = $user->id;
            $emailToNewId[$email] = $user->id;
            $this->tally('users');
        }
    }

    /**
     * Model events are off during the import, so UserObserver never derived
     * the imported staff's testing-center links from their office.
     */
    private function linkUsersToTestingCenters(): void
    {
        User::query()
            ->whereIn('id', array_unique($this->userMap))
            ->whereNotNull('field_office_id')
            ->get()
            ->each(fn (User $user) => $user->syncTestingCentersFromFieldOffice());
    }

    // ─── Venues ────────────────────────────────────────────────────────

    private function importSchools(): void
    {
        foreach ($this->legacy->table('proctad_schools')->orderBy('school_id')->get() as $row) {
            if (! isset($this->centerMap[$row->field_office_id])) {
                $this->tally('schools', skipped: true);

                continue;
            }

            // The school's own municipality first: legacy filed some schools
            // under a neighbouring office (Calbayog under Catbalogan).
            $centerId = $this->centerForPlace($row->municipality) ?? $this->centerMap[$row->field_office_id];

            $existing = DB::table('schools')
                ->where('testing_center_id', $centerId)
                ->where('name', $row->school_name)
                ->value('id');

            if ($existing !== null) {
                $this->schoolMap[$row->school_id] = $existing;
                $this->tally('schools', matched: true);

                continue;
            }

            $id = DB::table('schools')->insertGetId([
                'testing_center_id' => $centerId,
                'name' => $row->school_name,
                'contact_person' => $row->contact_person ?: null,
                'contact_number' => $row->contact_number ?: null,
                'contact_email' => $row->contact_email ?: null,
                'is_active' => $row->status === 'active',
                'created_at' => $row->created_at,
                'updated_at' => $row->created_at,
            ]);
            $this->schoolMap[$row->school_id] = $id;
            $this->tally('schools');
        }
    }

    /** The seeded testing center a free-text place names, e.g. "Catbalogan, Samar". */
    private function centerForPlace(?string $place): ?int
    {
        $key = $this->placeKey($place);

        return $key === '' ? null : ($this->centerByPlace[$key] ?? null);
    }

    /** "Ormoc City, Leyte" and "Ormoc City" → "ormoc"; "Naval, Biliran" → "naval". */
    private function placeKey(?string $place): string
    {
        $city = trim(explode(',', (string) $place)[0]);

        return mb_strtolower(trim((string) preg_replace('/\s+city$/i', '', $city)));
    }

    private function importSignatories(): void
    {
        // The baseline seeds the current signatories; legacy holds the same
        // people in other casing ("Atty. MARILYN E.  TALDO"). Match a seeded
        // person on the name alone so a re-cased duplicate is not added under a
        // second office. Legacy rows are not matched against each other: one
        // person signing for two offices is two legitimate rows.
        $existing = DB::table('signatories')->pluck('id', 'name')->mapWithKeys(
            fn (int $id, string $name) => [$this->signatoryKey($name) => $id],
        );

        foreach ($this->legacy->table('proctad_signatories')->orderBy('signatory_id')->get() as $row) {
            $key = $this->signatoryKey($row->name);
            $signature = $this->copyLegacyFile($row->signature_image, 'signatures');

            // Issued certificates name their signatory but never stored which
            // signature they carried; the signatory's image is that signature.
            if ($signature !== null) {
                $this->signatureByName[$key] ??= $signature;
            }

            if (isset($existing[$key])) {
                // A seeded signatory has no image until one is uploaded; take
                // legacy's rather than leave their certificates unsigned.
                if ($signature !== null) {
                    DB::table('signatories')->where('id', $existing[$key])->whereNull('signature_path')
                        ->update(['signature_path' => $signature]);
                }
                $this->tally('signatories', matched: true);

                continue;
            }

            DB::table('signatories')->insert([
                'field_office_id' => $row->field_office_id !== null
                    ? ($this->foMap[$row->field_office_id] ?? null)
                    : null,
                'name' => $row->name,
                'position' => $row->position,
                'signature_path' => $signature,
                'active' => (bool) $row->active_status,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->tally('signatories');
        }
    }

    /** The same person however legacy cased or spaced it ("Atty. MARILYN E.  TALDO"). */
    private function signatoryKey(?string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/', ' ', trim((string) $name)));
    }

    /**
     * Copy a file the legacy system uploaded (its path relative to the legacy
     * application folder given by --files) into PROCTAD's private storage,
     * and return the new path. Null when there is no file to copy: no
     * --files, no path, an external URL, or a file missing from the folder —
     * which is counted, so the report says what did not come across.
     * A dry run counts without writing.
     */
    private function copyLegacyFile(?string $legacyPath, string $directory): ?string
    {
        $legacyPath = trim((string) $legacyPath);

        if ($this->filesRoot === null || $legacyPath === '' || preg_match('#^https?://#i', $legacyPath)) {
            return null;
        }

        $source = $this->filesRoot.DIRECTORY_SEPARATOR.ltrim(str_replace('\\', '/', $legacyPath), '/');

        if (! is_file($source)) {
            $this->tally("files: {$directory}", skipped: true);

            return null;
        }

        $target = $directory.'/'.basename($legacyPath);

        if (! $this->option('dry-run')) {
            Storage::disk('local')->put($target, file_get_contents($source));
        }
        $this->tally("files: {$directory}");

        return $target;
    }

    private function importExaminations(): void
    {
        $typeNames = $this->legacy->table('proctad_exam_types')->pluck('exam_name', 'exam_type_id');

        foreach ($this->legacy->table('proctad_examinations')->orderBy('exam_id')->get() as $row) {
            $name = $typeNames[$row->exam_type_id] ?? 'Examination';

            $id = DB::table('examinations')->insertGetId([
                'title' => $name.' — '.date('F j, Y', strtotime($row->exam_date)),
                'type' => mb_substr($name, 0, 100),
                'exam_type_id' => $this->examTypeMap[$row->exam_type_id] ?? null,
                'exam_date' => $row->exam_date,
                'created_at' => $row->created_at,
                'updated_at' => $row->created_at,
            ]);
            $this->examMap[$row->exam_id] = $id;
            $this->tally('examinations');
        }
    }

    private function importExamVenues(): void
    {
        foreach ($this->legacy->table('proctad_exam_schools')->orderBy('exam_school_id')->get() as $row) {
            if (! isset($this->examMap[$row->exam_id], $this->schoolMap[$row->school_id])) {
                $this->tally('examination_school', skipped: true);

                continue;
            }

            $id = DB::table('examination_school')->insertGetId([
                'examination_id' => $this->examMap[$row->exam_id],
                'school_id' => $this->schoolMap[$row->school_id],
                'assigned_by' => $this->userMap[$row->assigned_by] ?? null,
                'is_active' => $row->status === 'active',
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->venueMap[$row->exam_school_id] = $id;
            $this->venueByPair["{$row->exam_id}|{$row->school_id}"] = $id;
            $this->tally('examination_school');
        }
    }

    private function importExamRooms(): void
    {
        // Legacy exam_rooms.school_id actually references exam_schools.exam_school_id.
        foreach ($this->legacy->table('proctad_exam_rooms')->orderBy('exam_room_id')->get() as $row) {
            if (! isset($this->venueMap[$row->school_id])) {
                $this->tally('exam_rooms', skipped: true);

                continue;
            }

            $id = DB::table('exam_rooms')->insertGetId([
                'examination_school_id' => $this->venueMap[$row->school_id],
                'room_number' => $row->room_number,
                'capacity' => $row->capacity,
                'designation' => $row->designation,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->roomMap[$row->exam_room_id] = $id;
            $this->tally('exam_rooms');
        }
    }

    private function importTrainings(): void
    {
        foreach ($this->legacy->table('proctad_training_records')->orderBy('training_id')->get() as $row) {
            $id = DB::table('trainings')->insertGetId([
                'title' => $row->training_title,
                // Legacy wrote "TEA" / "Briefing"; TrainingType stores lowercase.
                'type' => (TrainingType::tryFrom(mb_strtolower(trim((string) $row->training_type))) ?? TrainingType::Tea)->value,
                'training_date' => $row->training_date,
                // Legacy recorded no sitting — every training was one entry
                // for the day, which is what whole_day means here.
                'session' => TrainingSession::WholeDay->value,
                'venue' => $row->venue,
                'completed_at' => $row->training_status === 'completed' ? $row->updated_at : null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->trainingMap[$row->training_id] = $id;
            $this->tally('trainings');
        }
    }

    // ─── Members ───────────────────────────────────────────────────────

    /**
     * Legacy put every member under a "field office" — really the city they
     * serve in. PROCTAD separates the two kinds of member (StoreMemberRequest,
     * ImisMemberRegistrar):
     *
     *  - External test administrators work for their own agency: no field
     *    office, and the testing center decides who manages them.
     *  - CSC employees: their office is the field office, and no center —
     *    the regional office serves region-wide. Recognised here by agency,
     *    since legacy recorded nothing else; the IMIS sign-in later adopts
     *    the record by email.
     */
    private function importMembers(): void
    {
        $userByMember = $this->legacy->table('proctad_user_member')->pluck('user_id', 'proctad_id');

        // Where a member with no legacy office has mostly served, as a fallback
        // for their testing center (attendees from outside the region).
        $servedAt = [];
        foreach ($this->legacy->table('proctad_service_history')
            ->whereNotNull('field_office_id')
            ->selectRaw('proctad_id, field_office_id, count(*) as n')
            ->groupBy('proctad_id', 'field_office_id')
            ->orderByDesc('n')
            ->get() as $served) {
            $servedAt[$served->proctad_id] ??= $served->field_office_id;
        }

        foreach ($this->legacy->table('proctad_members')->orderBy('proctad_id')->get() as $row) {
            $email = mb_strtolower(trim((string) $row->email));

            if ($email === '') {
                $this->tally('members', skipped: true);
                $this->warnings[] = "members: {$row->proctad_id} has no email — cannot import (email is required)";

                continue;
            }

            $status = in_array($row->accreditation_status, ['active', 'inactive', 'disqualified'], true)
                ? $row->accreditation_status
                : 'active';

            // A CSC employee is one legacy linked to a staff account. Not the
            // agency text: some 195 external test administrators typed "CSC RO
            // VIII" as their agency, signed in with Google, and are not employees.
            if (isset($userByMember[$row->proctad_id])) {
                $officeId = $this->cscOffice($row);
                $centerId = null;
                $this->tally('members: CSC employees');
            } else {
                $officeId = null;
                $legacyOffice = $row->field_office_id ?? ($servedAt[$row->proctad_id] ?? null);
                $centerId = $legacyOffice !== null ? ($this->centerMap[$legacyOffice] ?? null) : null;
                $this->tally('members: external');

                if ($centerId === null) {
                    $this->warnings[] = "members: {$row->proctad_id} ({$row->agency}) has no office or service to place them in a testing center — visible to region-wide staff only";
                }
            }

            $id = DB::table('members')->insertGetId([
                // Standardised to PROCTAD-CSCRO8-…; the old ID stays resolvable
                // because it is printed on cards and QR codes in people's hands.
                'proctad_id' => $newId = $this->standardProctadId($row->proctad_id),
                'legacy_proctad_id' => $newId !== $row->proctad_id ? $row->proctad_id : null,
                'user_id' => isset($userByMember[$row->proctad_id])
                    ? ($this->userMap[$userByMember[$row->proctad_id]] ?? null)
                    : null,
                'first_name' => $row->first_name,
                'middle_name' => $row->middle_name,
                'last_name' => $row->last_name,
                'suffix' => $row->suffix,
                'sex' => mb_strtolower(trim((string) $row->gender)), // the app's values are male/female; legacy stored Male/Female
                // Encrypted at rest (Member casts it `encrypted`, RA 10173) and
                // read back as a 'Y-m-d' string. This insert bypasses the model,
                // so it encrypts the way the cast does — plaintext here would
                // throw on every read of the record.
                'date_of_birth' => ($dob = $this->date($row->birth_date)) !== null
                    ? Crypt::encryptString(substr($dob, 0, 10))
                    : null,
                'email' => $email,
                'mobile_number' => $this->mobile($row),
                'agency' => $row->agency,
                'position' => $row->position,
                // An uploaded photo; a Google avatar URL goes on their login instead.
                'photo_path' => $this->copyLegacyFile($row->profile_photo, 'member-photos'),
                'field_office_id' => $officeId,
                'testing_center_id' => $centerId,
                'status' => $status,
                'disqualification_remarks' => $row->disqualification_reason,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->memberMap[$row->proctad_id] = $id;
            $this->memberOffice[$id] = $officeId;
            $this->memberCenter[$id] = $centerId;
            $this->tally('members');

            if ($officeId === null && ! isset($userByMember[$row->proctad_id])) {
                $this->externalLogins[$id] = $row;
            }
        }
    }

    /**
     * External test administrators signed in with Google, and legacy kept that
     * link on the member record (proctad_members.google_id) — they were never
     * in users_cscro8. PROCTAD signs people in through a user account, so
     * without one GoogleAuthController finds nobody, sends them to register,
     * and registration refuses because their email already has a record.
     *
     * Each gets the member login they would have had, carrying their Google
     * identity across so the first sign-in lands on their record. CSC
     * employees get none: IMIS links them by email, and a member login made
     * here would clash when IMIS grants one of them a staff role.
     */
    private function createExternalMemberLogins(): void
    {
        $now = now();

        foreach ($this->externalLogins as $memberId => $row) {
            $email = mb_strtolower(trim((string) $row->email));

            if (DB::table('users')->where('email', $email)->exists()) {
                $this->tally('users: external member logins', skipped: true);
                $this->warnings[] = "users: {$row->proctad_id} — {$email} already belongs to an account; member login not created";

                continue;
            }

            $userId = DB::table('users')->insertGetId([
                'name' => trim("{$row->first_name} {$row->last_name}"),
                'first_name' => $row->first_name,
                'middle_name' => $row->middle_name ?: null,
                'last_name' => $row->last_name,
                'suffix' => $row->suffix ?: null,
                'email' => $email,
                'role' => UserRole::Member->value,
                'is_active' => true,
                'google_id' => $row->google_id ?: null,
                // An http(s) profile_photo is the Google avatar legacy captured.
                'google_avatar' => str_starts_with((string) $row->profile_photo, 'http') ? $row->profile_photo : null,
                'password' => $this->unusablePassword(),
                'email_verified_at' => $row->google_id ? $row->created_at : null,
                'last_login_at' => $this->date($row->last_login),
                'created_at' => $row->created_at ?? $now,
                'updated_at' => $now,
            ]);

            DB::table('members')->where('id', $memberId)->update(['user_id' => $userId]);
            $this->tally('users: external member logins');
        }
    }

    /**
     * A password no one knows, for accounts that sign in through Google or
     * IMIS — as RegisteredUserController gives Google registrations. Hashed
     * at the lowest cost: it guards nothing, and two thousand full-cost
     * hashes would add minutes to the import.
     */
    private function unusablePassword(): string
    {
        return Hash::make(Str::random(64), ['rounds' => 4]);
    }

    /**
     * PROCTAD-2026-2A90C → PROCTAD-CSCRO8-2A90C. The year in a legacy ID
     * would date a permanent identifier; the standard form is the one the
     * app issues. The random part is kept so a member still recognises their
     * own ID. Should two legacy years ever share a random part, the later
     * member gets a freshly generated one instead.
     */
    private function standardProctadId(string $legacyId): string
    {
        $legacyId = mb_strtoupper(trim($legacyId));

        if (str_starts_with($legacyId, Member::ID_PREFIX)) {
            return $this->issuedIds[$legacyId] = $legacyId;
        }

        $id = Member::ID_PREFIX.Str::afterLast($legacyId, '-');

        if ($id === Member::ID_PREFIX || isset($this->issuedIds[$id])) {
            do {
                $id = Member::generateProctadId();
            } while (isset($this->issuedIds[$id]));

            $this->warnings[] = "members: {$legacyId} shares its random part with another member — issued {$id}";
        }

        $this->issuedIds[$id] = true;

        return $id;
    }

    /**
     * A CSC employee's office: the field or satellite office their agency
     * names — taken as the one administering their legacy city — and
     * otherwise the regional office, where most of them work.
     */
    private function cscOffice(object $row): int
    {
        if (preg_match('/field\s+office|satellite/i', (string) $row->agency) && isset($this->foMap[$row->field_office_id])) {
            return $this->foMap[$row->field_office_id];
        }

        return $this->regionalOfficeId();
    }

    /**
     * Kept as entered (the app asks for a valid number on the record's next
     * edit), except where it cannot fit: "+639… - 09…" keeps the first number.
     */
    private function mobile(object $row): ?string
    {
        $raw = trim((string) $row->contact_number);

        if (mb_strlen($raw) <= 20) {
            return $raw !== '' ? $raw : null;
        }

        $this->warnings[] = "members: {$row->proctad_id} mobile '{$raw}' too long — kept the first number";

        return preg_match('/\+?(?:63|0)9\d{9}/', $raw, $match) ? $match[0] : null;
    }

    private function importMemberRequirements(): void
    {
        $map = [
            'permanent_employment' => 'permanent_employment',
            'intent_to_serve' => 'expression_of_intent',
            'pds_document' => 'updated_pds',
            'good_moral' => 'good_moral_character',
            'recommendation' => 'head_of_office_recommendation',
            'no_case' => 'no_pending_case',
            'training_completed' => 'proctad_training',
        ];

        foreach ($this->legacy->table('proctad_eligibility_requirements')->get() as $row) {
            if (! isset($this->memberMap[$row->proctad_id])) {
                $this->tally('member_requirements', skipped: true);

                continue;
            }

            foreach ($map as $legacyKey => $requirement) {
                DB::table('member_requirements')->insert([
                    'member_id' => $this->memberMap[$row->proctad_id],
                    'requirement' => $requirement,
                    'complied' => $row->{$legacyKey} === 'complied',
                    'file_path' => $row->{$legacyKey.'_file'},
                    'created_at' => $row->uploaded_at,
                    'updated_at' => $row->updated_at,
                ]);
                $this->tally('member_requirements');
            }
        }
    }

    // ─── Assignments & service history ─────────────────────────────────

    private function importExamAssignments(): void
    {
        // defaultLabel(), not label(): this maps the legacy system's own role
        // names onto ours. Renaming a designation in PROCTAD must not change
        // how a legacy export is interpreted.
        $roleByLabel = [];
        foreach (ExamRole::cases() as $role) {
            $roleByLabel[$role->defaultLabel()] = $role->value;
        }

        // Room assignments come from the legacy school_assignments twin table.
        // NOTE: its school_id also references exam_schools.exam_school_id.
        $rooms = [];
        foreach ($this->legacy->table('proctad_school_assignments')->whereNull('deleted_at')->get() as $sa) {
            $rooms["{$sa->proctad_id}|{$sa->exam_id}|{$sa->school_id}"] = $sa->assigned_room_id;
        }

        $seen = [];

        foreach ($this->legacy->table('proctad_service_history')->whereNull('deleted_at')->orderBy('service_id')->get() as $row) {
            if (! isset($this->memberMap[$row->proctad_id])) {
                $this->tally('exam_assignments', skipped: true);

                continue;
            }

            if ($row->exam_id === null || ! isset($this->examMap[$row->exam_id])) {
                $this->tally('exam_assignments', skipped: true);
                $this->warnings[] = "exam_assignments: service {$row->service_id} has no linked examination";

                continue;
            }

            $uniqueKey = $this->examMap[$row->exam_id].'|'.$this->memberMap[$row->proctad_id];
            if (isset($seen[$uniqueKey])) {
                $this->tally('exam_assignments', skipped: true);
                $this->warnings[] = "exam_assignments: duplicate member/exam pair for service {$row->service_id}";

                continue;
            }
            $seen[$uniqueKey] = true;

            // "Room Examiner - Retrieval": a role plus the duty within it. The
            // role is what is recognised; the duty is kept in the remarks.
            $remarks = $row->remarks;
            $role = $roleByLabel[$row->role_performed] ?? null;
            if ($role === null && preg_match('/^(.+?)\s+-\s+(.+)$/', (string) $row->role_performed, $parts) && isset($roleByLabel[$parts[1]])) {
                $role = $roleByLabel[$parts[1]];
                $remarks = trim($parts[2].($remarks ? "; {$remarks}" : ''));
            }
            if ($role === null) {
                $role = ExamRole::Proctor->value;
                $this->warnings[] = "exam_assignments: unknown role '{$row->role_performed}' on service {$row->service_id} — defaulted to Proctor";
            }

            $status = match ($row->confirmation_status) {
                'confirmed' => 'confirmed',
                'declined' => 'declined',
                'expired' => 'expired',
                default => 'pending',
            };

            $legacyRoomId = $rooms["{$row->proctad_id}|{$row->exam_id}|{$row->school_id}"] ?? null;

            $id = DB::table('exam_assignments')->insertGetId([
                'examination_id' => $this->examMap[$row->exam_id],
                'examination_school_id' => $row->school_id !== null ? ($this->venueMap[$row->school_id] ?? null) : null,
                'exam_room_id' => $legacyRoomId !== null ? ($this->roomMap[$legacyRoomId] ?? null) : null,
                'member_id' => $this->memberMap[$row->proctad_id],
                'role' => $role,
                // As ExamAssignmentController does: the member's own office and center.
                'field_office_id' => $this->memberOffice[$this->memberMap[$row->proctad_id]],
                'testing_center_id' => $this->memberCenter[$this->memberMap[$row->proctad_id]],
                'status' => $status,
                'confirmation_sent_at' => $row->confirmation_sent_at,
                'responded_at' => $row->confirmed_at,
                'decline_reason' => $row->decline_reason ? mb_substr($row->decline_reason, 0, 255) : null,
                'attendance_confirmed_at' => $row->attendance_confirmed === 'yes'
                    ? ($row->confirmed_at ?? $row->exam_date)
                    : null,
                'remarks' => $remarks ? mb_substr($remarks, 0, 255) : null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->serviceMap[$row->service_id] = $id;
            $this->tally('exam_assignments');
        }
    }

    private function importTrainingAssignments(): void
    {
        $memberFo = DB::table('members')->pluck('field_office_id', 'id');

        foreach ($this->legacy->table('proctad_training_attendance')->orderBy('attendance_id')->get() as $row) {
            if (! isset($this->trainingMap[$row->training_id], $this->memberMap[$row->proctad_id])) {
                $this->tally('training_assignments', skipped: true);

                continue;
            }

            $memberId = $this->memberMap[$row->proctad_id];

            DB::table('training_assignments')->insert([
                'training_id' => $this->trainingMap[$row->training_id],
                'member_id' => $memberId,
                'field_office_id' => $memberFo[$memberId],
                'testing_center_id' => $this->memberCenter[$memberId],
                'attendance_confirmed_at' => $row->attendance_status === 'present'
                    ? ($row->qr_scan_timestamp ?? $row->created_at)
                    : null,
                'attendance_confirmed_by' => $this->userMap[$row->scanned_by ?? $row->recorded_by] ?? null,
                'created_at' => $row->created_at,
                'updated_at' => $row->created_at,
            ]);
            $this->tally('training_assignments');
        }
    }

    private function importCertificates(): void
    {
        $memberFo = DB::table('members')->pluck('field_office_id', 'id');
        $seen = [];

        foreach ($this->legacy->table('proctad_certificates')->orderBy('certificate_id')->get() as $row) {
            if (! isset($this->memberMap[$row->proctad_id])) {
                $this->tally('certificates', skipped: true);

                continue;
            }

            $memberId = $this->memberMap[$row->proctad_id];

            $type = match ($row->certificate_type) {
                'appearance' => CertificateType::Appearance,
                'appreciation' => CertificateType::Appreciation,
                'completion' => CertificateType::Completion,
                'designation' => CertificateType::DesignationOrder,
                default => null,
            };

            if ($type === null) {
                $this->tally('certificates', skipped: true);

                continue;
            }

            // Resolve the source event (morph target).
            [$certifiableType, $certifiableId] = $this->resolveCertifiable($row, $memberId);

            if ($certifiableId === null) {
                $this->tally('certificates', skipped: true);
                $this->warnings[] = "certificates: {$row->certificate_number} has no resolvable source assignment";

                continue;
            }

            $uniqueKey = "{$type->value}|{$certifiableType}|{$certifiableId}";
            if (isset($seen[$uniqueKey])) {
                $this->tally('certificates', skipped: true);

                continue;
            }
            $seen[$uniqueKey] = true;

            DB::table('certificates')->insert([
                'certificate_no' => mb_substr($row->certificate_number, 0, 40),
                'type' => $type->value,
                'member_id' => $memberId,
                'field_office_id' => $memberFo[$memberId],
                // CertificateService copies the source's center, which is the member's.
                'testing_center_id' => $this->memberCenter[$memberId],
                'certifiable_type' => $certifiableType,
                'certifiable_id' => $certifiableId,
                'status' => match ($row->approval_status) {
                    'approved' => CertificateStatus::Released->value,
                    'disapproved' => CertificateStatus::Disapproved->value,
                    default => CertificateStatus::Pending->value,
                },
                'requested_by' => $this->userMap[$row->generated_by] ?? null,
                'approved_by' => $this->userMap[$row->approved_by] ?? null,
                'approved_at' => $row->approved_at,
                'disapproval_remarks' => $row->disapproval_reason ? mb_substr($row->disapproval_reason, 0, 255) : null,
                'signatory_name' => $row->signatory_name,
                'signatory_position' => $row->signatory_position,
                'signatory_signature_path' => $this->signatureByName[$this->signatoryKey($row->signatory_name)] ?? null,
                // Legacy rendered most certificates on demand and kept files for
                // few, under a path this app does not have. None is carried over:
                // `certificates:regenerate-pdfs --missing` renders them all.
                'pdf_path' => null,
                // Approval was release in legacy; its email_sent flag was never
                // set, so it cannot be what dates the release.
                'released_at' => $row->approval_status === 'approved'
                    ? ($row->email_sent_at ?: $row->approved_at)
                    : null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->tally('certificates');
        }
    }

    /** @return array{0: ?string, 1: ?int} */
    private function resolveCertifiable(object $row, int $memberId): array
    {
        if ($row->service_id !== null && isset($this->serviceMap[$row->service_id])) {
            return [ExamAssignment::class, $this->serviceMap[$row->service_id]];
        }

        if ($row->training_id !== null && isset($this->trainingMap[$row->training_id])) {
            $assignment = TrainingAssignment::query()
                ->where('training_id', $this->trainingMap[$row->training_id])
                ->where('member_id', $memberId)
                ->first();

            if ($assignment !== null) {
                return [TrainingAssignment::class, $assignment->id];
            }

            // Legacy issued a certificate for this training but lost (or never
            // saved) the attendance row behind it. The certificate is the
            // evidence the member attended, so the attendance is rebuilt from
            // it — dated the training day, with no scanner recorded — and
            // reported, rather than dropping an issued certificate.
            $trainingId = $this->trainingMap[$row->training_id];
            $id = DB::table('training_assignments')->insertGetId([
                'training_id' => $trainingId,
                'member_id' => $memberId,
                'field_office_id' => $this->memberOffice[$memberId],
                'testing_center_id' => $this->memberCenter[$memberId],
                'attendance_confirmed_at' => DB::table('trainings')->where('id', $trainingId)->value('training_date'),
                'attendance_confirmed_by' => null,
                'created_at' => $row->created_at,
                'updated_at' => $row->created_at,
            ]);
            $this->tally('training_assignments: rebuilt from certificates');
            $this->warnings[] = "training_assignments: attendance rebuilt from certificate {$row->certificate_number} (legacy had no attendance row)";

            return [TrainingAssignment::class, $id];
        }

        return [null, null];
    }

    // ─── Other examination personnel ───────────────────────────────────

    /**
     * The office that stands for "region-wide" (field_offices.is_regional).
     *
     * Legacy field offices are all city offices — there is no RO8 row among
     * them — so an import into a database that was never seeded has none.
     * Create it on the same terms as FieldOfficeSeeder rather than fail: the
     * import has to land a valid office on every record.
     */
    private function regionalOfficeId(): int
    {
        return $this->regionalOfficeId ??= (int) (
            DB::table('field_offices')->where('is_regional', true)->value('id')
            ?? DB::table('field_offices')->insertGetId([
                'name' => 'CSC Regional Office VIII',
                'code' => 'RO8',
                'address' => 'Government Center, Candahug, Palo, Leyte',
                'is_regional' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ])
        );
    }

    /**
     * The testing center an office's personnel are placed in: the one it
     * administers, else its lowest-id center. Null for the regional office,
     * whose personnel serve region-wide and sit in no center.
     */
    private function centerForOffice(int $officeId): ?int
    {
        if ($officeId === $this->regionalOfficeId()) {
            return null;
        }

        return $this->centerByOffice[$officeId] ??= DB::table('field_office_testing_center')
            ->where('field_office_id', $officeId)
            ->orderByDesc('is_primary')
            ->orderBy('testing_center_id')
            ->value('testing_center_id');
    }

    private function importOtherExaminationPersonnel(): void
    {
        $typeMap = [
            'Coordinator' => PersonnelType::Coordinator,
            'Inspector' => PersonnelType::Inspector,
            'Paymaster' => PersonnelType::Paymaster,
            'PNP Officer' => PersonnelType::PnpOfficer,
            'Security Officer' => PersonnelType::SecurityOfficer,
            'Janitor' => PersonnelType::Janitor,
            'Helper' => PersonnelType::Helper,
            'Driver' => PersonnelType::Driver,
        ];

        foreach ($this->legacy->table('proctad_non_exam_personnel')->orderBy('nep_id')->get() as $row) {
            $officeId = ($row->field_office_id !== null
                ? ($this->foMap[$row->field_office_id] ?? null)
                : null) ?? $this->regionalOfficeId();

            $id = DB::table('other_examination_personnel')->insertGetId([
                'oep_id' => $row->nep_id,
                'photo_path' => $this->copyLegacyFile($row->profile_photo, 'oep-photos'),
                'first_name' => $row->first_name,
                'middle_name' => $row->middle_name,
                'last_name' => $row->last_name,
                'suffix' => $row->suffix,
                'sex' => mb_strtolower(trim((string) $row->gender)), // the app's values are male/female; legacy stored Male/Female
                'contact_number' => $row->contact_number,
                'email' => $row->email,
                'agency' => $row->agency,
                'position' => $row->position,
                'personnel_type' => ($typeMap[$row->personnel_type] ?? PersonnelType::Helper)->value,
                // Legacy documented NULL as "region-wide" but never implemented
                // it, leaving those rows invisible to every field office. Here
                // region-wide is the regional office itself, so nulls land
                // there — same intent, and a jurisdiction the app honors.
                'field_office_id' => $officeId,
                // The center is what field office staff are scoped by, so an
                // imported row without one would be invisible to them. Legacy
                // had no such column; derive it from the office.
                'testing_center_id' => ($row->field_office_id !== null ? ($this->centerMap[$row->field_office_id] ?? null) : null)
                    ?? $this->centerForOffice($officeId),
                'is_active' => $row->status === 'active',
                'created_by' => $this->userMap[$row->created_by] ?? null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->oepMap[$row->nep_id] = $id;
            $this->tally('other_examination_personnel');
        }
    }

    private function importOepAssignments(): void
    {
        foreach ($this->legacy->table('proctad_nep_school_assignments')->orderBy('assignment_id')->get() as $row) {
            $venueId = $this->venueByPair["{$row->exam_id}|{$row->school_id}"] ?? null;

            if ($venueId === null || ! isset($this->oepMap[$row->nep_id])) {
                $this->tally('oep_assignments', skipped: true);

                continue;
            }

            DB::table('oep_assignments')->insert([
                'other_examination_personnel_id' => $this->oepMap[$row->nep_id],
                'examination_school_id' => $venueId,
                'status' => $row->assignment_status === 'cancelled' ? 'cancelled' : 'confirmed',
                'assigned_by' => $this->userMap[$row->assigned_by] ?? null,
                'created_at' => $row->assigned_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->tally('oep_assignments');
        }
    }

    private function importOepAttendances(): void
    {
        foreach ($this->legacy->table('proctad_nep_attendance')->orderBy('attendance_id')->get() as $row) {
            $venueId = $this->venueByPair["{$row->exam_id}|{$row->school_id}"] ?? null;

            if ($venueId === null || ! isset($this->oepMap[$row->nep_id])) {
                $this->tally('oep_attendances', skipped: true);

                continue;
            }

            DB::table('oep_attendances')->insert([
                'other_examination_personnel_id' => $this->oepMap[$row->nep_id],
                'examination_school_id' => $venueId,
                'status' => $row->attendance_status,
                'scan_method' => $row->scan_method,
                'scanned_at' => $row->scanned_at,
                'scanned_by' => $this->userMap[$row->scanned_by] ?? null,
            ]);
            $this->tally('oep_attendances');
        }
    }

    // ─── Settings, letterheads, email ──────────────────────────────────

    private function importSettings(): void
    {
        // SMTP credentials deliberately excluded — mail config lives in .env now.
        $rows = $this->legacy->table('proctad_system_settings')
            ->where('setting_key', 'not like', 'smtp%')
            ->get();

        // updateOrInsert throughout: SettingSeeder has already written the
        // defaults, and a value production actually ran with wins over them.
        foreach ($rows as $row) {
            DB::table('settings')->updateOrInsert(['key' => $row->setting_key], [
                'value' => $row->setting_value,
                'type' => $row->setting_type ?? 'string',
                'description' => $row->description,
                'is_public' => (bool) $row->is_public,
                'updated_by' => $this->userMap[$row->updated_by] ?? null,
                'created_at' => $row->updated_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->tally('settings');
        }

        foreach ($this->legacy->table('proctad_config')->get() as $row) {
            if ($row->key === 'active_letter_head') {
                continue; // becomes letterheads.is_active below
            }

            DB::table('settings')->updateOrInsert(['key' => $row->key], [
                'value' => $row->value,
                'type' => 'string',
                'description' => 'Imported from legacy proctad_config',
                'is_public' => false,
                'updated_by' => null,
                'created_at' => $row->updated_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->tally('settings');
        }
    }

    private function importLetterheads(): void
    {
        $activeFile = $this->legacy->table('proctad_config')->where('key', 'active_letter_head')->value('value');

        foreach ($this->legacy->table('proctad_letter_head')->orderBy('id')->get() as $row) {
            Letterhead::query()->insert([
                'name' => $row->filename,
                'file_path' => $this->copyLegacyFile('uploads/letter-head/'.$row->filename, 'letterheads')
                    ?? 'letterheads/'.$row->filename,
                'is_active' => $row->filename === $activeFile,
                'uploaded_by' => $this->userMap[$row->user_id] ?? null,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->tally('letterheads');
        }
    }

    private function importEmailTemplates(): void
    {
        // The legacy copies are the ones CSC customised; they replace the
        // seeded originals of the same code.
        foreach ($this->legacy->table('proctad_email_templates')->get() as $row) {
            EmailTemplate::query()->updateOrInsert(['code' => $row->template_code], [
                'name' => $row->template_name,
                'subject' => $row->subject,
                'body_html' => $row->body_html,
                'body_plain' => $row->body_plain,
                'variables' => $row->variables,
                'is_active' => (bool) $row->is_active,
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
            $this->tally('email_templates');
        }
    }

    private function importEmailLogs(): void
    {
        foreach ($this->legacy->table('proctad_email_logs')->orderBy('log_id')->get() as $row) {
            EmailLog::query()->insert([
                'recipient_email' => $row->recipient_email,
                'recipient_name' => $row->recipient_name,
                'subject' => $row->subject,
                'email_type' => $row->email_type,
                'status' => $row->status,
                'error_message' => $row->error_message,
                'sent_by' => $this->userMap[$row->sent_by] ?? null,
                'sent_at' => $row->sent_at,
                'created_at' => $row->created_at,
            ]);
            $this->tally('email_logs');
        }
    }

    private function importSecurityLogs(): void
    {
        foreach ($this->legacy->table('proctad_security_logs')->orderBy('id')->get() as $row) {
            $userId = $this->userMap[$row->user_id] ?? null;

            if ($userId === null) {
                $this->tally('audit_logs', skipped: true);

                continue;
            }

            AuditLog::query()->insert([
                'user_id' => $userId,
                'action' => mb_substr($row->event_type, 0, 50),
                'auditable_type' => User::class,
                'auditable_id' => $userId,
                'field_office_id' => null,
                'changes' => json_encode([
                    'details' => json_decode($row->details ?? 'null', true),
                    'ip' => $row->ip_address,
                ]),
                'created_at' => $row->created_at,
                'updated_at' => $row->created_at,
            ]);
            $this->tally('audit_logs');
        }
    }

    // ─── Helpers ───────────────────────────────────────────────────────

    private function date(?string $value): ?string
    {
        return ($value === null || str_starts_with($value, '0000-00-00')) ? null : $value;
    }

    private function tally(string $table, bool $skipped = false, bool $matched = false): void
    {
        $this->stats[$table] ??= ['imported' => 0, 'matched' => 0, 'skipped' => 0];
        $this->stats[$table][$skipped ? 'skipped' : ($matched ? 'matched' : 'imported')]++;
    }

    private function report(): void
    {
        $this->newLine();
        $this->table(
            ['Table', 'Imported', 'Matched existing', 'Skipped'],
            collect($this->stats)->map(fn (array $s, string $t) => [$t, $s['imported'], $s['matched'], $s['skipped']])->values(),
        );

        if ($this->warnings !== []) {
            $this->newLine();
            $this->warn(count($this->warnings).' warning(s):');
            foreach (array_slice($this->warnings, 0, 40) as $warning) {
                $this->line("  • {$warning}");
            }
            if (count($this->warnings) > 40) {
                $this->line('  … and '.(count($this->warnings) - 40).' more');
            }
        }

        $this->newLine();
        $this->info('Skipped by design: rate-limit/login-attempt/oauth-state/password-reset tables (Laravel natives), '
            .'qr_scans (verification log, superseded), approval_requests (state lives on certificates now), '
            .'view-snapshot tables.');
    }
}
