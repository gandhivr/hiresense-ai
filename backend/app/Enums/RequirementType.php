<?php

namespace App\Enums;

enum RequirementType: string
{
    case Required = 'required';
    case Preferred = 'preferred';
}
