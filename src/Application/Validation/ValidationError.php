<?php

declare(strict_types=1);

namespace App\Application\Validation;

use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * One error as the contract reports it; a null field means the whole request.
 */
final readonly class ValidationError
{
    public function __construct(
        public ?Field $field,
        public ErrorCode $code,
        public string $message,
    ) {}

    // Each constraint of the service carries its ErrorCode as the payload
    public static function firstOf(Field $field, ConstraintViolationListInterface $violations): ?self
    {
        if (count($violations) === 0) {
            return null;
        }
        $violation = $violations->get(0);
        $code = $violation->getConstraint()?->payload;
        assert($code instanceof ErrorCode);

        return new self($field, $code, (string) $violation->getMessage());
    }
}
