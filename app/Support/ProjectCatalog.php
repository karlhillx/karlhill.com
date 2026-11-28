<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class ProjectCatalog
{
    private const string PRIMARY_SLUG = 'jacobs-mission-software';

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function all(): Collection
    {
        $studies = app(CaseStudyRepository::class)->all();

        $projects = collect(config('site.projects', []))->map(function (array $project) use ($studies): array {
            $slug = $project['slug'] ?? '';
            if (is_string($slug) && isset($studies[$slug])) {
                $project['case_study'] = $studies[$slug];
            }

            PortfolioContent::validateProject($project);

            return $project;
        });

        return self::ordered($projects);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function featured(int $limit = 3): Collection
    {
        return self::listed()->where('featured', true)->sortBy('featured_order')->take($limit)->values();
    }

    /**
     * Explicit homepage flagship stories. Order comes from config/site/home.php,
     * not from featured_order, so The Dry Standard does not depend on another slug.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function homepageStories(): Collection
    {
        return collect(config('site.home.stories', []))
            ->map(fn (string $slug): array => self::findOrFail($slug))
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function homepageNasaSupporting(): Collection
    {
        return collect(config('site.home.nasa_supporting', []))
            ->map(fn (string $slug): array => self::findOrFail($slug))
            ->values();
    }

    /**
     * One tools case study. The config value is a slug, unlike the story lists.
     * A missing or unusable slug leaves the homepage tools list in place.
     *
     * @return array<string, mixed>|null
     */
    public static function homepageTools(): ?array
    {
        $slug = config('site.home.tools');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $project = self::find($slug);

        if ($project === null || ! self::hasCaseStudy($project)) {
            return null;
        }

        return $project;
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    public static function collections(): Collection
    {
        $projects = self::all();

        return collect(config('site.work.collections'))->map(
            fn (array $collection, string $group): array => [
                ...$collection,
                'projects' => $projects->where('portfolio_group', $group)->values(),
            ],
        );
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $projects
     * @return array<string, mixed>
     */
    public static function itemList(Collection $projects): array
    {
        return [
            '@type' => 'ItemList',
            'name' => 'Engineering portfolio',
            'itemListElement' => $projects->values()->map(fn (array $project, int $index): array => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $project['title'],
                'url' => PageMeta::siteUrl().'/work/'.$project['slug'],
            ])->all(),
        ];
    }

    /**
     * Portfolio grid: the chapters that tell the trajectory. Unlisted studies
     * stay routable (resume / sitemap) without crowding /work. Supporting
     * chapters (NASA Goddard) appear as a compact row under the grid.
     *
     * @param  array<string, mixed>  $project
     */
    public static function isListed(array $project): bool
    {
        return ($project['listed'] ?? true) !== false;
    }

    /**
     * @param  array<string, mixed>  $project
     */
    public static function isSupporting(array $project): bool
    {
        return ($project['supporting'] ?? false) === true;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function listed(): Collection
    {
        return self::all()->filter(fn (array $project) => self::isListed($project))->values();
    }

    /**
     * Studies linked from Resume. Unlisted ones stay off the Work overview.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function supporting(): Collection
    {
        return self::all()
            ->filter(fn (array $project) => self::isSupporting($project))
            ->values();
    }

    /**
     * Current aerospace mission software.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function mission(): Collection
    {
        return self::listed()
            ->filter(fn (array $project) => ($project['portfolio_group'] ?? 'mission') === 'mission')
            ->values();
    }

    /**
     * Independent products designed, built, and operated end-to-end.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function products(): Collection
    {
        return self::all()
            ->filter(fn (array $project) => ($project['portfolio_group'] ?? '') === 'product')
            ->values();
    }

    /**
     * Earlier major engineering systems.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function earlier(): Collection
    {
        return self::all()
            ->filter(fn (array $project) => ($project['portfolio_group'] ?? '') === 'earlier' || ($project['earlier'] ?? false) === true)
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $projects
     * @return Collection<int, array<string, mixed>>
     */
    private static function ordered(Collection $projects): Collection
    {
        [$primary, $rest] = $projects->partition(
            fn (array $project) => ($project['slug'] ?? '') === self::PRIMARY_SLUG
        );

        return $primary->concat($rest)->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(string $slug): ?array
    {
        return self::all()->firstWhere('slug', $slug);
    }

    /**
     * @return array<string, mixed>
     */
    public static function findOrFail(string $slug): array
    {
        $project = self::find($slug);
        if ($project === null || ! self::hasCaseStudy($project)) {
            abort(404);
        }

        return $project;
    }

    /**
     * @param  array<string, mixed>  $project
     */
    public static function hasCaseStudy(array $project): bool
    {
        return is_array($project['case_study'] ?? null) && $project['case_study'] !== [];
    }

    /**
     * Public artifact a hiring manager can open. Internal case-study paths
     * are not live URLs.
     *
     * @param  array<string, mixed>  $project
     */
    public static function liveUrl(array $project): ?string
    {
        foreach ([
            $project['artifact']['href'] ?? null,
            $project['url'] ?? null,
        ] as $href) {
            if (is_string($href) && str_starts_with($href, 'http')) {
                return $href;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $project
     */
    public static function artifactLabel(array $project): string
    {
        $label = $project['artifact']['label'] ?? null;

        return is_string($label) && $label !== '' ? $label : 'Visit live project';
    }

    /**
     * Extra public URLs that show context without replacing the primary artifact.
     *
     * @param  array<string, mixed>  $project
     * @return list<array{label: string, href: string}>
     */
    public static function alsoLinks(array $project): array
    {
        return collect($project['also'] ?? [])
            ->filter(fn ($link) => is_array($link)
                && is_string($link['href'] ?? null)
                && str_starts_with($link['href'], 'http')
                && filled($link['label'] ?? null))
            ->map(fn (array $link) => [
                'label' => trim((string) $link['label']),
                'href' => $link['href'],
            ])
            ->values()
            ->all();
    }

    /**
     * Recruiter-facing proof line: the artifact sentence on cards and shares.
     *
     * @param  array<string, mixed>  $project
     */
    public static function artifactLine(array $project): string
    {
        $line = $project['artifact']['line'] ?? null;
        if (is_string($line) && $line !== '') {
            return $line;
        }

        return (string) ($project['description'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $project
     */
    public static function cardUrl(array $project): ?string
    {
        if (self::hasCaseStudy($project)) {
            return route('work.show', ['slug' => $project['slug']]);
        }

        $url = $project['url'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @param  array<string, mixed>  $project
     */
    public static function isExternalUrl(array $project): bool
    {
        if (self::hasCaseStudy($project)) {
            return false;
        }

        $url = $project['url'] ?? null;

        return is_string($url) && str_starts_with($url, 'http');
    }

    public static function tagSlug(string $tag): string
    {
        return Str::slug($tag);
    }

    /**
     * Resolve a slug back to a sector or stack label (related-work matching).
     */
    public static function tagFromSlug(string $slug): ?string
    {
        return self::sectors()
            ->concat(self::allTags())
            ->first(fn (string $label) => self::tagSlug($label) === $slug);
    }

    /**
     * Domain facet — what recruiters and hiring managers filter by first
     * (NASA Earth science vs. defense vs. healthcare), as opposed to the
     * engineer-centric stack tags.
     *
     * @return Collection<string, int>
     */
    public static function sectorCounts(): Collection
    {
        return self::listed()
            ->pluck('sector')
            ->filter(fn ($sector) => is_string($sector) && $sector !== '')
            ->countBy()
            ->sortByDesc(fn (int $count) => $count);
    }

    /**
     * @return Collection<int, string>
     */
    public static function sectors(): Collection
    {
        return self::sectorCounts()->keys()->values();
    }

    public static function isSector(string $label): bool
    {
        return self::sectors()->contains($label);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function filteredByTagSlug(?string $slug): Collection
    {
        if (! is_string($slug) || $slug === '') {
            return self::listed();
        }

        $tag = self::tagFromSlug($slug);

        return $tag !== null ? self::filteredByTag($tag) : collect();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function withCaseStudies(): Collection
    {
        return self::all()->filter(fn (array $project) => self::hasCaseStudy($project))->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function listedWithCaseStudies(): Collection
    {
        return self::listed()->filter(fn (array $project) => self::hasCaseStudy($project))->values();
    }

    /**
     * @return Collection<string, int>
     */
    public static function tagCounts(): Collection
    {
        return self::listed()
            ->flatMap(fn (array $project) => $project['tags'] ?? [])
            ->countBy()
            ->sortKeys();
    }

    /**
     * @return Collection<int, string>
     */
    public static function allTags(): Collection
    {
        return self::tagCounts()->keys()->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function filteredByTag(?string $tag): Collection
    {
        $projects = self::listed();

        if (! is_string($tag) || $tag === '') {
            return $projects;
        }

        return self::ordered(
            $projects->filter(
                fn (array $project) => ($project['sector'] ?? null) === $tag
                    || in_array($tag, $project['tags'] ?? [], true)
            )
        );
    }

    /**
     * @return array{previous: ?array<string, mixed>, next: ?array<string, mixed>}
     */
    public static function adjacent(string $slug): array
    {
        $projects = self::collections()->pluck('projects')->flatten(1)
            ->concat(self::earlier())
            ->filter(fn (array $project) => self::hasCaseStudy($project))
            ->values();
        $index = $projects->search(fn (array $project) => $project['slug'] === $slug);

        if ($index === false) {
            return ['previous' => null, 'next' => null];
        }

        return [
            'previous' => $index > 0 ? $projects[$index - 1] : null,
            'next' => $index < $projects->count() - 1 ? $projects[$index + 1] : null,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public static function related(array $project, int $limit = 3): Collection
    {
        $tags = $project['tags'] ?? [];

        return self::listedWithCaseStudies()
            ->reject(fn (array $candidate) => $candidate['slug'] === $project['slug'])
            ->sortByDesc(fn (array $candidate) => count(array_intersect($tags, $candidate['tags'] ?? [])))
            ->filter(fn (array $candidate) => count(array_intersect($tags, $candidate['tags'] ?? [])) > 0)
            ->take($limit)
            ->values();
    }

    public static function ogImagePath(string $slug): string
    {
        return public_path("img/og/work/{$slug}.jpg");
    }

    public static function ogImageUrl(string $slug): ?string
    {
        if (! is_file(self::ogImagePath($slug))) {
            return null;
        }

        return PageMeta::siteUrl()."/img/og/work/{$slug}.jpg";
    }

    /**
     * @param  array<string, mixed>  $project
     */
    public static function heroImagePath(array $project): string
    {
        $image = $project['image'];

        if (str_starts_with($image, '/img/webp/')) {
            $stem = preg_replace('/\.webp$/i', '', str_replace('/img/webp/', '/img/', $image)) ?? $image;
            foreach (['.png', '.jpg', '.jpeg'] as $ext) {
                $candidate = $stem.$ext;
                if (is_file(public_path(ltrim($candidate, '/')))) {
                    return ltrim($candidate, '/');
                }
            }
        }

        return ltrim($image, '/');
    }
}
