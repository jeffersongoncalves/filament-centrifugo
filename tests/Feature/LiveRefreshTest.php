<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use JeffersonGoncalves\Filament\Centrifugo\BroadcastLiveRefresh;
use JeffersonGoncalves\Filament\Centrifugo\CentrifugoPlugin;
use JeffersonGoncalves\Filament\Centrifugo\Tests\Fixtures\Post;
use JeffersonGoncalves\Filament\Centrifugo\Tests\Fixtures\PostsWidget;
use JeffersonGoncalves\Filament\Centrifugo\Tests\Fixtures\TestUser;

beforeEach(function (): void {
    Schema::create('posts', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
    });
    Queue::fake();
});

afterEach(function (): void {
    TestUser::$canAccessPanel = true;
});

/** Registers a fresh plugin on the test panel, as a panel provider would. */
function registerLiveRefresh(bool $enabled = true, int $every = 5): void
{
    $panel = Filament::getPanel('admin');

    CentrifugoPlugin::make()
        ->liveRefresh(Post::class, [PostsWidget::class], every: $every, enabled: $enabled)
        ->register($panel);
}

it('turns the changes of a window into one delayed broadcast', function (): void {
    registerLiveRefresh(every: 7);

    $post = Post::query()->create(['title' => 'a']);
    $post->update(['title' => 'b']);
    $post->delete();

    Queue::assertPushed(BroadcastLiveRefresh::class, 1);
    Queue::assertPushed(
        BroadcastLiveRefresh::class,
        fn (BroadcastLiveRefresh $job): bool => $job->model === Post::class && $job->panelId === 'admin' && $job->delay === 7,
    );

    $this->travel(8)->seconds();
    Post::query()->create(['title' => 'c']);

    Queue::assertPushed(BroadcastLiveRefresh::class, 2);
});

it('does nothing when disabled', function (): void {
    registerLiveRefresh(enabled: false);

    Post::query()->create(['title' => 'a']);

    Queue::assertNothingPushed();
    $this->actingAs((new TestUser)->forceFill(['id' => 1, 'name' => 'Ada']), 'admin')
        ->get('/admin')
        ->assertOk()
        ->assertDontSee(BroadcastLiveRefresh::EVENT, false);
});

it('never breaks the write when the cache is down', function (): void {
    registerLiveRefresh();
    Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('cache down'));

    expect(Post::query()->create(['title' => 'a'])->exists)->toBeTrue();
});

it('broadcasts the model name only, and survives a Centrifugo outage', function (): void {
    $broadcaster = Mockery::mock(Broadcaster::class);
    $broadcaster->shouldReceive('broadcast')->once()->withArgs(
        fn (array $channels, string $event, array $payload): bool => (string) $channels[0] === 'private-filament-centrifugo.admin'
            && $event === BroadcastLiveRefresh::EVENT
            && $payload === ['model' => Post::class],
    )->andThrow(new RuntimeException('centrifugo down'));

    (new BroadcastLiveRefresh('admin', Post::class))->handle($broadcaster);
});

it('tells the browser the names Livewire really uses', function (): void {
    registerLiveRefresh();
    $this->actingAs((new TestUser)->forceFill(['id' => 1, 'name' => 'Ada']), 'admin');

    $html = $this->get('/admin/posts')->assertOk()->getContent();

    // What the script was given: const components = JSON.parse('...')
    preg_match("/const components = JSON\.parse\('(.*)'\)/", $html, $script);
    $names = json_decode(json_decode('"'.$script[1].'"'), true)[Post::class];

    // What Livewire put on the page: the list page and its header widget.
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $snapshots);
    $onPage = array_map(
        fn (string $snapshot): string => json_decode(html_entity_decode($snapshot), true)['memo']['name'],
        $snapshots[1],
    );

    expect($names)->toHaveCount(2)
        ->and(array_diff($names, $onPage))->toBe([]);
});

it('only lets users who can access the panel subscribe', function (): void {
    config(['broadcasting.default' => 'centrifugo']);
    Broadcast::purge('centrifugo');
    registerLiveRefresh();
    Broadcast::routes();

    $subscribe = fn () => $this->postJson('/broadcasting/auth', ['channel_name' => 'private-filament-centrifugo.admin']);

    $subscribe()->assertForbidden();

    $this->actingAs((new TestUser)->forceFill(['id' => 1]), 'admin');
    $subscribe()->assertOk()->assertJsonStructure(['token']);

    TestUser::$canAccessPanel = false;
    $subscribe()->assertForbidden();
});
