<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ValidatesWatchedDate;
use App\Models\MovieWatch;
use App\Models\User;
use App\Models\WatchStatus;
use App\Support\UserClock;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class HistoryController extends Controller
{
    use ValidatesWatchedDate;

    private const PER_PAGE = 50;

    public function __construct(private readonly UserClock $clock) {}

    public function __invoke(Request $request): View|RedirectResponse
    {
        // Type and id settle ties: a season marked at once shares one timestamp,
        // and without a full order its entries could repeat or vanish between pages.
        $query = $this->entriesQuery($request->user()->id)->orderByDesc('id');
        $history = $query->clone()->simplePaginate(self::PER_PAGE);

        // Removing the only entry on the last page sends the user back to a page
        // that no longer exists. The flashed status and Undo have to survive the
        // extra redirect.
        if ($history->isEmpty() && $history->currentPage() > 1) {
            $request->session()->reflash();

            return redirect()->route('history.index', [
                'page' => max(1, (int) ceil($query->count() / self::PER_PAGE)),
            ]);
        }

        return view('history.index', [
            'history' => $history->setCollection($this->entries($request->user(), $history->getCollection())),
            'today' => $this->clock->today()->toDateString(),
        ]);
    }

    /**
     * Every entry in one file. Streamed row by row from one UNION ALL, so memory
     * stays flat however long the account has existed.
     */
    public function export(Request $request): StreamedResponse
    {
        $rows = $this->entriesQuery($request->user()->id)->cursor();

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
                    $this->clock->toLocal(Carbon::parse($row->watched_at))->format('Y-m-d H:i:s'),
                ], escape: '');
            }

            fclose($out);
        }, 'watch-history-'.$this->clock->now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Movie viewings and watched episodes as one newest-first stream. Both
     * halves select the same raw columns (NULL where a half has no equivalent)
     * and the subtitle is built in PHP, because string concatenation differs
     * between SQLite and MariaDB while plain selects don't.
     */
    private function entriesQuery(int $userId): Builder
    {
        $movies = DB::table('movie_watches as mw')
            ->join('user_movies as um', 'um.id', '=', 'mw.user_movie_id')
            ->join('movies as m', 'm.id', '=', 'um.movie_id')
            ->where('um.user_id', $userId)
            ->select([
                DB::raw("'movie' as type"),
                'mw.id as id',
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
                'ws.id as id',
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
     * Turns one page of entriesQuery() rows into what the view renders, loading
     * the models behind them in one query per type and keeping the rows' order.
     *
     * Movies come from movie_watches rather than user_movies.watched_at, so
     * a rewatch is its own entry and re-queueing a movie doesn't erase the
     * fact that it was watched.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function entries(User $user, Collection $rows): Collection
    {
        $ids = $rows->groupBy('type')->map->pluck('id');

        $movies = $user->movieWatches()
            ->with('userMovie:id,movie_id,watched_at', 'userMovie.movie:id,tmdb_id,title,poster_path,release_date')
            ->whereIn('movie_watches.id', $ids->get('movie', []))
            ->get()
            ->keyBy('id');

        $episodes = $user->watchStatuses()
            ->with('episode:id,show_id,season,episode_number,title', 'episode.show:id,title,poster_path')
            ->whereIn('id', $ids->get('show', []))
            ->watched()
            ->get()
            ->keyBy('id');

        // A row removed since the page was queried has no model any more.
        return $rows->map(fn (object $row) => $row->type === 'movie'
            ? $this->movieEntry($movies->get($row->id))
            : $this->episodeEntry($episodes->get($row->id))
        )->filter()->values();
    }

    /**
     * `watched_at` is already in the user's zone, so the view only formats it.
     *
     * Each entry carries an `actions` list rather than one nullable url key per
     * button, so the two entry types only declare what they actually offer and
     * the view renders them with one loop. `date_errors` names the error bag the
     * date form validates into, so a rejected date shows on its own entry.
     *
     * @return array<string, mixed>|null
     */
    private function movieEntry(?MovieWatch $watch): ?array
    {
        return $watch === null ? null : [
            'type' => 'movie',
            'watched_at' => $this->clock->toLocal($watch->watched_at),
            'title' => $watch->userMovie->movie->title,
            'subtitle' => $watch->userMovie->movie->release_date?->format('Y'),
            'poster_url' => $watch->userMovie->movie->posterUrl(),
            'link_url' => $watch->userMovie->movie->detailUrl(),
            'date_url' => route('movie-watches.update', $watch),
            'date_errors' => $this->watchedDateBag($watch),
            'actions' => array_values(array_filter([
                $watch->userMovie->isFinished()
                    ? ['label' => 'Watch again', 'url' => route('movies.watch-again', $watch->userMovie), 'variant' => 'primary']
                    : null,
                ['label' => 'Remove entry', 'url' => route('movie-watches.destroy', $watch), 'method' => 'DELETE'],
            ])),
        ];
    }

    /** @return array<string, mixed>|null */
    private function episodeEntry(?WatchStatus $watchStatus): ?array
    {
        return $watchStatus === null ? null : [
            'type' => 'show',
            'watched_at' => $this->clock->toLocal($watchStatus->watched_at),
            'title' => $watchStatus->episode->show->title,
            'subtitle' => $watchStatus->episode->label(),
            'poster_url' => $watchStatus->episode->show->posterUrl(),
            'link_url' => $watchStatus->episode->show->detailUrl(),
            'date_url' => route('episodes.update-watched-date', $watchStatus->episode),
            'date_errors' => $this->watchedDateBag($watchStatus),
            'actions' => [
                ['label' => 'Mark unwatched', 'url' => route('episodes.toggle-watched', $watchStatus->episode), 'fields' => ['watched' => 0]],
            ],
        ];
    }
}
