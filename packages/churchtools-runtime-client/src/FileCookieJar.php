<?php

declare(strict_types=1);

namespace StevenBuehner\ChurchtoolsRuntimeClient;

use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use RuntimeException;
use Throwable;

class FileCookieJar extends CookieJar
{
    private string $filename;
    private string $savedCookies = '[]';

    public function __construct(string $cookieFile, private bool $storeSessionCookies = true)
    {
        parent::__construct();
        $this->filename = self::privatePath($cookieFile);
        if (self::privateFileExists($this->filename)) {
            $this->load($this->filename);
        }
    }

    public function __destruct()
    {
        try {
            $cookies = $this->encodeCookies();
            if ($cookies !== $this->savedCookies) {
                $this->writeCookies($this->filename, $cookies);
            }
        } catch (Throwable) {
            // Call save() explicitly when persistence errors must reach the caller.
        }
    }

    public function save($filename = null): void
    {
        $filename = $filename === null ? $this->filename : self::privatePath((string) $filename);
        $cookies = $this->encodeCookies();
        $this->writeCookies($filename, $cookies);
        if ($filename === $this->filename) {
            $this->savedCookies = $cookies;
        }
    }

    public function load($filename): void
    {
        $filename = self::privatePath((string) $filename);
        if (!self::privateFileExists($filename)) {
            throw new RuntimeException("Unable to load cookie file: {$filename}");
        }

        $json = @file_get_contents($filename);
        if ($json === false) {
            throw new RuntimeException("Unable to load cookie file: {$filename}");
        }
        $data = $json === '' ? [] : json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException("Invalid cookie file: {$filename}");
        }
        $cookies = [];
        foreach ($data as $cookie) {
            if (!$cookie instanceof \stdClass) {
                throw new RuntimeException("Invalid cookie entry in file: {$filename}");
            }
            $cookies[] = new SetCookie((array) $cookie);
        }
        foreach ($cookies as $cookie) {
            $this->setCookie($cookie);
        }
        if ($filename === $this->filename) {
            $this->savedCookies = $this->encodeCookies();
        }
    }

    private function encodeCookies(): string
    {
        $data = [];
        foreach ($this as $cookie) {
            if (self::shouldPersist($cookie, $this->storeSessionCookies)) {
                $data[] = $cookie->toArray();
            }
        }

        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function writeCookies(string $filename, string $cookies): void
    {
        $filename = self::privatePath($filename);
        self::privateFileExists($filename);
        $directory = dirname($filename);
        $temporary = @tempnam($directory, '.cookies-');
        if ($temporary === false) {
            throw new RuntimeException("Unable to create a temporary cookie file in: {$directory}");
        }

        try {
            if (dirname($temporary) !== $directory
                || !@chmod($temporary, 0600)
                || @file_put_contents($temporary, $cookies) !== strlen($cookies)
                || !@rename($temporary, $filename)
            ) {
                throw new RuntimeException("Unable to atomically save cookie file: {$filename}");
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function privatePath(string $filename): string
    {
        if ($filename === '' || in_array(basename($filename), ['', '.', '..'], true)) {
            throw new RuntimeException('Invalid cookie filename.');
        }
        $directory = realpath(dirname($filename));
        if ($directory !== false) {
            clearstatcache(false, $directory);
        }
        $mode = $directory === false ? false : @fileperms($directory);
        if ($mode === false || !is_dir($directory) || (DIRECTORY_SEPARATOR === '/' && ($mode & 0077) !== 0)) {
            throw new RuntimeException('The cookie directory must exist and be accessible only to its owner.');
        }

        return rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($filename);
    }

    private static function privateFileExists(string $filename): bool
    {
        clearstatcache(true, $filename);
        $stat = @lstat($filename);
        if ($stat === false) {
            return false;
        }
        if (($stat['mode'] & 0170000) !== 0100000
            || $stat['nlink'] !== 1
            || (DIRECTORY_SEPARATOR === '/' && ($stat['mode'] & 0077) !== 0)
        ) {
            throw new RuntimeException("Cookie file must be a private regular file: {$filename}");
        }

        return true;
    }
}
