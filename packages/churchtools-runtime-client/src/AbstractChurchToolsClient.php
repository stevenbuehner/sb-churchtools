<?php

declare(strict_types=1);

namespace StevenBuehner\ChurchtoolsRuntimeClient;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJarInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use UnexpectedValueException;

/** @internal */
abstract class AbstractChurchToolsClient extends Client implements ChurchToolsClientInterface
{
    private CookieJarInterface $cookieJar;

    public function __construct(
        protected ClientConfigInterface $config,
        CookieJarInterface $cookieJar,
        array $nativeParams = [],
        int $maxRetries = 2,
        ?LoggerInterface $logger = null,
    ) {
        $this->cookieJar = ($nativeParams['cookies'] ?? null) instanceof CookieJarInterface
            ? $nativeParams['cookies']
            : $cookieJar;
        $params = array_replace([
            RequestOptions::COOKIES => $this->cookieJar,
            RequestOptions::CONNECT_TIMEOUT => 5.0,
            RequestOptions::TIMEOUT => 30.0,
        ], $nativeParams);

        $retryPolicy = new RetryPolicy($maxRetries);
        if ($maxRetries > 0 || $logger !== null) {
            $handler = $params['handler'] ?? null;
            $stack = $handler instanceof HandlerStack ? clone $handler : HandlerStack::create($handler);
            if ($logger !== null) {
                $stack->push(new RequestLogger($logger), 'churchtools_log');
            }
            if ($maxRetries > 0) {
                $stack->push($retryPolicy, 'churchtools_retry');
            }
            $params['handler'] = $stack;
        }
        parent::__construct($params);
    }

    public function isAuthenticated(): bool
    {
        $response = $this->authRequest('GET', '/whoami');
        $status = $response->getStatusCode();
        if ($status === 401) {
            return false;
        }
        if ($status !== 200) {
            throw new RuntimeException("ChurchTools GET /whoami returned HTTP {$status}.", $status);
        }

        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $personId = $data['data']['id'] ?? null;
        if (!is_int($personId)) {
            throw new UnexpectedValueException('ChurchTools GET /whoami did not return a person ID.');
        }

        // ChurchTools can answer anonymous requests with HTTP 200 and a public user ID.
        return $personId > 0;
    }

    public function logout(): void
    {
        try {
            $status = $this->authRequest('POST', '/logout')->getStatusCode();
            if ($status !== 204 && $status !== 401) {
                throw new RuntimeException("ChurchTools POST /logout returned HTTP {$status}.", $status);
            }
        } finally {
            $this->cookieJar->clear();
            if ($this->cookieJar instanceof FileCookieJar) {
                $this->cookieJar->save();
            }
        }
    }

    protected function authRequest(string $method, string $path, array $options = []): ResponseInterface
    {
        return $this->request($method, rtrim($this->config->getHost(), '/') . $path, $options + [
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::COOKIES => $this->cookieJar,
            RequestOptions::HTTP_ERRORS => false,
        ]);
    }
}
