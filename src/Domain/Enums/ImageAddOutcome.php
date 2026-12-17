<?php

declare(strict_types=1);

namespace App\Domain\Enums;

/**
 * What ImageLibrary::addWithinLimit() did.
 */
enum ImageAddOutcome
{
    case Added;
    case AlreadyExists;
    case LimitReached;
}
