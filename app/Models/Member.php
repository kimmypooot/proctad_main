<?php

namespace App\Models;

use App\Enums\AssignmentStatus;
use App\Enums\MemberStatus;
use App\Enums\UserRole;
use App\Models\Concerns\Auditable;
use App\Support\PersonName;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'first_name', 'middle_name', 'last_name', 'suffix', 'sex', 'date_of_birth', 'email',
    'mobile_number', 'agency', 'position', 'photo_path', 'field_office_id', 'testing_center_id',
    'status', 'disqualification_remarks', 'user_id',
])]
class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use Auditable, HasFactory, SoftDeletes;

    public const ID_PREFIX = 'PROCTAD-CSCRO8-';

    /**
     * `agency` records who a test administrator works for, and for the ones who
     * are Commission staff that answer is always the same. It is offered as the
     * prefilled value when registering an existing staff account (see
     * MemberController::create) rather than left to be typed, because a free
     * text field produced "CSC RO8", "CSC Region 8" and "csc ro viii" for the
     * same employer — and agency is what payroll and reports group by.
     */
    public const CSC_AGENCY = 'Civil Service Commission Regional Office VIII';

    /** Unambiguous charset: A-Z without I/O, digits without 0/1. */
    private const ID_CHARSET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected function casts(): array
    {
        return [
            'status' => MemberStatus::class,
            // PII (RA 10173) — encrypted at rest; stored/read as a plain
            // 'Y-m-d' string, not a Carbon instance.
            'date_of_birth' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Member $member) {
            $member->proctad_id ??= self::generateProctadId();
        });
    }

    /**
     * Match a PROCTAD ID as someone presents it: the current ID, or the
     * pre-standardisation one an imported member still has on printed ID
     * cards and QR codes (PROCTAD-2026-2A90C, now PROCTAD-CSCRO8-2A90C).
     */
    public function scopeWhereProctadCode(Builder $query, string $code): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('proctad_id', $code)
            ->orWhere('legacy_proctad_id', $code));
    }

    public static function generateProctadId(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= self::ID_CHARSET[random_int(0, strlen(self::ID_CHARSET) - 1)];
            }
            $id = self::ID_PREFIX.$code;
        } while (self::withTrashed()->where('proctad_id', $id)->exists());

        return $id;
    }

    /** Default display format: "LAST, FIRST M. SUFFIX" — the middle name as its initial. */
    protected function name(): Attribute
    {
        return Attribute::get(fn () => PersonName::lastFirst($this->first_name, $this->middle_name, $this->last_name, $this->suffix));
    }

    /**
     * "FIRST M. LAST SUFFIX" — kept separate from the `name` accessor above
     * for the contexts that read first-name-first: ID cards and email
     * greetings. (Certificates format their own, per type, in
     * CertificateService.)
     */
    public function nameFirstLast(): string
    {
        return PersonName::firstLast($this->first_name, $this->middle_name, $this->last_name, $this->suffix);
    }

    /**
     * PROCTAD members are recorded in uppercase throughout (ID cards,
     * certificates, rosters) — normalize on write so it's automatic for new
     * and edited records instead of relying on callers to remember it.
     */
    protected function firstName(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value !== null ? mb_strtoupper($value) : null);
    }

    protected function middleName(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value !== null ? mb_strtoupper($value) : null);
    }

    protected function lastName(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value !== null ? mb_strtoupper($value) : null);
    }

    protected function suffix(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value !== null ? mb_strtoupper($value) : null);
    }

    /**
     * Employer and post, uppercased on the same principle as the name: both are
     * printed beside it on rosters and designation orders, and a roster mixing
     * "DepEd Division Office" with "DEPED DIVISION OFFICE" reads as two
     * different agencies when it is one, typed by two people.
     */
    protected function agency(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value !== null ? mb_strtoupper($value) : null);
    }

    protected function position(): Attribute
    {
        return Attribute::set(fn (?string $value) => $value !== null ? mb_strtoupper($value) : null);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The accredited member who holds a given office — used for the ex officio
     * REC seats (see ExamRole::reservedForRole).
     *
     * Null when the post is vacant *or* when its holder has not been enrolled
     * in the registry yet. Both are the same thing here: an official who is not
     * an accredited member cannot be assigned to an examination at all, so the
     * seat has no rightful claimant and falls open to the pool.
     */
    public static function holdingOffice(UserRole $role): ?self
    {
        return static::whereHas('user', fn ($q) => $q->where('role', $role)->where('is_active', true))
            ->first();
    }

    public function fieldOffice(): BelongsTo
    {
        return $this->belongsTo(FieldOffice::class);
    }

    /**
     * The testing center (city) this member serves — their jurisdiction, and
     * what decides which staff may see and manage them. Null for regional-office
     * members, who serve region-wide, and for the handful of members whose
     * office handles several centers and who have not been placed in one yet.
     */
    public function testingCenter(): BelongsTo
    {
        return $this->belongsTo(TestingCenter::class);
    }

    /**
     * The office administering this member for signing purposes — whose
     * signatory appears on their ID card and certificates.
     *
     * CSC staff are administered by the office they work for. External test
     * administrators have no office of their own, so it comes from the office
     * that administers their testing center.
     */
    public function administeringFieldOfficeId(): ?int
    {
        return $this->field_office_id
            ?? $this->testingCenter?->administeringFieldOfficeId();
    }

    /**
     * Whether this member may be assigned to any venue in the region rather
     * than only their own testing center.
     *
     * Read from their staff account, not from the member record: a field office
     * describes who someone works for, which is a fact about CSC employees.
     * External test administrators work for their own agency and have none.
     *
     * Two ways to qualify, because region-wide staff are recorded both ways.
     * ESD Admins and the directors hold no field office at all — their role is
     * already region-wide, so none was ever needed — while other regional
     * office employees are placed there by office.
     *
     * Field office employees are deliberately excluded: they serve the centers
     * their own office covers. staffJurisdictionRule is where that is enforced.
     */
    public function isRegionWide(): bool
    {
        return $this->user !== null
            && ($this->user->role->isRegionWide() || (bool) $this->user->fieldOffice?->is_regional);
    }

    /**
     * A Commission employee rather than an external test administrator: their
     * login says so (IMIS-managed, or a staff role), or — before they have a
     * login, as for the employees imported from the legacy system — their
     * employer does. Not the field office: validation lets any member carry one.
     */
    public function isCommissionEmployee(): bool
    {
        return $this->user?->imis_user_id !== null
            || $this->user?->role->isStaff() === true
            || self::isCscAgency($this->agency);
    }

    /** Whether an agency as typed names the Commission ("CSC RO VIII", "Civil Service Commission …"). */
    public static function isCscAgency(?string $agency): bool
    {
        return (bool) preg_match('/civil\s+service|\bcsc\b/i', (string) $agency);
    }

    /** The SQL form of isRegionWide(), for use inside a query. */
    private static function regionWideConstraint(): \Closure
    {
        return fn (Builder $query) => $query->whereHas('user', fn (Builder $u) => $u
            ->whereIn('role', UserRole::regionWideValues())
            ->orWhereHas('fieldOffice', fn (Builder $o) => $o->where('is_regional', true)));
    }

    /** Members whose staff account gives them region-wide reach. */
    public function scopeServingRegionWide(Builder $query): Builder
    {
        return $query->where(self::regionWideConstraint());
    }

    /** The complement: members confined to the testing center they serve. */
    public function scopeNotServingRegionWide(Builder $query): Builder
    {
        return $query->whereNot(self::regionWideConstraint());
    }

    /**
     * Members a field-office-scoped user may draw on: those serving a testing
     * center their office covers, plus regional-office members, who serve
     * region-wide and so belong to every office's pool.
     *
     * The single definition of "within my jurisdiction" for member queries —
     * used by the members list, the assignment candidate pool, and the bulk
     * assignment filter, which must agree or staff see people they cannot act on.
     */
    public function scopeWithinJurisdictionOf(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereIn('testing_center_id', $user->scopedTestingCenterIds())
            ->orWhere(self::regionWideConstraint()));
    }

    /**
     * Row-level form of scopeWithinJurisdictionOf, for guards on a single
     * member. Named differently from the scope on purpose: an instance method
     * called `withinJurisdictionOf` would shadow the scope for any static-style
     * call, and the two would silently diverge.
     */
    public function isWithinJurisdictionOf(User $user): bool
    {
        return $this->isRegionWide()
            || ($this->testing_center_id !== null
                && in_array($this->testing_center_id, $user->scopedTestingCenterIds(), true));
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(MemberRequirement::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ExamAssignment::class);
    }

    /**
     * The assignment that already holds this member on the day of `$examination`,
     * in a different examination — null when they are free.
     *
     * A person cannot proctor two venues on one day, which is the case that
     * matters most for region-wide members, who can be placed at any field
     * office and so are the ones two offices might both reach for. An assignment
     * holds the person while it is pending or confirmed; one they declined, that
     * was cancelled or lapsed, or that they were marked absent from, does not.
     * The same examination is excluded because the one-assignment-per-
     * examination rule already speaks to it.
     */
    public function sameDayAssignment(Examination $examination): ?ExamAssignment
    {
        return $this->assignments()
            ->where('examination_id', '!=', $examination->id)
            ->whereIn('status', [AssignmentStatus::Pending, AssignmentStatus::Confirmed])
            ->whereNull('marked_absent_at')
            ->whereHas('examination', fn (Builder $q) => $q->whereDate('exam_date', $examination->exam_date))
            ->with('examination:id,title,exam_date', 'examinationSchool.school:id,name')
            ->first();
    }

    /**
     * Service history is derived, not stored: attendance-confirmed exam assignments,
     * most recent examination first.
     */
    public function serviceHistory(): HasMany
    {
        return $this->hasMany(ExamAssignment::class)
            ->whereNotNull('attendance_confirmed_at')
            ->join('examinations', 'examinations.id', '=', 'exam_assignments.examination_id')
            ->orderByDesc('examinations.exam_date')
            ->select('exam_assignments.*');
    }

    public function trainingAssignments(): HasMany
    {
        return $this->hasMany(TrainingAssignment::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    public function blacklists(): HasMany
    {
        return $this->hasMany(Blacklist::class);
    }

    /**
     * Latest attendance-confirmed assignment (the "last exam served").
     */
    public function lastServed(): ?ExamAssignment
    {
        return $this->assignments
            ->whereNotNull('attendance_confirmed_at')
            ->sortByDesc(fn (ExamAssignment $assignment) => $assignment->examination?->exam_date)
            ->first();
    }
}
