<?php

declare(strict_types=1);

namespace App\Application\Validation;

/**
 * The validation error codes; openapi.yaml lists and explains them. The codes of the HTTP layer itself
 * (malformed_request, method_not_allowed, server_error, not_found for a route) are set in Infrastructure.
 */
enum ErrorCode: string
{
    case Required = 'required';
    case Empty = 'empty';
    case TooLarge = 'too_large';
    case UnsupportedType = 'unsupported_type';
    case ExtensionMismatch = 'extension_mismatch';
    case DimensionsTooLarge = 'dimensions_too_large';
    case SmallerThanFrame = 'smaller_than_frame';
    case NotInteger = 'not_integer';
    case OutOfRange = 'out_of_range';
    case InvalidCharacters = 'invalid_characters';
    case TooLong = 'too_long';
    case Unsupported = 'unsupported';
    case NotFound = 'not_found';
    case ConflictsWithFile = 'conflicts_with_file';
    case AlreadyExists = 'already_exists';
    case LimitReached = 'limit_reached';
}
