<?php

use App\Support\BlogPostRepository;
use App\Support\BlogSeries;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
});

it('blog index renders with release governance post', function () {
    $response = $this->get('/blog');

    $response->assertStatus(200);
    $response->assertSee('site-page-hero__title', escape: false);
    $response->assertSee('Writing', escape: false);
    $response->assertSee('What 20 Years Taught Me About Release Governance', escape: false);
});

it('keeps series posts out of the latest writing list', function () {
    $response = $this->get('/blog')->assertOk();
    $response->assertSee('Latest writing', escape: false);

    preg_match('~<ul\b[^>]*data-post-list[^>]*>(.*?)</ul>~s', $response->getContent(), $matches);
    $latestList = $matches[1] ?? '';
    $seriesSlugs = BlogSeries::published()
        ->flatMap(fn ($series) => $series['posts']->pluck('slug'));

    foreach ($seriesSlugs as $slug) {
        expect($latestList)->not->toContain('/blog/'.$slug);
    }
});

it('blog show renders for known slug', function () {
    $response = $this->get('/blog/release-governance');

    $response->assertStatus(200);
    $response->assertSee('What 20 Years Taught Me About Release Governance', escape: false);
    $response->assertSee('A release is a decision', escape: false);
    $response->assertSee('rel="canonical" href="', escape: false);
    $response->assertSee('/blog/release-governance', escape: false);
    $response->assertSee('BlogPosting', escape: false);
    $response->assertSee('/blog/tag/engineering', escape: false);
});

it('automation post does not invent a registry efficiency metric', function () {
    $this->get('/blog/science-data-automation')
        ->assertOk()
        ->assertSee('content-registry workflow', escape: false)
        ->assertDontSee('60%', escape: false)
        ->assertDontSee('roughly 60', escape: false);
});

it('blog show returns 404 for unknown slug', function () {
    $response = $this->get('/blog/no-such-post');
    $response->assertStatus(404);
    $response->assertSee('Page not found', escape: false);
});

it('unknown web route renders custom 404', function () {
    $response = $this->get('/this-path-does-not-exist');
    $response->assertStatus(404);
    $response->assertSee('Error · 404', escape: false);
    $response->assertSee('Page not found', escape: false);
    $response->assertSee('site-mark--page', escape: false);
    $response->assertSee('name="robots" content="noindex"', escape: false);
    $response->assertDontSee('href="/kit"', escape: false);
    $response->assertDontSee('href="/lead"', escape: false);
    $response->assertSee('href="/work"', escape: false);
    $response->assertSee('href="/#contact"', escape: false);
});

it('blog post repository parses frontmatter', function () {
    /** @var BlogPostRepository $repository */
    $repository = $this->app->make(BlogPostRepository::class);
    $post = $repository->find('release-governance');

    $this->assertNotNull($post);
    $this->assertSame('What 20 Years Taught Me About Release Governance', $post->title);
    $this->assertSame('release-governance', $post->slug);
    $this->assertContains('engineering', $post->tags);
    $this->assertContains('governance', $post->tags);
    $this->assertSame(2026, $post->publishedAt->year);
    $this->assertGreaterThan(0, $post->readMinutes);
    $this->assertStringContainsString('img/blog/release-governance.jpg', $post->heroImage);
});

it('atom feed is valid xml', function () {
    $response = $this->get('/feed.xml');

    $response->assertStatus(200);
    $response->assertHeader('Content-Type', 'application/atom+xml; charset=utf-8');

    $xml = simplexml_load_string($response->getContent());
    $this->assertNotFalse($xml, 'Feed should be valid XML');
    $this->assertSame('feed', $xml->getName());
    $this->assertGreaterThan(0, count($xml->entry));
    $body = $response->getContent();
    $this->assertStringContainsString(
        '<id>'.rtrim(config('app.url'), '/').'/feed.xml</id>',
        $body,
        'Feed id should match the self URL (stable syndication identity)',
    );
    $this->assertStringContainsString('<category term="engineering"/>', $body);
    $this->assertStringContainsString('<category term="governance"/>', $body);
});

it('atom feed reports the real modification date for updated posts', function () {
    $xml = simplexml_load_string((string) $this->get('/feed.xml')->getContent());
    $this->assertNotFalse($xml);

    $entry = collect(iterator_to_array($xml->entry, false))
        ->first(fn ($e) => str_ends_with((string) $e->id, '/blog/release-governance'));
    $this->assertNotNull($entry, 'release-governance entry should be present');

    // Front matter: date 2026-05-15, updated 2026-09-17.
    $this->assertStringStartsWith('2026-05-15', (string) $entry->published);
    $this->assertStringStartsWith('2026-09-17', (string) $entry->updated);

    // Feed-level <updated> is the newest modification, not merely the newest publish.
    $newest = collect(iterator_to_array($xml->entry, false))->map(fn ($e) => (string) $e->updated)->max();
    $this->assertSame($newest, (string) $xml->updated);
});

