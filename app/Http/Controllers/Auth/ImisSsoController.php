<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ImisAccounts;
use App\Services\ImisMemberRegistrar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Signs staff in from the IMIS portal. IMIS sends the browser here with a
 * one-time `?sso_token=`; this redeems it server-to-server at IMIS, which says
 * who it was issued for, what role they hold in PROCTAD (`role_code`, a
 * UserRole value) and which organizational unit they belong to.
 *
 * IMIS is the only place staff are managed: the account here is a stub that
 * only records who did what. It is linked by `imis_user_id`, created on first
 * sign-in, and its name, role and field office are rewritten from IMIS on
 * every sign-in. People linked to IMIS have no PROCTAD password or Google
 * sign-in. IMIS can also grant the `member` role (CSC employees who serve as
 * test administrators); external members are not in IMIS and sign in with Google.
 */
class ImisSsoController extends Controller
{
    /**
     * Where IMIS sends the browser. Shows the "signing you in" splash straight
     * away; the page then posts the token back to store() while it stays up, so
     * the person is not left on a blank tab during the round trip to IMIS.
     */
    public function show(Request $request): Response|RedirectResponse
    {
        $token = $request->query('sso_token');

        // Already signed in and no new token: nothing to do. A token is a new IMIS
        // sign-in, which store() lets replace the session the browser still holds.
        if (Auth::check() && ! (is_string($token) && $token !== '')) {
            return redirect()->route('dashboard');
        }

        if (! config('services.imis.sso_url') || ! is_string($token) || $token === '') {
            return $this->refuse('Single sign-on is not available. Please sign in below.');
        }

        return Inertia::render('Auth/ImisSso', ['token' => $token]);
    }

    public function store(Request $request): RedirectResponse
    {
        // A token from IMIS is a new sign-in: whoever's session the browser still
        // holds (one IMIS could not end, say) must not stay signed in as them.
        if (Auth::check()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        $url = config('services.imis.sso_url');
        $token = $request->input('sso_token');

        if (! $url || ! is_string($token) || $token === '') {
            return $this->refuse('Single sign-on is not available. Please sign in below.');
        }

        try {
            $response = Http::asForm()->timeout(10)->post($url, [
                'token' => $token,
                'audience' => config('services.imis.audience'),
            ]);
        } catch (Throwable $e) {
            Log::warning('IMIS sign-in failed', ['message' => $e->getMessage()]);

            return $this->refuse('IMIS could not be reached. Please sign in below.');
        }

        $imis = $response->successful() && $response->json('success') === true ? $response->json('user') : null;

        if (! is_array($imis) || ! is_int($imis['id'] ?? null) || ! is_string($imis['username'] ?? null)) {
            return $this->refuse('Your IMIS sign-in could not be used here. Please sign in below.');
        }

        $role = UserRole::tryFrom((string) ($imis['role_code'] ?? ''));

        if ($role === null) {
            return $this->refuse('You have not been given a ProCTAD role in IMIS. Please contact your administrator.');
        }

        $accounts = app(ImisAccounts::class);

        $office = $accounts->fieldOffice($imis);

        if ($role->isFieldOfficeScoped() && $office === null) {
            return $this->refuse('Your IMIS office does not match a ProCTAD field office. Please contact your administrator.');
        }

        $user = $accounts->find($imis, $role);

        if ($user === false) {
            return $this->refuse('Your account clashes with an existing ProCTAD account. Please contact your administrator.');
        }

        if ($user && (! $user->is_active || $user->locked_until?->isFuture())) {
            return $this->refuse('This account cannot sign in at the moment. Please contact your administrator.');
        }

        $user = $accounts->fill($user ?: null, $imis, $role, $office);
        $user->forceFill(['last_login_at' => now()]);

        $user->save();

        // IMIS clears CSC RO VIII employees as test administrators with the
        // `member` role; their registry record is made here, not by an admin.
        app(ImisMemberRegistrar::class)->register($user, $imis);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'login',
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'field_office_id' => $user->field_office_id,
            'changes' => ['ip' => $request->ip(), 'method' => 'imis'],
        ]);

        Auth::login($user);
        $request->session()->regenerate();

        // So signing out of IMIS can end this session (ImisSsoLogoutController).
        if (is_string($imis['sid'] ?? null) && strlen($imis['sid']) === 64) {
            try {
                DB::table('imis_sessions')->insert([
                    'sid_hash' => hash('sha256', $imis['sid']),
                    'session_id' => $request->session()->getId(),
                    'created_at' => now(),
                ]);
            } catch (Throwable $e) {
                // Only the sign-out link is lost; the person still signs in.
                Log::warning('IMIS session could not be recorded', ['message' => $e->getMessage()]);
            }
        }

        return redirect()->intended(route('dashboard'));
    }

    private function refuse(string $message): RedirectResponse
    {
        return redirect()->route('login')->with('error', $message);
    }
}
