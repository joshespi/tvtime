<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\Movie;
use App\Support\UserClock;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class CalendarController extends Controller
{
    /**
     * Month-grid of episode air dates and movie release dates across everything
     * tracked, regardless of whether it's been watched — "what's coming up"
     * doesn't care what's already watched. Shows the user has paused or dropped
     * are left out entirely, though: they've said they aren't following those.
     */
    public function __invoke(Request $request, UserClock $clock): View
    {
        $today = $clock->today();
        $monthParam = $request->string('month')->toString();
        $anchor = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $monthParam)
            ? Carbon::createFromFormat('Y-m-d', "{$monthParam}-01")->startOfMonth()
            : $today->copy()->startOfMonth();

        // $anchor is already start-of-month on both branches above, so it doubles
        // as the range start.
        $end = $anchor->copy()->endOfMonth();

        // The grid shows a few days from the adjacent months to fill out whole
        // weeks — computed first so the queries can cover that same range
        // instead of just the calendar month, which silently dropped anything
        // airing on a leading/trailing grid day.
        $gridStart = $anchor->copy()->startOfWeek(Carbon::SUNDAY);
        $gridEnd = $end->copy()->endOfWeek(Carbon::SUNDAY);

        // IN over the user's own ids rather than whereHas() through show.userShows,
        // so the episode query stays an index range on (air_date, show_id) instead
        // of a nested EXISTS per catalog episode.
        $episodesByDate = Episode::query()
            ->airingBetween($gridStart, $gridEnd)
            ->whereIn('show_id', $request->user()->shows()->active()->select('show_id'))
            ->select(['id', 'show_id', 'season', 'episode_number', 'air_date'])
            ->with('show:id,title')
            ->get()
            ->groupBy(fn (Episode $episode) => $episode->air_date->toDateString());

        $moviesByDate = Movie::query()
            ->releasingBetween($gridStart, $gridEnd)
            ->select(['id', 'tmdb_id', 'title', 'release_date'])
            ->whereIn('id', $request->user()->movies()->select('movie_id'))
            ->get()
            ->groupBy(fn (Movie $movie) => $movie->release_date->toDateString());

        // One chip list per day, episodes first, so the agenda and the grid
        // render the same entries through <x-calendar-chip>.
        $days = collect(CarbonPeriod::create($gridStart, $gridEnd))->map(fn (CarbonInterface $day) => [
            'date' => $day,
            'inMonth' => $day->month === $anchor->month,
            'isToday' => $day->isSameDay($today),
            'entries' => $episodesByDate->get($day->toDateString(), collect())
                ->map(fn (Episode $episode) => [
                    'type' => 'show',
                    'title' => $episode->show->title,
                    'code' => $episode->code(),
                    'url' => $episode->show->detailUrl(),
                ])
                ->concat($moviesByDate->get($day->toDateString(), collect())->map(fn (Movie $movie) => [
                    'type' => 'movie',
                    'title' => $movie->title,
                    'code' => null,
                    'url' => $movie->detailUrl(),
                ]))
                ->values(),
        ]);

        return view('calendar.index', [
            'weeks' => $days->chunk(7)->map->values(),
            // Phones get a list of just the in-month days that have something on.
            'agendaDays' => $days->filter(fn ($day) => $day['inMonth'] && $day['entries']->isNotEmpty()),
            'month' => $anchor,
            'prevMonth' => $anchor->copy()->subMonthNoOverflow()->format('Y-m'),
            'nextMonth' => $anchor->copy()->addMonthNoOverflow()->format('Y-m'),
            'isCurrentMonth' => $anchor->isSameMonth($today),
        ]);
    }
}
