<?php

declare(strict_types=1);

namespace JeffersonGoncalves\Filament\Centrifugo;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Tells a panel's open pages that records of a model changed. Carries the
 * model's class name only: the pages re-read the data under their own
 * authorization.
 */
class BroadcastLiveRefresh implements ShouldQueue
{
    use Queueable;

    public const EVENT = 'filament-centrifugo.refresh';

    public int $tries = 1;

    public function __construct(
        public string $panelId,
        public string $model,
    ) {}

    public static function channel(string $panelId): string
    {
        return "filament-centrifugo.{$panelId}";
    }

    public function handle(Broadcaster $broadcaster): void
    {
        try {
            $broadcaster->broadcast(
                [new PrivateChannel(self::channel($this->panelId))],
                self::EVENT,
                ['model' => $this->model],
            );
        } catch (Throwable $e) {
            // A missed refresh is harmless: don't fill failed_jobs while Centrifugo is down.
            report($e);
        }
    }
}
