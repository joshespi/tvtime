<?php

namespace App\Http\Controllers;

use App\Support\MediaType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RecommendationController extends Controller
{
    /** Marks a recommended title "not interested" so it stops being suggested. */
    public function dismiss(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::enum(MediaType::class)],
            'tmdb_id' => ['required', 'integer', 'min:1'],
        ]);

        $request->user()->dismissedRecommendations()->firstOrCreate($validated);

        // The dashboard shelf submits this via fetch and just drops the card;
        // the plain form post (no JS) still redirects back with a flash.
        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return back()->with('status', "Got it, that won't be suggested again.");
    }
}