it('sitemap lastmod reflects editorial dates rather than today', function () {
    $this->travelTo('2030-01-01');

    $xml = simplexml_load_string((string) $this->get('/sitemap.xml')->getContent());
    $this->assertNotFalse($xml);

    $lastmod = collect(iterator_to_array($xml->url, false))
        ->mapWithKeys(fn ($u) => [(string) $u->loc => (string) $u->lastmod]);
    $base = rtrim(config('app.url'), '/');

    $this->assertSame('2026-09-17', $lastmod[$base.'/blog/release-governance']);
    $this->assertArrayNotHasKey($base.'/now', $lastmod->all());
    $this->assertSame('2026-09-16', $lastmod[$base.'/work/finium']);
    $this->assertNotContains('2030-01-01', $lastmod->all(), 'No URL should claim it changed today');

    $this->travelBack();
});

it('dynamic sitemap includes blog posts', function () {
    $response = $this->get('/sitemap.xml');

    $response->assertStatus(200);
    $response->assertSee('/blog', escape: false);
    $response->assertSee('/blog/release-governance', escape: false);

    $xml = simplexml_load_string($response->getContent());
    $this->assertNotFalse($xml);
});

it('blog tag route filters posts', function () {
    $response = $this->get('/blog/tag/automation');

    $response->assertStatus(200);
    $response->assertSee('Why Automation Matters More When the Data Is Mission-Critical', escape: false);
    $response->assertDontSee('href="/blog/leading-teams"', escape: false);
    $response->assertSee('/blog/tag/automation', escape: false);
});

it('blog index hides the tag filter until a tag is active', function () {
    $this->get('/blog')
        ->assertOk()
        ->assertDontSee('aria-label="Filter by tag"', escape: false);

    $engineeringCount = app(BlogPostRepository::class)->all()
        ->filter(fn ($post) => in_array('engineering', $post->tags, true))
        ->count();

    $this->get('/blog/tag/engineering')
        ->assertOk()
        ->assertSee('aria-label="Filter by tag"', escape: false)
        ->assertSee(
            'engineering<span class="tabular-nums text-neutral-500 hidden sm:inline">&nbsp;('.$engineeringCount.')</span>',
            false,
        );
});

it('legacy blog tag query redirects to tag route', function () {
    $response = $this->get('/blog?tag=automation');

    $response->assertRedirect('/blog/tag/automation');
});

it('blog index filters by tag', function () {
    $this->get('/blog/tag/leadership')
        ->assertStatus(200)
        ->assertSee('The Unglamorous Work of Leading Engineering Teams', escape: false)
        ->assertSee('What 20 Years Taught Me About Release Governance', escape: false);
});

it('blog show includes breadcrumbs and related reading', function () {
    $response = $this->get('/blog/release-governance');

    $response->assertStatus(200);
    $response->assertSee('aria-label="Breadcrumb"', escape: false);
    $response->assertSee('On this site', escape: false);
    $response->assertSee('href="/work"', escape: false);
    $response->assertSee('Post navigation', escape: false);
});

it('homepage links to writing', function () {
    $response = $this->get('/');

    $response->assertStatus(200);
    $response->assertSee('href="/blog"', escape: false);
    $response->assertSee('Writing', escape: false);
});

it('share buttons present on post', function () {
    $response = $this->get('/blog/release-governance');

    $response->assertSee('linkedin.com/sharing/share-offsite', escape: false);
    $response->assertSee('twitter.com/intent/tweet', escape: false);
    $response->assertSee('data-copy-link', escape: false);
    $response->assertSee('data-native-share', escape: false);
});

it('json feed is valid', function () {
    $response = $this->get('/feed.json');

    $response->assertStatus(200);
    $response->assertHeader('Content-Type', 'application/feed+json; charset=utf-8');

    $feed = $response->json();
    $this->assertSame('https://jsonfeed.org/version/1.1', $feed['version']);
    $this->assertNotEmpty($feed['items']);
    $this->assertSame(
        rtrim(config('app.url'), '/').'/blog/release-governance',
        collect($feed['items'])->firstWhere('title', 'What 20 Years Taught Me About Release Governance')['url'] ?? null,
    );
});

