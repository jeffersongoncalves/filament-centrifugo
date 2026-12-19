<?php

declare(strict_types=1);

namespace JeffersonGoncalves\Filament\Centrifugo\Tests\Fixtures;

use Filament\Resources\Pages\ListRecords;

class ListPosts extends ListRecords
{
    protected static string $resource = PostResource::class;

    protected function getHeaderWidgets(): array
    {
        return [PostsWidget::class];
    }
}
