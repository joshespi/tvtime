<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\View\View;

/** The unsubscribe link in alert emails. Used signed out; the route checks the signature. */
class UnsubscribeController extends Controller
{
    /** Changes nothing, so a mail scanner following the link can't unsubscribe anyone. */
    public function show(User $user): View
    {
        return view('unsubscribe', ['done' => false]);
    }

    /** Answers with a page rather than a redirect, which RFC 8058 forbids for one-click. */
    public function store(User $user): View
    {
        $user->update(['email_alerts_enabled' => false]);

        return view('unsubscribe', ['done' => true]);
    }
}
