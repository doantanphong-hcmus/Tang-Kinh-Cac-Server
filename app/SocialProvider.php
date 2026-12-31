<?php

declare(strict_types=1);

namespace App;

enum SocialProvider: string
{
    case Google = 'google';
    case Facebook = 'facebook';
}
