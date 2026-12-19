<?php

declare(strict_types=1);

namespace JeffersonGoncalves\Filament\Centrifugo\Tests\Fixtures;

use Filament\Resources\Resource;

class PostResource extends Resource
{
    protected static ?string $model = Post::class;

    public static function getPages(): array
    {
        return ['index' => ListPosts::route('/')];
    }
}
