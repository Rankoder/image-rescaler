<?php

declare(strict_types=1);

namespace App\Application\Validation;

use DomainException;

/**
 * All the validation errors of one request; each entry point turns them into its own answer.
 */
final class ValidationFailed extends DomainException
{
    /**
     * @param list<ValidationError> $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The request is invalid.');
    }

    /**
     * Throws with every ValidationError among the results, in their order; returns when there is none.
     *
     * @throws ValidationFailed
     */
    public static function throwIfAny(mixed ...$results): void
    {
        $errors = array_values(array_filter(
            $results,
            static fn(mixed $result): bool => $result instanceof ValidationError,
        ));
        if ($errors !== []) {
            throw new self($errors);
        }
    }
}
