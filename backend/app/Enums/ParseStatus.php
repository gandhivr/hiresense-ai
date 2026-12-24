<?php

namespace App\Enums;

enum ParseStatus: string
{
    case Pending = 'pending';
    case Parsing = 'parsing';
    case Parsed = 'parsed';
    case Failed = 'failed';
}
