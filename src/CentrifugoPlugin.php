<?php

declare(strict_types=1);

namespace JeffersonGoncalves\Filament\Centrifugo;

use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\DatabaseNotification;
use Filament\Notifications\Events\DatabaseNotificationsSent;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Vite;
use Livewire\Component;
use Livewire\Mechanisms\ComponentRegistry;

/**
 * Realtime notifications for a Filament panel over Centrifugo
 * (jeffersongoncalves/laravel-centrifugo): injects the Echo stand-in for
 * logged-in users, connecting as the panel's auth guard, and turns off
 * database-notification polling. liveRefresh() also keeps open tables and
 * widgets up to date.
 */
class CentrifugoPlugin implements Plugin
{
    protected bool $disablePolling = true;

    /** @var array<class-string<Model>, array{components: list<class-string<Component>>, every: int}> */
    protected array $liveRefresh = [];

    public function getId(): string
    {
        return 'filament-centrifugo';
    }

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static $plugin */
        $plugin = filament(app(static::class)->getId());

        return $plugin;
    }

    /**
     * Keep polling as well (e.g. while the websocket rolls out).
     */
    public function disablePolling(bool $condition = true): static
    {
        $this->disablePolling = $condition;

        return $this;
    }

    /**
     * Refresh open pages when records of $model are created, updated or
     * deleted: the list page of its resource in this panel, plus $components
     * (widgets, other pages). Follows Eloquent events, so mass updates, raw
     * inserts and the *Quietly() methods go unnoticed.
     *
     * @param  class-string<Model>  $model
     * @param  list<class-string<Component>>  $components
     * @param  int  $every  Seconds. Changes within this window become one refresh, at its end.
     */
    public function liveRefresh(string $model, array $components = [], int $every = 5, bool $enabled = true): static
    {
        if ($enabled) {
            $this->liveRefresh[$model] = ['components' => $components, 'every' => max(1, $every)];
        }

        return $this;
    }

    public function register(Panel $panel): void
    {
        static::refreshBellOnDatabaseNotifications();

        // Runs on every request (not only panel ones), so the connection-token
        // route accepts this panel's guard without editing config/centrifugo.php.
        /** @var list<string> $guards */
        $guards = config('centrifugo.guards', ['web']);
        config(['centrifugo.guards' => array_values(array_unique([...$guards, $panel->getAuthGuard()]))]);

        $panel->renderHook(
            PanelsRenderHook::SCRIPTS_AFTER,
            // Logged-in only: guests (login page) can't get a token.
            fn (): string => Filament::auth()->check()
                ? Blade::render('<x-centrifugo::scripts :guard="$guard" />', ['guard' => $panel->getAuthGuard()])
                    .$this->liveRefreshScript($panel)
                : '',
        );

        if ($this->liveRefresh !== []) {
            $this->listenForChanges($panel);
        }
    }

    protected function listenForChanges(Panel $panel): void
    {
        $panelId = $panel->getId();

        foreach ($this->liveRefresh as $model => ['every' => $every]) {
            Event::listen(
                ["eloquent.created: {$model}", "eloquent.updated: {$model}", "eloquent.deleted: {$model}"],
                static function () use ($panelId, $model, $every): void {
                    // A cache or queue outage must not break the write that got us here.
                    rescue(static function () use ($panelId, $model, $every): void {
                        // The first change opens the window; the delayed job covers every change in it.
                        if (Cache::add("filament-centrifugo:refresh:{$panelId}:{$model}", true, $every)) {
                            dispatch((new BroadcastLiveRefresh($panelId, $model))->delay($every)->afterCommit());
                        }
                    });
                },
            );
        }

        // Once every provider has booted: laravel-centrifugo registers the broadcaster on boot.
        app()->booted(static function () use ($panel, $panelId): void {
            Broadcast::channel(
                BroadcastLiveRefresh::channel($panelId),
                static fn (Authenticatable $user): bool => ! $user instanceof FilamentUser || $user->canAccessPanel($panel),
                ['guards' => [$panel->getAuthGuard()]],
            );
        });
    }

    protected function liveRefreshScript(Panel $panel): string
    {
        if ($this->liveRefresh === []) {
            return '';
        }

        $components = [];

        foreach ($this->liveRefresh as $model => ['components' => $classes]) {
            $resource = $panel->getModelResource($model);
            $listPage = $resource === null ? null : ($resource::getPages()['index'] ?? null)?->getPage();

            $components[$model] = array_map(
                static::livewireName(...),
                array_values(array_unique(array_filter([$listPage, ...$classes]))),
            );
        }

        return view()->file(__DIR__.'/../resources/views/live-refresh.blade.php', [
            'channel' => BroadcastLiveRefresh::channel($panel->getId()),
            'event' => BroadcastLiveRefresh::EVENT,
            'components' => $components,
            'nonce' => Vite::cspNonce(),
        ])->render();
    }

    /**
     * The name Livewire gives a component class in the browser.
     */
    protected static function livewireName(string $component): string
    {
        return (string) app(ComponentRegistry::class)->getName($component);
    }

    /**
     * Polling is off, so a sendToDatabase() without `isEventDispatched: true`
     * would never reach an open bell. Dispatch the refresh event for every
     * stored Filament notification instead. Callers that already pass the flag
     * get a second, harmless refresh.
     */
    protected static function refreshBellOnDatabaseNotifications(): void
    {
        // Once per application, even with the plugin on several panels.
        if (app()->bound('filament-centrifugo.listening')) {
            return;
        }

        app()->instance('filament-centrifugo.listening', true);

        Event::listen(NotificationSent::class, static function (NotificationSent $event): void {
            if ($event->channel === 'database' && $event->notification instanceof DatabaseNotification) {
                DatabaseNotificationsSent::dispatch($event->notifiable);
            }
        });
    }

    public function boot(Panel $panel): void
    {
        if ($this->disablePolling) {
            $panel->databaseNotificationsPolling(null);
        }
    }
}
