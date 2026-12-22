<?php

declare(strict_types=1);

namespace StevenBuehner\ChurchtoolsRuntimeClient;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Middleware;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal */
final class RetryPolicy
{
    private const MAX_DELAY_MS = 30_000;

    public function __construct(private int $maxRetries)
    {
        if ($maxRetries < 0 || $maxRetries > 5) {
            throw new InvalidArgumentException('maxRetries must be between 0 and 5.');
        }
    }

    public function __invoke(callable $handler): callable
    {
        $retryHandler = Middleware::retry(
            fn (int $retries, RequestInterface $request, ?ResponseInterface $response): bool =>
                $retries < $this->maxRetries
                && $response !== null
                && in_array($response->getStatusCode(), [429, 503], true)
                && (self::retryAfterMs($response) ?? 0) <= self::MAX_DELAY_MS,
            static fn (int $attempt, ResponseInterface $response): int =>
                self::retryAfterMs($response) ?? random_int(125, 250 * (2 ** ($attempt - 1))),
        )($handler);

        return static function (RequestInterface $request, array $options) use ($handler, $retryHandler) {
            if (($options['churchtools_retry'] ?? true) === false
                || !in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)
                || $request->getBody()->getSize() !== 0
                || isset($options[RequestOptions::SINK])
                || isset($options[RequestOptions::ON_HEADERS])
                || !empty($options[RequestOptions::STREAM])
            ) {
                return $handler($request, $options);
            }

            return $retryHandler($request, $options);
        };
    }

    private static function retryAfterMs(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^[0-9]+$/D', $value) === 1) {
            return (int) min(self::MAX_DELAY_MS + 1, (float) $value * 1000);
        }

        if (strlen($value) > 40 || preg_match('/[^a-zA-Z0-9 ,:-]/', $value) === 1) {
            return null;
        }

        $gmt = new DateTimeZone('GMT');
        $value = preg_replace('/ +/', ' ', $value);
        foreach (['!D, d M Y H:i:s T', '!l, d-M-y H:i:s T', '!D M j H:i:s Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, $gmt);
            if ($date !== false && DateTimeImmutable::getLastErrors() === false) {
                return (int) min(self::MAX_DELAY_MS + 1, max(0, $date->getTimestamp() - time()) * 1000);
            }
        }

        return null;
    }
}
