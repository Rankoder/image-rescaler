<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Gives a controller argument typed MultipartRequest the form of the request, once it is known to be readable.
 */
final readonly class MultipartRequestResolver implements ValueResolverInterface
{
    public function __construct(private int $postMaxSize) {}

    /**
     * @return iterable<MultipartRequest>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== MultipartRequest::class) {
            return [];
        }

        $form = new MultipartRequest($request, $this->postMaxSize);
        $form->assertReadable();

        return [$form];
    }
}
