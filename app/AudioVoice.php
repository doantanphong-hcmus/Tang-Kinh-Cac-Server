<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Collection;

/** Case order is the preference order: the first voice a book has is its default. */
enum AudioVoice: string
{
    case NorthFemale = 'north_female';
    case NorthMale = 'north_male';
    case CentralFemale = 'central_female';
    case CentralMale = 'central_male';
    case SouthFemale = 'south_female';
    case SouthMale = 'south_male';

    /**
     * @param  Collection<int, AudioVoice|null>  $voices
     */
    public static function firstAvailable(Collection $voices): ?self
    {
        return array_find(self::cases(), fn (self $voice): bool => $voices->contains($voice));
    }

    public function region(): string
    {
        return explode('_', $this->value)[0];
    }

    public function gender(): string
    {
        return explode('_', $this->value)[1];
    }
}
