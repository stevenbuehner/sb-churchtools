<?php

declare(strict_types=1);

namespace StevenBuehner\ChurchtoolsRuntimeClient;

use GuzzleHttp\RequestOptions;
use RuntimeException;
use UnexpectedValueException;

class ChurchToolsUserAuthenticatedClient extends AbstractChurchToolsClient
{
    public function login(): bool
    {
        if ($this->isAuthenticated()) {
            return true;
        }

        $response = $this->authRequest('POST', '/login', [
            RequestOptions::JSON => [
                'username' => $this->config->getUsername(),
                'password' => $this->config->getPassword(),
            ],
        ]);

        $status = $response->getStatusCode();
        if ($status === 400) {
            return false;
        }
        if ($status !== 200) {
            throw new RuntimeException("ChurchTools POST /login returned HTTP {$status}.", $status);
        }

        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        return match ($data['data']['status'] ?? null) {
            'success' => $this->isAuthenticated(),
            'totp', 'twoFactorSetup' => false,
            default => throw new UnexpectedValueException('ChurchTools POST /login returned an unknown login status.'),
        };
    }
}
