<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /** Accounts one address can create per hour. */
    private const SIGNUPS_PER_HOUR = 5;

    /**
     * Display the registration view.
     */
    public function create(): View
    {
        if (! config('app.registration_enabled')) {
            return view('auth.registration-closed');
        }

        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse|Response
    {
        if (! config('app.registration_enabled')) {
            return response()->view('auth.registration-closed', status: 403);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $this->countSignup($request);

        // Only a bot fills in the hidden field. It gets the same answer as a real
        // signup, so nothing tells it to try something else.
        if ($request->filled('contact_reason')) {
            return redirect(route('dashboard', absolute: false));
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'timezone' => $this->detectedTimezone($request),
        ]);

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }

    /**
     * Counted after validation, so a taken email or a short password doesn't use
     * up the hour's signups. The route's throttle:register separately caps
     * attempts of any kind.
     */
    private function countSignup(Request $request): void
    {
        $key = 'signup:'.$request->ip();

        if (RateLimiter::hit($key, 3600) > self::SIGNUPS_PER_HOUR) {
            abort(429, headers: ['Retry-After' => RateLimiter::availableIn($key)]);
        }
    }

    /**
     * The zone the browser reported, or null (the app default) when it's missing
     * or unknown. The person never sees this field, so a bad value must not
     * block signup; they can set it on their profile.
     */
    private function detectedTimezone(Request $request): ?string
    {
        $valid = Validator::make($request->only('timezone'), [
            'timezone' => ['required', 'string', 'timezone:all_with_bc'],
        ])->passes();

        return $valid ? $request->input('timezone') : null;
    }
}
