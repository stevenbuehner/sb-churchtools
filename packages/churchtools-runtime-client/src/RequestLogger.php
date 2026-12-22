<?php

declare(strict_types=1);

namespace StevenBuehner\ChurchtoolsRuntimeClient;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/** @internal */
final class RequestLogger
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $start = hrtime(true);
            $method = $request->getMethod();
            $context = [
                'request_id' => bin2hex(random_bytes(8)),
                'method' => in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)
                    ? $method
                    : 'OTHER',
            ];

            return $handler($request, $options)->then(
                function (ResponseInterface $response) use ($context, $start): ResponseInterface {
                    $status = $response->getStatusCode();
                    $this->log(
                        $status >= 400 ? LogLevel::WARNING : LogLevel::DEBUG,
                        'ChurchTools HTTP request completed',
                        $context + ['status_code' => $status, 'duration_ms' => (hrtime(true) - $start) / 1e6],
                    );
                    return $response;
                },
                function ($reason) use ($context, $start): PromiseInterface {
                    $this->log(
                        LogLevel::WARNING,
                        'ChurchTools HTTP request failed',
                        $context + ['duration_ms' => (hrtime(true) - $start) / 1e6],
                    );
                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    private function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable) {
            // Logging failures must not replace the HTTP response or transport error.
        }
    }
}