it('em craft series appears on posts and index', function () {
    $index = $this->get('/blog');
    $index->assertStatus(200);
    $index->assertSee('Engineering leadership in practice', escape: false);
    $index->assertSee('id="em-craft"', escape: false);
    $index->assertSee('writing-series', escape: false);
    $index->assertSee('series-chapters--board', escape: false);
    $index->assertSee('series-chapters', escape: false);
    $index->assertDontSee('Swipe to browse', escape: false);

    $show = $this->get('/blog/staff-to-em-first-90-days');
    $show->assertStatus(200);
    $show->assertSee('aria-label="Series"', escape: false);
    $show->assertSee('Saying No to Roadmap Pressure', escape: false);
    $show->assertSee('aria-label="Series navigation"', escape: false);
    $show->assertDontSee('aria-label="Post navigation"', escape: false);
    $show->assertSee('data-article-sticky-title', escape: false);
    $show->assertSee('series-chapters', escape: false);
    $show->assertSee('Part 1 of 3', escape: false);
});

it('homepage hero is a tight first viewport', function () {
    $response = $this->get('/');

    $response->assertStatus(200);
    $response->assertSee('<h1 id="hero-title" class="opening__statement">'.e(config('site.hero.statement')).'</h1>', escape: false);
    $response->assertDontSee('hero-subtitle', escape: false);
    $response->assertSee(e(config('site.hero.lede')), escape: false);
    $response->assertDontSee('hero-open', escape: false);
    $response->assertSee('opening__photo', escape: false);
    $response->assertDontSee('Platforms · Delivery · Engineering Leadership', escape: false);
    $response->assertDontSee('hero-availability', escape: false);
});

it('command index includes post body keywords', function () {
    $this->get('/api/commands.json')
        ->assertOk()
        ->assertSee('The artifact is the contract', escape: false);
});

it('blog show renders heading anchors and table of contents', function () {
    $response = $this->get('/blog/release-governance');

    $response->assertStatus(200);
    $response->assertSee('id="a-release-is-a-decision"', escape: false);
    $response->assertSee('heading-permalink', escape: false);
    $response->assertSee('id="article-toc"', escape: false);
    $response->assertSee('A release is a decision', escape: false);
    $response->assertSee('data-toc-link', escape: false);
});

it('blog show displays updated date when present', function () {
    $response = $this->get('/blog/release-governance');

    $response->assertStatus(200);
    $response->assertSee('Updated', escape: false);
    $response->assertSee('Sep 17, 2026', escape: false);
});

it('blog show includes speculation rules for adjacent posts', function () {
    $response = $this->get('/blog/release-governance');

    $response->assertStatus(200);
    $response->assertSee('<script type="speculationrules"', escape: false);
    $response->assertSee('"/blog"', escape: false);
});

it('command index is served as a lazy json endpoint', function () {
    $this->get('/')
        ->assertOk()
        ->assertDontSee('id="command-index"', escape: false);

    $this->get('/api/commands.json')
        ->assertOk()
        ->assertJsonPath('posts.0.group', 'writing')
        ->assertJsonFragment(['url' => '/blog/release-governance'])
        ->assertSee('What 20 Years Taught Me About Release Governance', escape: false)
        ->assertSee('"group":"work"', escape: false);
});

it('repository caches primitive arrays only', function () {
    /** @var BlogPostRepository $repository */
    $repository = $this->app->make(BlogPostRepository::class);
    $repository->all();

    $cached = collect(Cache::get(
        'blog.posts.index.'.(function () use ($repository) {
            $reflect = new ReflectionMethod($repository, 'signature');
            $reflect->setAccessible(true);

            return $reflect->invoke($repository);
        })()
    ));

    $this->assertNotNull($cached);
    $this->assertGreaterThan(0, $cached->count());
    foreach ($cached as $row) {
        $this->assertIsArray($row, 'Cached rows must be plain arrays, not objects.');
        foreach ($row as $value) {
            $this->assertTrue(
                is_scalar($value) || is_array($value) || is_null($value),
                'Cached values must be primitives (got '.get_debug_type($value).').',
            );
        }
    }

    $repository->all();
    $this->assertNotNull($repository->find('release-governance'));
});

it('repository round trips through file cache', function () {
    config(['cache.default' => 'file']);
    Cache::flush();

    /** @var BlogPostRepository $repository */
    $repository = $this->app->make(BlogPostRepository::class);

    $repository->all();
    $post = $repository->find('release-governance');

    $this->assertNotNull($post);
    $this->assertSame('What 20 Years Taught Me About Release Governance', $post->title);
    $this->assertSame(2026, $post->publishedAt->year);

    Cache::flush();
});
