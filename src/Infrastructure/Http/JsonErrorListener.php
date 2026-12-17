<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\Application\Validation\ValidationError;
use App\Application\Validation\ValidationFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The one error boundary of HTTP: every failure becomes the error envelope of openapi.yaml.
 * Before routing, a method other than GET, POST and HEAD is 405, and a trailing slash or a front controller in the
 * path is 404. After it, ValidationFailed is 422, BadRequestHttpException 400, and a missing route or a wrong method
 * on an existing one 404. Any other failure is logged and answered with 500, without its details.
 */
final readonly class JsonErrorListener implements EventSubscriberInterface
{
    // Before the router (priority 32), which would otherwise answer a wrong method with its own 405
    private const int REQUEST_PRIORITY = 33;
    // Before the framework's ErrorListener, which would log every client error
    private const int EXCEPTION_PRIORITY = 10;
    private const array ALLOWED_METHODS = ['GET', 'POST', 'HEAD'];

    public function __construct(private LoggerInterface $logger) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['rejectBeforeRouting', self::REQUEST_PRIORITY],
            KernelEvents::EXCEPTION => ['toErrorResponse', self::EXCEPTION_PRIORITY],
        ];
    }

    /**
     * The 500 for a failure outside the kernel, where no listener runs.
     */
    public static function serverError(): JsonResponse
    {
        return self::envelope(500, [self::error('server_error', 'The image could not be processed or stored.')]);
    }

    public function rejectBeforeRouting(RequestEvent $event): void
    {
        $request = $event->getRequest();
        // getMethod() upper-cases the method, so only the raw one tells a lowercase 'get' apart
        $method = $request->server->get('REQUEST_METHOD');

        if (!in_array($method, self::ALLOWED_METHODS, true)) {
            $response = self::envelope(405, [self::error('method_not_allowed', 'Method not allowed.')]);
            $response->headers->set('Allow', implode(', ', self::ALLOWED_METHODS));
            $event->setResponse($response);
            $event->stopPropagation();

            return;
        }

        // The router would answer a trailing slash with a redirect; the API has no such URLs
        // A base URL is the front controller's name in the path, as in /index.php/health: the API has no such URLs either
        if (str_ends_with($request->getPathInfo(), '/') || $request->getBaseUrl() !== '') {
            $event->setResponse(self::notFound());
            $event->stopPropagation();
        }
    }

    public function toErrorResponse(ExceptionEvent $event): void
    {
        $failure = $event->getThrowable();

        $response = match (true) {
            $failure instanceof ValidationFailed => self::envelope(422, array_map(
                static fn(ValidationError $error): array => [
                    'field' => $error->field?->value,
                    'code' => $error->code->value,
                    'message' => $error->message,
                ],
                $failure->errors,
            )),
            $failure instanceof BadRequestHttpException => self::envelope(400, [self::error('malformed_request', $failure->getMessage())]),
            $failure instanceof NotFoundHttpException, $failure instanceof MethodNotAllowedHttpException => self::notFound(),
            default => $this->logged($failure),
        };

        $event->setResponse($response);
        $event->stopPropagation();
    }

    private function logged(\Throwable $failure): JsonResponse
    {
        // The details name buckets, paths and libraries, so they go to the log, not to the client
        $this->logger->error('Request failed', ['exception' => $failure]);

        return self::serverError();
    }

    private static function notFound(): JsonResponse
    {
        return self::envelope(404, [self::error('not_found', 'Not found.')]);
    }

    /**
     * @return array{field: null, code: string, message: string}
     */
    private static function error(string $code, string $message): array
    {
        return ['field' => null, 'code' => $code, 'message' => $message];
    }

    /**
     * @param list<array<string, mixed>> $errors
     */
    private static function envelope(int $status, array $errors): JsonResponse
    {
        return Json::response($status, ['status' => 'error', 'errors' => $errors]);
    }
}
