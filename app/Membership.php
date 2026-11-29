<?php

declare(strict_types=1);

namespace App;

enum Membership: string
{
    case Standard = 'standard';
    case Vip = 'vip';
}
