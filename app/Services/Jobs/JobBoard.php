<?php

namespace App\Services\Jobs;

use App\Models\JobListing;
use App\Models\JobSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * JobRadar's public board: how a listing is summarised, how the filters read,
 * and the numbers the board shows about itself. The website and the app share
 * it, so a search returns the same jobs on both.
 */
class JobBoard
{
    /** @return array<string, mixed> a listing as a card on the board */
    public static function card(JobListing $listing): array
    {
        return [
            'id' => $listing->id,
            'title' => $listing->title,
            'employer' => $listing->employer,
            'location' => $listing->location,
            'is_remote' => $listing->is_remote,
            'employment_type' => $listing->employment_type,
            'sector' => $listing->sector,
            'salary_text' => $listing->salary_text,
            'deadline' => $listing->deadline?->toDateString(),
            'discovered_at' => $listing->discovered_at,
            'apply_url' => $listing->apply_url,
            'excerpt' => $listing->description ? Str::limit(preg_replace('/\s+/', ' ', $listing->description), 220) : null,
            'source_count' => $listing->sources_count ?? null,
            'warnings' => collect((array) $listing->safety_flags)
                ->keys()
                ->map(fn ($kind) => JobSafety::LABELS[$kind] ?? $kind)
                ->values()
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function filters(Request $request): array
    {
        $type = $request->query('type');
        $sector = $request->query('sector');
        $posted = (int) $request->query('posted');

        return [
            'q' => Str::limit(trim((string) $request->query('q', '')), 100, ''),
            'location' => Str::limit(trim((string) $request->query('location', '')), 100, ''),
            'type' => in_array($type, JobListing::EMPLOYMENT_TYPES, true) ? $type : null,
            'sector' => in_array($sector, JobListing::SECTORS, true) ? $sector : null,
            'remote' => $request->boolean('remote'),
            'posted' => in_array($posted, [1, 7, 30], true) ? $posted : null,
            'employer' => Str::limit(trim((string) $request->query('employer', '')), 160, ''),
        ];
    }

    /** @param array<string, mixed> $filters */
    public function filtered(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['q'] !== '', function (Builder $query) use ($filters) {
                // Every word has to appear somewhere, so "web developer" does
                // not return every job that says "developer".
                foreach (preg_split('/\s+/', $filters['q']) as $word) {
                    $like = '%'.addcslashes($word, '%_\\').'%';
                    $query->where(fn (Builder $q) => $q
                        ->where('title', 'like', $like)
                        ->orWhere('employer', 'like', $like)
                        ->orWhere('description', 'like', $like));
                }
            })
            ->when($filters['location'] !== '', function (Builder $query) use ($filters) {
                $query->where(fn (Builder $q) => $q
                    ->where('location', 'like', '%'.addcslashes($filters['location'], '%_\\').'%')
                    ->when($filters['remote'], fn (Builder $q) => $q->orWhere('is_remote', true)));
            })
            ->when($filters['remote'] && $filters['location'] === '', fn (Builder $q) => $q->where('is_remote', true))
            ->when($filters['type'], fn (Builder $q, $type) => $q->where('employment_type', $type))
            ->when($filters['sector'], fn (Builder $q, $sector) => $q->where('sector', $sector))
            // Exact, not LIKE: the value comes from the list of employers on
            // the board, and "Acme" should not also pull in "Acme Logistics".
            ->when($filters['employer'] !== '', fn (Builder $q) => $q->where('employer', $filters['employer']))
            ->when($filters['posted'], fn (Builder $q, $days) => $q->where('discovered_at', '>=', now()->subDays($days)));
    }

    /** @return array{types: list<string>, sectors: list<string>} */
    public function options(): array
    {
        return [
            'types' => JobListing::EMPLOYMENT_TYPES,
            'sectors' => JobListing::SECTORS,
        ];
    }

    /**
     * Every employer with an open job, government agencies first (the reason
     * most students filter by employer at all), then by how many openings.
     *
     * @return list<array{name: string, total: int, government: bool}>
     */
    public function employers(): array
    {
        return JobListing::query()
            ->approved()
            ->whereNotNull('employer')
            ->selectRaw("employer, COUNT(*) as total, MAX(CASE WHEN sector = 'government' THEN 1 ELSE 0 END) as government")
            ->groupBy('employer')
            ->orderByDesc('government')
            ->orderByDesc('total')
            ->orderBy('employer')
            ->limit(300)
            ->get()
            ->map(fn ($row) => ['name' => $row->employer, 'total' => (int) $row->total, 'government' => (bool) $row->government])
            ->all();
    }

    /**
     * What the board itself shows — the open listings we hold, not the job
     * market. The page says so next to the numbers.
     *
     * @return array{open: int, this_week: int, remote: int, government: int, sources: int}
     */
    public function counts(): array
    {
        $open = JobListing::query()->approved();

        return [
            'open' => (clone $open)->count(),
            'this_week' => (clone $open)->where('discovered_at', '>=', now()->subWeek())->count(),
            'remote' => (clone $open)->where('is_remote', true)->count(),
            'government' => (clone $open)->where('sector', 'government')->count(),
            'sources' => JobSource::query()->active()->count(),
        ];
    }

    /** @return list<array{label: string, total: int}> */
    public function topLocations(): array
    {
        return JobListing::query()
            ->approved()
            ->whereNotNull('location')
            ->where('is_remote', false)
            ->selectRaw('location, COUNT(*) as total')
            ->groupBy('location')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn ($row) => ['label' => $row->location, 'total' => (int) $row->total])
            ->all();
    }

    /** @return list<array{label: string, total: int}> */
    public function topEmployers(): array
    {
        return JobListing::query()
            ->approved()
            ->whereNotNull('employer')
            ->selectRaw('employer, COUNT(*) as total')
            ->groupBy('employer')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(fn ($row) => ['label' => $row->employer, 'total' => (int) $row->total])
            ->all();
    }

    /** @return list<array<string, mixed>> up to four open jobs with a word of this one's title */
    public function similar(JobListing $listing): array
    {
        $words = collect(preg_split('/\s+/', Str::lower($listing->title)))
            ->filter(fn ($word) => Str::length($word) > 3)
            ->take(3);

        if ($words->isEmpty()) {
            return [];
        }

        return JobListing::query()
            ->approved()
            ->whereKeyNot($listing->id)
            ->where(fn (Builder $q) => $words->each(fn ($word) => $q->orWhere('title', 'like', '%'.addcslashes($word, '%_\\').'%')))
            ->latestDiscovered()
            ->limit(4)
            ->get()
            ->map(fn (JobListing $similar) => self::card($similar))
            ->all();
    }
}
