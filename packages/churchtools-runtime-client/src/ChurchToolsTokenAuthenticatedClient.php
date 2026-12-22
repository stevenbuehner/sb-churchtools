<?php

declare(strict_types=1);

namespace StevenBuehner\ChurchtoolsRuntimeClient;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJarInterface;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

class ChurchToolsTokenAuthenticatedClient extends Client implements ChurchToolsClientInterface
{
    private CookieJarInterface $cookieJar;

    public function __construct(ClientConfigInterface $config, CookieJarInterface $cookieJar, array $nativeParams = [])
    {
        $origin = Utils::uriFor($config->getHost());
        $params = array_merge([
            'base_uri' => $origin->withPath(rtrim($origin->getPath(), '/') . '/'),
            'cookies' => $cookieJar,
        ], $nativeParams);
        $handler = $params['handler'] ?? HandlerStack::create();
        $stack = $handler instanceof HandlerStack ? clone $handler : new HandlerStack($handler);
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use ($config, $origin): RequestInterface {
            $uri = $request->getUri();
            if ($origin->getHost() === ''
                || $uri->getScheme() !== $origin->getScheme()
                || $uri->getHost() !== $origin->getHost()
                || $uri->getPort() !== $origin->getPort()
                || $request->hasHeader('Authorization')
                || array_key_exists('login_token', Query::parse($uri->getQuery()))
            ) {
                return $request;
            }

            $token = $config->getAccessToken();
            return $token === '' ? $request : $request->withHeader('Authorization', 'Login ' . $token);
        }), 'churchtools_login_token');
        $params['handler'] = $stack;
        parent::__construct($params);
        $this->cookieJar = $cookieJar;
    }

    public function login(): bool
    {
        return true;
    }

    public function logout(): void
    {
        $this->cookieJar->clear();
    }
}

