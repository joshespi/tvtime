<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Support\UserClock;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request, UserClock $clock): View
    {
        $currentTimezone = $clock->timezone();

        return view('profile.edit', [
            'user' => $request->user(),
            'currentTimezone' => $currentTimezone,
            // The current zone may be an older alias that the standard list leaves
            // out; without it the select would silently save the first option.
            'timezones' => collect(DateTimeZone::listIdentifiers())->push($currentTimezone)->unique()->sort()->values(),
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user()->fill($request->validated());

        // A new address hasn't been shown to be theirs yet.
        $emailChanged = $user->isDirty('email');

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        return redirect()->route('profile.edit')->with('status', 'profile-updated');
    }

    public function updateRecommendations(Request $request): RedirectResponse
    {
        $request->user()->update([
            'recommendations_enabled' => $request->boolean('recommendations_enabled'),
        ]);

        return redirect()->route('profile.edit')->with('status', 'recommendations-updated');
    }

    public function updateNotifications(Request $request): RedirectResponse
    {
        $request->user()->update([
            'email_alerts_enabled' => $request->boolean('email_alerts_enabled'),
            'push_alerts_enabled' => $request->boolean('push_alerts_enabled'),
        ]);

        return redirect()->route('profile.edit')->with('status', 'notifications-updated');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
