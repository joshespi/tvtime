<?php

namespace App\Http\Controllers;

use App\Models\MovieWatch;
use App\Models\WatchStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HistoryController extends Controller
{
    /** How many of the most recent entries the page shows. */
    private const LIMIT = 200;

    public function __invoke(Request $request): View
    {
        // One past the cap, purely to learn whether the cap cut anything off.
        $entries = $this->entries($request, self::LIMIT + 1);
        $truncated = $entries->count() > self::LIMIT;

        return view('history.index', ['history' => $entries->take(self::LIMIT), 'truncated' => $truncated, 'limit' => self::LIMIT]);
    }

    /**
     * Every entry, unlimited — the page caps at LIMIT for load time, but an export
     * is a one-off request the user chose to make. Streamed row by row from one
     * UNION ALL, so memory stays flat however long the account has existed.
     */
    public function export(Request $request): StreamedResponse
    {
        $rows = $this->exportQuery($request->user()->id)->cursor();

        return response()->streamDownload(function () use ($rows) {
            // escape: '' opts out of PHP's proprietary backslash escaping, which
            // isn't part of RFC 4180 and confuses Excel/Sheets on a value that
            // contains one. Passing it explicitly is also required from PHP 8.4
            // on, where relying on the default is deprecated.
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Type', 'Title', 'Details', 'Watched At'], escape: '');

            foreach ($rows as $row) {
                fputcsv($out, [
                    ucfirst($row->type),
                    $this->csvSafe($row->title),
                    $this->csvSafe($this->exportSubtitle($row)),
                    Carbon::parse($row->watched_at)->format('Y-m-d H:i:s'),
                ], escape: '');
            }

            fclose($out);
        }, 'watch-history-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Movie viewings and watched episodes as one newest-first stream. Both
     * halves select the same raw columns (NULL where a half has no equivalent)
     * and the subtitle is built in PHP, because string concatenation differs
     * between SQLite and MariaDB while plain selects don't.
     */
    private function exportQuery(int $userId): Builder
    {
        $movies = DB::table('movie_watches as mw')
            ->join('user_movies as um', 'um.id', '=', 'mw.user_movie_id')
            ->join('movies as m', 'm.id', '=', 'um.movie_id')
            ->where('um.user_id', $userId)
            ->select([
                DB::raw("'movie' as type"),
                'm.title as title',
                'm.release_date as release_date',
                DB::raw('NULL as season'),
                DB::raw('NULL as episode_number'),
                DB::raw('NULL as episode_title'),
                'mw.watched_at as watched_at',
            ]);

        $episodes = DB::table('watch_status as ws')
            ->join('episodes as e', 'e.id', '=', 'ws.episode_id')
            ->join('shows as s', 's.id', '=', 'e.show_id')
            ->where('ws.user_id', $userId)
            ->whereNotNull('ws.watched_at')
            ->select([
                DB::raw("'show' as type"),
                's.title as title',
                DB::raw('NULL as release_date'),
                'e.season as season',
                'e.episode_number as episode_number',
                'e.title as episode_title',
                'ws.watched_at as watched_at',
            ]);

        return $movies->unionAll($episodes)->orderByDesc('watched_at')->orderBy('type');
    }

    /** Same wording as the page: a movie's year, or an episode's "S1E2 — Title" (see Episode::label()). */
    private function exportSubtitle(object $row): ?string
    {
        if ($row->type === 'movie') {
            return $row->release_date !== null ? substr($row->release_date, 0, 4) : null;
        }

        return "S{$row->season}E{$row->episode_number}".($row->episode_title ? " — {$row->episode_title}" : '');
    }

    /**
     * Titles/subtitles come from TMDB, not the user, but a title that happens to
     * start with =/+/-/@ is a valid formula prefix in Excel/Sheets — prefixing it
     * with a tab defuses that without visibly changing how the cell reads.
     */
    private function csvSafe(?string $value): ?string
    {
        return $value !== null && preg_match('/^[=+\-@]/', $value) ? "\t{$value}" : $value;
    }

    /**
     * Order + limit in SQL on both sides. The merge below can only ever
     * surface $limit rows, so hydrating a whole account's watch history to
     * throw ~all of it away is pure waste that grows with account age.
     * (The export doesn't come through here — see exportQuery().)
     *
     * Movies come from movie_watches rather than user_movies.watched_at, so
     * a rewatch is its own entry and re-queueing a movie doesn't erase the
     * fact that it was watched.
     *
     * Each entry carries an `actions` list rather than one nullable url key per
     * button, so the two entry types only declare what they actually offer and
     * the view renders them with one loop.
     */
    private function entries(Request $request, int $limit): Collection
    {
        $movieQuery = $request->user()->movieWatches()
            ->with('userMovie:id,movie_id,watched_at', 'userMovie.movie:id,tmdb_id,title,poster_path,release_date')
            ->orderByDesc('movie_watches.watched_at')
            ->limit($limit);

        $episodeQuery = $request->user()->watchStatuses()
            ->watched()
            ->with('episode:id,show_id,season,episode_number,title', 'episode.show:id,title,poster_path')
            ->orderByDesc('watched_at')
            ->limit($limit);

        $movies = $movieQuery->get()->map(fn (MovieWatch $watch) => [
            'type' => 'movie',
            'watched_at' => $watch->watched_at,
            'title' => $watch->userMovie->movie->title,
            'subtitle' => $watch->userMovie->movie->release_date?->format('Y'),
            'poster_url' => $watch->userMovie->movie->posterUrl(),
            'link_url' => $watch->userMovie->movie->detailUrl(),
            'actions' => array_values(array_filter([
                $watch->userMovie->isFinished()
                    ? ['label' => 'Watch again', 'url' => route('movies.watch-again', $watch->userMovie), 'variant' => 'primary']
                    : null,
                ['label' => 'Remove entry', 'url' => route('movie-watches.destroy', $watch), 'method' => 'DELETE'],
            ])),
        ]);

        $episodes = $episodeQuery->get()->map(fn (WatchStatus $watchStatus) => [
            'type' => 'show',
            'watched_at' => $watchStatus->watched_at,
            'title' => $watchStatus->episode->show->title,
            'subtitle' => $watchStatus->episode->label(),
            'poster_url' => $watchStatus->episode->show->posterUrl(),
            'link_url' => $watchStatus->episode->show->detailUrl(),
            'actions' => [
                ['label' => 'Mark unwatched', 'url' => route('episodes.toggle-watched', $watchStatus->episode), 'fields' => ['watched' => 0]],
            ],
        ]);

        // Merged/sorted in PHP rather than a SQL UNION across two tables; fine at this scale.
        $history = $movies->concat($episodes)->sortByDesc('watched_at');

        return $history->take($limit)->values();
    }
}
