<?php

declare(strict_types=1);

namespace JeffersonGoncalves\Filament\Centrifugo\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class Post extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
