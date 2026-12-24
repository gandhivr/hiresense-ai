<?php

namespace App\Enums;

enum JobStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Closed = 'closed';
    /** A candidate's personal job target; never listed publicly. */
    case Private = 'private';
}
