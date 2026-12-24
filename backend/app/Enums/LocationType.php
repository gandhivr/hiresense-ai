<?php

namespace App\Enums;

enum LocationType: string
{
    case Onsite = 'onsite';
    case Remote = 'remote';
    case Hybrid = 'hybrid';
}
