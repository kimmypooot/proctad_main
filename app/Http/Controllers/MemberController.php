<?php

namespace App\Http\Controllers;

use App\Enums\EligibilityRequirement;
use App\Enums\MemberStatus;
use App\Enums\UserRole;
use App\Exports\ServiceRecordsExport;
use App\Http\Requests\StoreMemberRequest;
use App\Http\Requests\UpdateMemberRequest;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\TestingCenter;
use App\Models\User;
use App\Services\IdCardPdfService;
use App\Services\ImisDirectory;
use App\Services\NotificationMailer;
use App\Services\PerformanceRatingCalculator;
use App\Support\ImisMemberProfile;
use App\Support\MemberIdCard;
use App\Support\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Mail\Attachment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MemberController extends Controller
{
    /**
     * Headers for member-uploaded files served back inline. `sandbox` with no
     * allowances means that even if a file were treated as a document, it gets
     * a null origin and no script — so it cannot reach the session that
     * requested it.
     */
    public const FILE_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
    ];

    public function index(Request $request, ImisDirectory $directory): Response
    {
        Gate::authorize('viewAny', Member::class);

        $user = $request->user();
        $regionWide = $user->role->isRegionWide();

        // One calculator for the page, so each examination's evaluations load once.
        $ratings = app(PerformanceRatingCalculator::class);

        $members = Member::query()
            ->with('fieldOffice:id,name,code', 'testingCenter:id,name', 'user:id,role,imis_user_id,google_avatar,field_office_id', 'user.fieldOffice:id,is_regional')
            ->with(['assignments' => fn ($q) => $q
                ->whereNotNull('attendance_confirmed_at')
                ->with('examination:id,title,exam_date')])
            // Jurisdiction is the testing center, so Leyte I and Leyte II staff
            // share the Tacloban City roster. Regional-office members appear for
            // every office too: they serve region-wide and any office may need
            // to assign them, though MemberPolicy keeps them read-only here.
            ->when(! $regionWide, fn ($q) => $q
                ->where(fn ($q) => $q
                    ->whereIn('testing_center_id', $user->scopedTestingCenterIds())
                    ->orWhereHas('fieldOffice', fn ($o) => $o->where('is_regional', true))))
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->trim();
                $q->where(fn ($q) => $q
                    ->where('proctad_id', 'like', "%{$term}%")
                    ->orWhere('legacy_proctad_id', 'like', "%{$term}%")
                    ->orWhere('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%")
                    ->orWhere('agency', 'like', "%{$term}%"));
            })
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($regionWide && $request->filled('field_office_id'),
                fn ($q) => $q->where('field_office_id', $request->integer('field_office_id')))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Member $member) => $this->presentForList($member, $ratings));

        /*
         * People IMIS has cleared as test administrators who are not in the
         * registry yet. Only for those who can register them and who see the
         * whole region; a field office's staff see their own pool through the
         * list above. `null` = IMIS is off or unreachable, so nothing to add.
         */
        $unregistered = $regionWide && $user->can('create', Member::class)
            ? $directory->unregisteredMembers($request->boolean('refresh'))
            : null;

        return Inertia::render('Members/Index', [
            'members' => $members,
            'unregistered' => [
                'count' => $unregistered?->count() ?? 0,
                // Listed only on request; the registry stays the default view.
                'people' => $unregistered !== null && $request->boolean('unregistered') ? $unregistered : [],
            ],
            'filters' => $request->only('search', 'status', 'field_office_id'),
            'fieldOffices' => $regionWide ? FieldOffice::orderBy('name')->get(['id', 'name', 'code']) : null,
            'statuses' => $this->statusOptions(),
            // Deep link to one member's detail modal, so another page can send
            // an administrator straight to the record instead of to a search
            // that merely narrows the list. The modal loads through
            // /members/{member}/details, which authorizes on its own, so this
            // is only a hint about what to open — never a grant to see it.
            'viewMemberId' => $request->integer('view') ?: null,
            // Likewise ?register=<user id>, sent from the Users page so a staff
            // account can be registered as a test administrator without the
            // admin retyping a name and email that are already on file. The
            // create endpoint authorizes on its own; this only opens the form.
            'registerAccountId' => $request->integer('register') ?: null,
            'can' => ['create' => $user->can('create', Member::class)],
        ]);
    }

    /**
     * Options for the create form, optionally seeded from an account that
     * already exists (?user=<id>).
     *
     * That seeding is the whole point for CSC employees who also proctor: they
     * cannot self-register, because RegisteredUserController::store turns away
     * any email that already has a login — correctly, since it would otherwise
     * be a way to attach a registry record to someone else's account. So the
     * only route to a second hat is a staff member entering them here, against
     * the login they already hold. resolveAccount() links by email, so the
     * address has to arrive unchanged; the form locks it for exactly that
     * reason, and a typo would mint a duplicate account instead.
     */
    public function create(Request $request, ImisDirectory $directory): JsonResponse
    {
        Gate::authorize('create', Member::class);

        $account = $request->filled('user')
            ? User::find($request->integer('user'))
            : null;

        // A Commission employee: a staff account, or one IMIS manages (an
        // employee IMIS cleared as a test administrator holds the member role).
        $isEmployee = $account !== null && ($account->role?->isStaff() || $account->imis_user_id !== null);

        // IMIS is the authority on its employees' details, so the form takes
        // them from there — name, sex, birthday, mobile, position — rather
        // than asking for them again. Those fields arrive locked: every IMIS
        // sign-in rewrites them anyway (ImisMemberRegistrar).
        // Found by the account's link, or by username/email for an employee who
        // has not signed in through IMIS yet.
        $imisId = $account !== null ? $directory->idFor($account) : null;
        $fromImis = $imisId !== null && ($person = $directory->person($imisId)) !== null
            ? ImisMemberProfile::attributes($person)
            : [];
        $isEmployee = $isEmployee || $fromImis !== [];

        return response()->json([
            'account' => $account ? array_merge([
                'id' => $account->id,
                'first_name' => $account->first_name,
                'middle_name' => $account->middle_name,
                'last_name' => $account->last_name,
                'suffix' => $account->suffix,
                'email' => $account->email,
                'mobile_number' => $account->mobile_number,
                'role_label' => $account->role?->label(),
                'field_office_id' => $account->field_office_id,
                // Employees work for the Commission, so their agency is known —
                // prefilled instead of retyped in a different form each time.
                'agency' => $isEmployee ? Member::CSC_AGENCY : null,
                // Employees serve through their employment record, so the form
                // stops demanding a testing center for them (StoreMemberRequest).
                'is_employee' => $isEmployee,
            ], $fromImis, [
                'imis_fields' => array_keys($fromImis),
            ]) : null,
            'fieldOffices' => $this->assignableFieldOffices($request->user()),
            'testingCenters' => $this->assignableTestingCenters($request->user()),
        ]);
    }

    public function store(StoreMemberRequest $request): RedirectResponse
    {
        Gate::authorize('create', Member::class);

        $member = DB::transaction(function () use ($request) {
            $validated = $this->withPhoto($request, $request->validated());

            $member = Member::create([
                ...$validated,
                'user_id' => $this->resolveAccount($validated)->id,
            ]);

            foreach (EligibilityRequirement::cases() as $requirement) {
                $member->requirements()->create(['requirement' => $requirement]);
            }

            return $member;
        });

        /*
         * back(), not a redirect to the members list: registration is started
         * from two places — the Members page and the "Register as test
         * administrator" action on /users — and sending the second one to
         * /members threw away the tab, filters and page the admin was working
         * through. Returning to the caller also preserves the members list's own
         * filters, which route('members.index') discarded.
         */
        return back()->with('success', "Member registered with PROCTAD ID {$member->proctad_id}.");
    }

    public function show(Member $member): RedirectResponse
    {
        Gate::authorize('view', $member);

        return redirect()->route('members.index');
    }

    public function details(Member $member, PerformanceRatingCalculator $ratingCalculator): JsonResponse
    {
        Gate::authorize('view', $member);

        $member->load(
            'fieldOffice:id,name,code',
            'testingCenter:id,name',
            'requirements',
            'assignments.examination:id,title,type,exam_date',
            'assignments.fieldOffice:id,name',
        );

        $requirements = collect(EligibilityRequirement::cases())->map(function ($requirement) use ($member) {
            $record = $member->requirements->firstWhere('requirement', $requirement);

            return [
                'id' => $record?->id,
                'key' => $requirement->value,
                'label' => $requirement->label(),
                'complied' => (bool) $record?->complied,
                'has_file' => (bool) $record?->file_path,
                'remarks' => $record?->remarks,
            ];
        });

        return response()->json([
            'member' => $this->presentForList($member) + [
                'middle_name' => $member->middle_name,
                'suffix' => $member->suffix,
                'sex' => $member->sex,
                'date_of_birth' => $member->date_of_birth,
                'position' => $member->position,
                'disqualification_remarks' => $member->disqualification_remarks,
                'created_at' => $member->created_at->toDateString(),
                'photo_url' => $member->user?->google_avatar
                    ?? ($member->photo_path ? route('members.photo', $member) : null),
            ],
            'requirements' => $requirements,
            'compliedCount' => $requirements->where('complied', true)->count(),
            'serviceHistory' => $member->assignments
                ->sortByDesc(fn ($assignment) => $assignment->examination?->exam_date)
                ->values()
                ->map(function ($assignment) use ($ratingCalculator) {
                    $computed = $ratingCalculator->computeFor($assignment);
                    $rating = $computed['rating'] ?? $assignment->performance_rating;

                    return [
                        'id' => $assignment->id,
                        'exam_title' => $assignment->examination?->title,
                        'exam_type' => $assignment->examination?->type,
                        'exam_date' => $assignment->examination?->exam_date?->format('M d, Y'),
                        'role_label' => $assignment->role->label(),
                        'field_office' => $assignment->fieldOffice?->name,
                        'attended' => (bool) $assignment->attendance_confirmed_at,
                        'rating_label' => $rating?->label(),
                        'rating_variant' => $rating?->badgeVariant(),
                    ];
                }),
            'idCard' => MemberIdCard::data($member),
            'can' => ['update' => request()->user()->can('update', $member)],
        ]);
    }

    public function emailIdCard(Request $request, Member $member, NotificationMailer $mailer, IdCardPdfService $idCards): RedirectResponse
    {
        Gate::authorize('update', $member);

        $log = $mailer->send(
            'proctad_id',
            $member->email,
            $member->nameFirstLast(),
            'proctad_id',
            ['member_name' => $member->nameFirstLast(), 'proctad_id' => $member->proctad_id],
            $request->user(),
            [Attachment::fromData(fn () => $idCards->renderMember($member), "{$member->proctad_id}.pdf")->withMime('application/pdf')],
        );

        return $log->status === 'sent'
            ? back()->with('success', "PROCTAD ID emailed to {$member->email}.")
            : back()->with('error', "The PROCTAD ID was not sent: {$log->error_message}");
    }

    /**
     * Printable service-history report for one member (Phase 8 — derived,
     * not stored). A plain print-friendly Blade view rather than an Inertia
     * page, opened in a new tab with the browser's print dialog.
     */
    public function printServiceHistory(Member $member): View
    {
        Gate::authorize('view', $member);

        $member->load('fieldOffice:id,name,code', 'testingCenter:id,name', 'assignments.examination:id,title,exam_type_id,exam_date', 'assignments.fieldOffice:id,name');

        return view('members.service-history-print', [
            'member' => $member,
            'serviceHistory' => $member->assignments->sortByDesc(fn ($a) => $a->examination?->exam_date)->values(),
        ]);
    }

    public function exportServiceHistory(Member $member): BinaryFileResponse
    {
        Gate::authorize('view', $member);

        return Excel::download(
            new ServiceRecordsExport(memberId: $member->id),
            "service-history-{$member->proctad_id}.xlsx",
        );
    }

    public function edit(Request $request, Member $member): RedirectResponse
    {
        Gate::authorize('update', $member);

        return redirect()->route('members.index');
    }

    public function editData(Request $request, Member $member): JsonResponse
    {
        Gate::authorize('update', $member);

        return response()->json([
            'member' => $member->only([
                'id', 'proctad_id', 'first_name', 'middle_name', 'last_name', 'suffix',
                'sex', 'date_of_birth', 'email', 'mobile_number', 'agency', 'affiliations', 'position', 'field_office_id',
                'testing_center_id', 'status', 'disqualification_remarks',
            ]),
            'fieldOffices' => $this->assignableFieldOffices($request->user(), $member->field_office_id),
            'testingCenters' => $this->assignableTestingCenters($request->user(), $member->testing_center_id),
            'statuses' => $this->statusOptions(),
            // See create() — optional for employees, required for everyone else.
            'isEmployee' => (bool) $member->user?->role->isStaff(),
        ]);
    }

    public function update(UpdateMemberRequest $request, Member $member): RedirectResponse
    {
        Gate::authorize('update', $member);

        $validated = $this->withPhoto($request, $request->validated(), $member);

        if ($validated['status'] !== MemberStatus::Disqualified->value) {
            $validated['disqualification_remarks'] = null;
        }

        $member->update($validated);

        // Editing happens inside the detail modal, which can be open over either
        // the Members page or /users — see store() above.
        return back()->with('success', 'Member record updated.');
    }

    public function destroy(Member $member): RedirectResponse
    {
        Gate::authorize('delete', $member);

        $member->delete();

        return back()->with('success', "Member {$member->proctad_id} removed. The PROCTAD ID remains reserved.");
    }

    /**
     * Link an existing account by email, or create a member account.
     * The generated password is unusable until a reset flow ships;
     * members sign in with Google using the same email.
     */
    private function resolveAccount(array $validated): User
    {
        return User::firstOrCreate(['email' => $validated['email']], [
            'name' => PersonName::firstLast($validated['first_name'], $validated['middle_name'] ?? null, $validated['last_name'], $validated['suffix'] ?? null),
            'first_name' => $validated['first_name'],
            'middle_name' => $validated['middle_name'] ?? null,
            'last_name' => $validated['last_name'],
            'suffix' => $validated['suffix'] ?? null,
            'mobile_number' => $validated['mobile_number'],
            'password' => Str::password(32),
            'role' => UserRole::Member,
            'field_office_id' => $validated['field_office_id'],
        ]);
    }

    /**
     * Store a newly uploaded photo (replacing any previous file) and swap the
     * validated 'photo' file for its stored path.
     */
    private function withPhoto($request, array $validated, ?Member $member = null): array
    {
        unset($validated['photo']);

        if ($request->hasFile('photo')) {
            if ($member?->photo_path) {
                Storage::disk('local')->delete($member->photo_path);
            }
            $validated['photo_path'] = $request->file('photo')->store('member-photos', 'local');
        }

        return $validated;
    }

    public function photo(Member $member)
    {
        Gate::authorize('view', $member);

        abort_unless($member->photo_path && Storage::disk('local')->exists($member->photo_path), 404);

        // Served inline from the application's own origin, so an upload that is
        // a valid image *and* parses as HTML would run as this site if the
        // browser sniffed it. Laravel's `image` rule already excludes SVG;
        // these headers close the polyglot case, independently of the global
        // SecurityHeaders middleware, because a file response is exactly where
        // an accidental exemption would be most costly.
        return Storage::disk('local')->response($member->photo_path, headers: self::FILE_HEADERS);
    }

    public function downloadIdCard(Member $member, IdCardPdfService $service): HttpResponse
    {
        Gate::authorize('view', $member);

        return $this->pdfResponse($service->renderMember($member), "proctad-id-{$member->proctad_id}.pdf");
    }

    public function downloadIdCardBulk(Request $request, IdCardPdfService $service): HttpResponse|JsonResponse
    {
        Gate::authorize('viewAny', Member::class);

        // 'ids' must be required and bounded: an absent/empty list previously fell
        // through to "no whereIn", rendering an ID card for every member in the
        // registry in one synchronous request.
        //
        // Validated by hand rather than via $request->validate(): this endpoint is
        // called by fetch() expecting a PDF, not by Inertia. shouldRenderJsonWhen()
        // in bootstrap/app.php limits JSON error rendering to 'api/*', so a thrown
        // ValidationException would redirect — and fetch() follows the redirect to a
        // 200 HTML page, which the caller would happily save as a .pdf.
        $validator = Validator::make($request->all(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first('ids'),
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        // Authorized per row rather than via a scoped query: requesting a member
        // outside your field office should 403, not silently drop them from the PDF.
        $members = Member::query()
            ->whereIn('id', $validator->validated()['ids'])
            ->get()
            ->each(fn (Member $member) => Gate::authorize('view', $member));

        abort_if($members->isEmpty(), 404);

        return $this->pdfResponse($service->renderMembersBulk($members), 'proctad-ids-bulk.pdf');
    }

    private function pdfResponse(string $pdf, string $filename): HttpResponse
    {
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    private function assignableFieldOffices(User $user, ?int $currentId = null)
    {
        return FieldOffice::query()
            ->where(fn ($q) => $q->where('is_active', true)->when($currentId, fn ($q2) => $q2->orWhere('id', $currentId)))
            ->when($user->role->isFieldOfficeScoped(), fn ($q) => $q->whereIn('id', $user->scopedFieldOfficeIds()))
            ->orderBy('name')
            ->get(['id', 'name', 'code']);
    }

    /**
     * Testing centers this user may file a member under, tagged with the offices
     * that handle each so the form can narrow the list once an office is chosen.
     * The member's current center is always included, even if since deactivated,
     * so editing an existing record never silently moves them.
     */
    private function assignableTestingCenters(User $user, ?int $currentId = null)
    {
        return TestingCenter::query()
            ->where(fn ($q) => $q->where('is_active', true)->when($currentId, fn ($q2) => $q2->orWhere('id', $currentId)))
            ->when($user->role->isFieldOfficeScoped(), fn ($q) => $q->whereIn('id', $user->scopedTestingCenterIds()))
            ->with('fieldOffices:id')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (TestingCenter $center) => [
                'id' => $center->id,
                'name' => $center->name,
                'field_office_ids' => $center->fieldOffices->pluck('id'),
            ]);
    }

    private function statusOptions(): array
    {
        return collect(MemberStatus::cases())
            ->map(fn ($status) => ['value' => $status->value, 'label' => $status->label()])
            ->all();
    }

    private function presentForList(Member $member, ?PerformanceRatingCalculator $ratings = null): array
    {
        $lastServed = $member->relationLoaded('assignments') ? $member->lastServed() : null;

        $rating = $lastServed
            ? (($ratings?->computeFor($lastServed)['rating'] ?? null) ?? $lastServed->performance_rating)
            : null;
        $served = $member->relationLoaded('assignments')
            ? $member->assignments->whereNotNull('attendance_confirmed_at')
            : collect();
        $years = $served->map(fn ($a) => $a->examination?->exam_date?->year)->filter();

        return [
            'times_served' => $served->count(),
            'periods_of_service' => $years->isEmpty() ? null
                : ($years->min() === $years->max() ? (string) $years->min() : "{$years->min()} – {$years->max()}"),
            'rating_label' => $rating?->label(),
            'rating_variant' => $rating?->badgeVariant(),
            'affiliations' => $member->affiliations,
            'last_served' => $lastServed ? [
                'title' => $lastServed->examination?->title,
                'date' => $lastServed->examination?->exam_date?->format('M d, Y'),
            ] : null,
            'id' => $member->id,
            'proctad_id' => $member->proctad_id,
            'name' => $member->name,
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'mobile_number' => $member->mobile_number,
            // The Commission's own name was typed in several casings; show one.
            'agency' => strcasecmp(trim((string) $member->agency), Member::CSC_AGENCY) === 0
                ? Member::CSC_AGENCY
                : $member->agency,
            'field_office' => $member->fieldOffice?->only('id', 'name', 'code'),
            'testing_center' => $member->testingCenter?->only('id', 'name'),
            // Serves anywhere in Region VIII, so a blank center is not "unplaced".
            'region_wide' => $member->isRegionWide(),
            // A CSC employee (signs in through IMIS) versus an external test
            // administrator (Google sign-in, their own agency).
            'is_csc' => $member->isCommissionEmployee(),
            'photo_url' => $member->user?->google_avatar,
            // Surfaces the members left unplaced by the testing-center backfill:
            // their office handles several centers, so no center could be
            // derived and staff have to choose one.
            //
            // Employees are excluded — not only the region-wide ones. A field
            // office employee serves the centers their office covers, so a blank
            // is the normal state for them too, and the field is optional for
            // both (StoreMemberRequest). Flagging it asked staff to fix
            // something that was not broken.
            //
            // Nor is any Commission employee, whatever their role: the `member`
            // role is IMIS's grant to a CSC RO VIII employee who proctors, so
            // keying this on staff roles alone flagged exactly the people it
            // was meant to leave out, region-wide ones included.
            'needs_testing_center' => $member->testing_center_id === null
                && ! $member->isRegionWide()
                && ! $member->isCommissionEmployee(),
            'status' => $member->status->value,
            'status_label' => $member->status->label(),
            'status_variant' => $member->status->badgeVariant(),
        ];
    }
}
