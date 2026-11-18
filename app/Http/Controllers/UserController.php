<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\TestingCenter;
use App\Models\User;
use App\Services\ImisAccounts;
use App\Services\ImisDirectory;
use App\Services\ImisMemberRegistrar;
use App\Services\ImisSync;
use App\Support\PersonName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    /**
     * Staff accounts and test administrators live in the same table but are not
     * the same thing to administer: staff have a role and a field office, test
     * administrators have a registry record and a testing center. A single list
     * could only show the columns they share — which is why the Field Office
     * column read "—" for every member account, and why filtering by any office
     * hid all of them. So the page is two tabs, and each queries and presents
     * only what its own tab can display.
     *
     * The tabs are two hats, not two populations: Commission staff can hold an
     * accreditation too (see App\Support\Workspace — the switcher exists exactly
     * for them), so a Field Office Staff who proctors belongs on both tabs and
     * appears on both. Membership of the administrators tab is therefore the
     * registry record, never `role`.
     */
    public function index(Request $request, ImisDirectory $directory): Response
    {
        Gate::authorize('viewAny', User::class);

        $tab = $this->tab($request);

        /*
         * Staff are managed in IMIS, so the staff tab lists IMIS's own people —
         * including those who have never opened PROCTAD and so have no local row
         * yet. `null` means the directory could not be used; the tab then falls
         * back to the local accounts and says so.
         */
        $imisStaff = $directory->staff($request->boolean('refresh'));
        $directoryDown = $directory->enabled() && $imisStaff === null;
        // The merged list is needed for the tab badge on either tab (cached
        // IMIS call, one local query); only the staff tab pages through it.
        $imisRows = $imisStaff !== null ? $this->imisRows($imisStaff) : null;
        // Employees IMIS has cleared as test administrators who have no PROCTAD account yet.
        $imisMembers = $directory->members();
        $pending = $imisMembers !== null ? $this->pendingMembers($imisMembers) : null;
        $viewingPending = $tab === 'members' && $pending !== null && $request->string('linked')->value() === 'pending';

        $users = $viewingPending ? $this->imisPage($request, $pending) : ($imisRows !== null && $tab === 'staff' ? $this->imisPage($request, $imisRows) : User::query()
            ->with([
                'fieldOffice:id,name,code',
                // Loaded on both tabs: a staff account that also holds an
                // accreditation says so on the staff tab, and links through.
                'member:id,user_id,proctad_id,status,testing_center_id',
                'member.testingCenter:id,name',
            ])
            ->when(
                $tab === 'members',
                fn ($q) => $q->where(fn ($q) => $q
                    ->whereHas('member')
                    // Members whose account exists but whose registry record does
                    // not yet — the cleanup queue below filters down to these.
                    ->orWhere('role', UserRole::Member)),
                fn ($q) => $q->whereNot('role', UserRole::Member),
            )
            ->when($request->filled('search'), function ($q) use ($request) {
                $term = $request->string('search')->trim();
                $q->where(fn ($q) => $q
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    ->orWhere('username', 'like', "%{$term}%"));
            })
            // Role and field office describe a staff posting; testing center and
            // the registry link describe a test administrator. Each set is bound
            // to its own tab so the two can never contradict each other — asking
            // for role=fo_admin among the members returned nothing, silently.
            ->when($tab === 'staff', fn ($q) => $q
                ->when($request->filled('role'), fn ($q) => $q->where('role', $request->string('role')))
                ->when($request->filled('field_office_id'), fn ($q) => $q->where('field_office_id', $request->integer('field_office_id'))))
            ->when($tab === 'members', fn ($q) => $q
                ->when($request->filled('testing_center_id'), fn ($q) => $q->whereHas(
                    'member',
                    fn ($m) => $m->where('testing_center_id', $request->integer('testing_center_id')),
                ))
                // Registration creates the account and the registry record in one
                // transaction (RegisteredUserController::store), so an unlinked
                // member account can only come from legacy data or an account
                // predating that change. It is a cleanup queue, not intake.
                //
                // ->value() matters: string() returns a Stringable, and an object
                // is never === a string, so this condition was always false and
                // the filter silently did nothing.
                ->when($request->string('linked')->value() === 'unlinked', fn ($q) => $q->whereDoesntHave('member')))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (User $user) => $this->present($user)));

        $staffCount = $imisRows !== null
            ? $imisRows->count()
            : User::whereNot('role', UserRole::Member)->count();

        // Hidden field offices already assigned to a user must still appear in
        // the create/edit forms so an existing assignment doesn't silently blank out.
        $referencedIds = User::whereNotNull('field_office_id')->distinct()->pluck('field_office_id');

        return Inertia::render('Settings/Users/Index', [
            'users' => $users,
            'tab' => $tab,
            // 'imis' = the staff tab is IMIS's list; 'local' = this app's own rows.
            'source' => $imisStaff !== null && $tab === 'staff' ? 'imis' : 'local',
            'directoryDown' => $directoryDown,
            'imisPortalUrl' => $this->imisPortalUrl(),
            // When the hub was last synced, by whom, and — just after a sync —
            // what it changed.
            'imisSync' => $directory->enabled() ? [
                'last' => Cache::get(ImisSync::LAST_RUN_KEY),
                'changes' => $request->session()->get('imisSyncChanges', []),
            ] : null,
            'filters' => $request->only('search', 'role', 'field_office_id', 'testing_center_id', 'linked'),
            'roles' => $this->roleOptions(),
            // Members reach the registry by self-registering, which creates the
            // account for them; an admin-created "member" would be an account
            // with no registry record — the very state the cleanup queue exists
            // to drain. So only staff roles can be created here.
            'creatableRoles' => $this->roleOptions(staffOnly: true),
            'fieldOffices' => FieldOffice::orderBy('name')->get(['id', 'name', 'code']),
            'assignableFieldOffices' => FieldOffice::query()
                ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $referencedIds))
                ->orderBy('name')
                ->get(['id', 'name', 'code']),
            'testingCenters' => TestingCenter::orderBy('name')->get(['id', 'name']),
            'counts' => [
                'staff' => $staffCount,
                // Deliberately overlaps `staff`: dual-hat accounts are counted
                // under both hats because they are administered under both.
                'members' => User::where(fn ($q) => $q
                    ->whereHas('member')
                    ->orWhere('role', UserRole::Member))->count(),
                'unlinked' => User::where('role', UserRole::Member)->whereDoesntHave('member')->count(),
                'pending' => $pending?->count() ?? 0,
            ],
            'can' => [
                'create' => $request->user()->can('create', User::class),
                // Whether to offer "Register as test administrator" on a staff
                // row. Separate ability, separate page: the record is created on
                // /members, this only links across to it.
                'registerMember' => $request->user()->can('create', Member::class),
            ],
        ]);
    }

    /** @return 'staff'|'members' */
    private function tab(Request $request): string
    {
        return $request->string('tab')->value() === 'members' ? 'members' : 'staff';
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', User::class);

        // With IMIS sign-in on, staff come from IMIS and get their stub here on
        // first sign-in; an account made by hand could never sign in.
        abort_if(filled(config('services.imis.sso_url')), 422, 'Staff accounts are added in IMIS.');

        $validated = $request->validate([
            ...$this->nameRules(),
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'username' => ['nullable', 'string', 'max:64', 'unique:users,username'],
            'role' => ['required', Rule::enum(UserRole::class)->except(UserRole::Member)],
            'field_office_id' => $this->fieldOfficeRules($request),
        ]);

        $user = User::create([
            ...$validated,
            'name' => $this->displayName($validated),
            'password' => Str::password(32),
            'must_change_password' => true,
            'is_active' => true,
        ]);

        Password::sendResetLink($user->only('email'));

        return back()->with('success', "{$user->name} added. A password setup link has been emailed to {$user->email}.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('update', $user);

        // Name, role and office are rewritten from IMIS on every sign-in, so an
        // edit here would silently revert. Whether the account may sign in here
        // is the one thing PROCTAD still decides (ImisSsoController honours it).
        if ($user->isImisManaged()) {
            $managed = $request->validate(['is_active' => ['required', 'boolean']]);

            abort_if($user->id === $request->user()->id && ! $managed['is_active'], 422, 'You cannot deactivate your own account.');

            $user->update($managed);

            return back()->with('success', $user->name.($managed['is_active'] ? ' reactivated.' : ' deactivated. They can no longer sign in to PROCTAD.'));
        }

        // Role stays editable here, including on a member account: a test
        // administrator who joins the Commission is promoted through this form,
        // and that is the only route for it. What the *form* offers differs by
        // tab — a member's testing center and agency belong to their registry
        // record, not here — but the endpoint keeps accepting the full set.
        $validated = $request->validate([
            ...$this->nameRules(),
            'role' => ['required', Rule::enum(UserRole::class)],
            'field_office_id' => $this->fieldOfficeRules($request),
            'is_active' => ['required', 'boolean'],
        ]);

        abort_if(
            $user->id === $request->user()->id && ! $validated['is_active'],
            422,
            'You cannot deactivate your own account.',
        );

        // The display name is derived, never edited directly, so that the one
        // shown in listings can never drift from the parts it is built from.
        $user->update([...$validated, 'name' => $this->displayName($validated)]);

        return back()->with('success', "{$user->name} updated.");
    }

    /**
     * Email and username are deliberately not editable here. Both are login
     * identifiers, and the email is also the password-reset destination and the
     * key that links a member account to its PROCTAD registry record — changing
     * one in passing is how an account quietly becomes unreachable.
     *
     * @return array<string, list<string>>
     */
    private function nameRules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * Register a Commission employee as a test administrator straight from
     * IMIS — the Users page's "Register as test administrator" for anyone IMIS
     * lists. IMIS holds everything the record needs, so there is no form to
     * fill: their account is found or created as at sign-in (ImisAccounts),
     * and the record is made, or an existing one adopted, from their IMIS
     * details (ImisMemberRegistrar). Their next IMIS sign-in keeps it current.
     */
    public function registerImisMember(
        Request $request,
        int $imisId,
        ImisDirectory $directory,
        ImisAccounts $accounts,
        ImisMemberRegistrar $registrar,
    ): RedirectResponse {
        Gate::authorize('create', Member::class);

        $person = $directory->person($imisId);

        if ($person === null) {
            return back()->with('error', 'IMIS could not be reached, or no longer lists this person with a PROCTAD role.');
        }

        $role = UserRole::tryFrom((string) ($person['role_code'] ?? ''));

        if ($role === null) {
            return back()->with('error', 'This person holds a PROCTAD role in IMIS that PROCTAD does not recognise.');
        }

        $office = $accounts->fieldOffice($person);
        $admin = $request->user();

        // As StoreMemberRequest's office rule: field-office staff register
        // employees within their own jurisdiction only.
        if ($admin->role->isFieldOfficeScoped() && ! in_array($office?->id, $admin->scopedFieldOfficeIds(), true)) {
            return back()->with('error', 'You can only register employees within your own jurisdiction.');
        }

        $user = $accounts->find($person, $role);

        if ($user === false) {
            return back()->with('error', 'This person\'s username or email belongs to another PROCTAD account. Resolve that account first.');
        }

        if ($user === null) {
            $user = $accounts->fill(null, $person, $role, $office);
            $user->save();
        }

        if ($user->member()->exists()) {
            return back()->with('success', "{$user->name} is already a registered test administrator.");
        }

        $member = $registrar->registerEmployee($user, $person);

        if ($member === null) {
            return back()->with('error', "{$user->name} could not be registered automatically: they match more than one existing PROCTAD record by name. Link the right record from the Members page.");
        }

        return back()->with('success', "{$member->name} is registered as a test administrator ({$member->proctad_id}), with their details from IMIS.");
    }

    /**
     * "Sync from IMIS": pull the latest from the hub now — every employee's
     * account and test-administrator record — rather than waiting for the
     * nightly run or each person's next sign-in. One run at a time.
     */
    public function syncImis(Request $request, ImisSync $sync): RedirectResponse
    {
        $lock = Cache::lock('imis.sync.running', 600);

        if (! $lock->get()) {
            return back()->with('error', 'A sync from IMIS is already running. Try again in a minute.');
        }

        try {
            // One lookup per person: allow for a large directory.
            set_time_limit(300);
            $result = $sync->run(by: $request->user());
        } finally {
            $lock->release();
        }

        if ($result === null) {
            return back()->with('error', 'IMIS could not be reached. Nothing was changed — try again shortly.');
        }

        $message = "Synced from IMIS: {$result['updated']} record(s) updated, {$result['unchanged']} already current.";
        if ($result['clashes'] > 0) {
            $message .= " {$result['clashes']} account(s) could not be matched safely and were left alone.";
        }

        return redirect()->route('users.index', $request->only('tab'))
            ->with('success', $message)
            ->with('imisSyncChanges', array_slice($result['changes'], 0, 50));
    }

    /** @param  array<string, mixed>  $parts */
    private function displayName(array $parts): string
    {
        return PersonName::firstLast($parts['first_name'], $parts['middle_name'] ?? null, $parts['last_name'], $parts['suffix'] ?? null);
    }

    /**
     * The office is optional in general but required for Field Office roles:
     * their whole jurisdiction is derived from it (User::scopedTestingCenterIds
     * returns nothing without one), so an FO Admin saved with no office can see
     * no records at all. Region-wide roles get their reach from the role itself
     * and may legitimately have none.
     *
     * @return list<mixed>
     */
    private function fieldOfficeRules(Request $request): array
    {
        return [
            Rule::requiredIf(
                fn () => UserRole::tryFrom((string) $request->input('role'))?->isFieldOfficeScoped() ?? false
            ),
            'nullable',
            'exists:field_offices,id',
        ];
    }

    /**
     * Admin-initiated password reset: emails the same signed reset link the
     * user could request themselves, without ever exposing a generated
     * password to the admin.
     */
    public function sendPasswordReset(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('update', $user);

        abort_if($user->isImisManaged(), 422, 'This person signs in through IMIS and has no PROCTAD password.');

        Password::sendResetLink($user->only('email'));

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'password_reset_sent',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'field_office_id' => $user->field_office_id,
            'changes' => ['sent_by' => $request->user()->id],
        ]);

        return back()->with('success', "Password reset link sent to {$user->email}.");
    }

    private function roleOptions(bool $staffOnly = false): array
    {
        return collect(UserRole::cases())
            ->when($staffOnly, fn ($roles) => $roles->filter(fn (UserRole $role) => $role->isStaff()))
            ->map(fn ($role) => ['value' => $role->value, 'label' => $role->label()])
            ->values()
            ->all();
    }

    /**
     * One row per IMIS staff member, joined to the local stub (by IMIS id, else
     * by username/email for a stub IMIS has not linked yet), plus any local
     * staff account IMIS does not know — the break-glass Super Administrator
     * above all — so nothing that can sign in disappears from the page.
     *
     * @param  Collection<int, array<string, mixed>>  $imisStaff
     * @return Collection<int, array<string, mixed>>
     */
    private function imisRows(Collection $imisStaff): Collection
    {
        $with = ['fieldOffice:id,name,code', 'member:id,user_id,proctad_id,status,testing_center_id', 'member.testingCenter:id,name'];

        $local = User::with($with)
            ->where(fn ($q) => $q->whereNot('role', UserRole::Member)->orWhereNotNull('imis_user_id'))
            ->get();

        $byImis = $local->whereNotNull('imis_user_id')->keyBy('imis_user_id');
        $byName = $local->whereNull('imis_user_id')->keyBy(fn (User $u) => mb_strtolower((string) $u->username));
        $byEmail = $local->whereNull('imis_user_id')->keyBy(fn (User $u) => mb_strtolower($u->email));

        $offices = FieldOffice::get(['id', 'name', 'code', 'imis_code', 'is_regional']);
        $regional = $offices->firstWhere('is_regional', true);

        $matched = [];

        $rows = $imisStaff->map(function (array $person) use ($byImis, $byName, $byEmail, $offices, $regional, &$matched) {
            $user = $byImis->get($person['imis_id'])
                ?? $byName->get(mb_strtolower($person['username']))
                ?? $byEmail->get($person['email']);

            if ($user) {
                $matched[$user->id] = true;
            }

            $office = match ($person['office_type']) {
                'regional_support_unit' => $regional,
                'field_office', 'satellite_office' => $offices->firstWhere('imis_code', $person['office_code']),
                default => null,
            };

            $role = $person['role'];

            return [
                'key' => 'imis-'.$person['imis_id'],
                'id' => $user?->id,
                'imis_id' => $person['imis_id'],
                'source' => 'imis',
                'managed' => true,
                'name' => $person['name'],
                'first_name' => $person['first_name'],
                'middle_name' => $person['middle_name'],
                'last_name' => $person['last_name'],
                'suffix' => null,
                'email' => $person['email'],
                'username' => $person['username'],
                'position' => $person['position'],
                'photo_url' => $person['photo_url'],
                'role' => $role->value,
                'role_label' => $role->label(),
                'field_office' => $office?->only('id', 'name', 'code'),
                // The IMIS unit's own name, for people whose unit has no PROCTAD office.
                'office_label' => $office?->name ?? $person['office_name'],
                // IMIS lists only people who may sign in; a local deactivation is
                // the only way this app turns one away.
                'is_active' => $user?->is_active ?? true,
                'signed_in' => $user !== null,
                // A Field Office role whose IMIS unit matches no PROCTAD office is
                // refused at sign-in (ImisSsoController); say so before they try.
                'office_unmapped' => $role->isFieldOfficeScoped() && $office === null,
                'must_change_password' => false,
                'last_login_at' => $user?->last_login_at?->format('M d, Y H:i'),
                'has_member_record' => null,
                'member' => $user ? $this->presentMember($user) : null,
            ];
        });

        $localOnly = $local
            ->reject(fn (User $u) => isset($matched[$u->id]) || $u->role === UserRole::Member || $u->imis_user_id !== null)
            ->map(fn (User $u) => $this->present($u) + ['imis_id' => null, 'source' => 'local']);

        return $rows->concat($localOnly)->values();
    }

    /**
     * IMIS's test administrators who have no local account yet — the ones who
     * have not opened PROCTAD. Matched to local accounts the same way as staff
     * (IMIS id, else username/email), so signing in moves them off this list.
     *
     * @param  Collection<int, array<string, mixed>>  $imisMembers
     * @return Collection<int, array<string, mixed>>
     */
    private function pendingMembers(Collection $imisMembers): Collection
    {
        $ids = $imisMembers->pluck('imis_id')->all();
        $usernames = $imisMembers->pluck('username')->map(fn ($v) => mb_strtolower($v))->all();
        $emails = $imisMembers->pluck('email')->filter()->all();

        $local = User::query()
            ->whereIn('imis_user_id', $ids)
            ->orWhereIn(DB::raw('LOWER(username)'), $usernames)
            ->orWhereIn(DB::raw('LOWER(email)'), $emails)
            ->get(['imis_user_id', 'username', 'email']);

        $haveId = $local->pluck('imis_user_id')->filter()->flip();
        $haveName = $local->pluck('username')->map(fn ($v) => mb_strtolower((string) $v))->flip();
        $haveEmail = $local->pluck('email')->map(fn ($v) => mb_strtolower((string) $v))->flip();

        return $imisMembers
            ->reject(fn (array $p) => $haveId->has($p['imis_id']) || $haveName->has(mb_strtolower($p['username'])) || $haveEmail->has($p['email']))
            ->map(fn (array $p) => [
                'key' => 'imis-'.$p['imis_id'],
                'id' => null,
                'imis_id' => $p['imis_id'],
                'source' => 'imis',
                'managed' => true,
                'name' => $p['name'],
                'first_name' => $p['first_name'],
                'middle_name' => $p['middle_name'],
                'last_name' => $p['last_name'],
                'suffix' => null,
                'email' => $p['email'],
                'username' => $p['username'],
                'position' => $p['position'],
                'photo_url' => $p['photo_url'],
                'role' => UserRole::Member->value,
                'role_label' => UserRole::Member->label(),
                'field_office' => null,
                'office_label' => $p['office_name'],
                // A regional-office unit maps to the regional office at sign-in
                // (ImisSsoController::fieldOffice), which is what makes a member
                // assignable anywhere in the region. A field-office placement
                // confines them to their office's centers.
                'region_wide' => $p['office_type'] === 'regional_support_unit',
                'is_active' => true,
                'signed_in' => false,
                'must_change_password' => false,
                'last_login_at' => null,
                'has_member_record' => null,
                'member' => null,
            ])
            ->values();
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    private function imisPage(Request $request, Collection $rows): LengthAwarePaginator
    {
        $term = mb_strtolower($request->string('search')->trim()->value());
        $role = $request->string('role')->value();
        $office = $request->integer('field_office_id');

        $filtered = $rows
            ->when($term !== '', fn ($c) => $c->filter(fn (array $r) => str_contains(
                mb_strtolower(implode(' ', [$r['name'], $r['email'], $r['username'], $r['position'] ?? ''])),
                $term,
            )))
            ->when($role !== '', fn ($c) => $c->where('role', $role))
            ->when($office > 0, fn ($c) => $c->filter(fn (array $r) => ($r['field_office']['id'] ?? null) === $office))
            ->values();

        $page = max(1, $request->integer('page', 1));

        return new LengthAwarePaginator(
            $filtered->forPage($page, 15)->values(),
            $filtered->count(),
            15,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    /** Where "Open in IMIS" goes: the configured portal, else the SSO host's root. */
    private function imisPortalUrl(): ?string
    {
        if ($url = config('services.imis.portal_url')) {
            return $url;
        }

        $sso = parse_url((string) config('services.imis.sso_url'));

        return isset($sso['scheme'], $sso['host'])
            ? $sso['scheme'].'://'.$sso['host'].(isset($sso['port']) ? ':'.$sso['port'] : '')
            : null;
    }

    private function presentMember(User $user): ?array
    {
        return $user->member ? [
            'id' => $user->member->id,
            'proctad_id' => $user->member->proctad_id,
            'status' => $user->member->status->value,
            'status_label' => $user->member->status->label(),
            'testing_center' => $user->member->testingCenter?->only('id', 'name'),
        ] : null;
    }

    private function present(User $user): array
    {
        return [
            'key' => 'local-'.$user->id,
            // Assignable anywhere in Region VIII (see Member::isRegionWide).
            'region_wide' => $user->role->isRegionWide() || (bool) $user->fieldOffice?->is_regional,
            // True when IMIS owns name/role/office; the page then offers only
            // activate/deactivate (see update()).
            'managed' => $user->isImisManaged(),
            // Linked to IMIS: registering them as a test administrator takes
            // everything from there, with no form (registerImisMember).
            'imis_id' => $user->imis_user_id,
            'position' => null,
            'photo_url' => $user->google_avatar,
            'office_label' => $user->fieldOffice?->name,
            'signed_in' => true,
            'id' => $user->id,
            'name' => $user->name,
            'first_name' => $user->first_name,
            'middle_name' => $user->middle_name,
            'last_name' => $user->last_name,
            'suffix' => $user->suffix,
            'email' => $user->email,
            'username' => $user->username,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'field_office' => $user->fieldOffice?->only('id', 'name', 'code'),
            'is_active' => $user->is_active,
            'must_change_password' => $user->must_change_password,
            'last_login_at' => $user->last_login_at?->format('M d, Y H:i'),
            // Only meaningful for role === member — whether a PROCTAD registry
            // record has been linked yet (see MemberController::resolveAccount()).
            'has_member_record' => $user->role === UserRole::Member ? $user->member !== null : null,
            // The registry side of the account, present on either tab because
            // staff can hold an accreditation as well. Deliberately shallow:
            // this page answers "can they sign in, and who are they", while the
            // member record itself — eligibility, assignments, history — stays
            // on /members.
            'member' => $user->member ? [
                'id' => $user->member->id,
                'proctad_id' => $user->member->proctad_id,
                'status' => $user->member->status->value,
                'status_label' => $user->member->status->label(),
                'testing_center' => $user->member->testingCenter?->only('id', 'name'),
            ] : null,
        ];
    }
}
