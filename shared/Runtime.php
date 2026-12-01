<?php

declare(strict_types=1);

namespace Daily\Shared;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class Runtime
{
    public static function secret(string $name): string
    {
        $setting = match ($name) {
            'application' => 'CARRIER_APPLICATION_ID_FILE',
            'password' => 'CARRIER_PASSWORD_FILE',
            'db' => 'DB_PASSWORD_FILE',
        };
        $path = getenv($setting) ?: '/run/config/'.$name;
        $secret = trim((string) file_get_contents($path));
        if ($secret === '') {
            throw new \RuntimeException('Missing runtime configuration');
        }
        return $secret;
    }

    public static function database(): Connection
    {
        return DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => 'db', 'dbname' => getenv('DAILY_DB') ?: 'daily',
            'user' => getenv('APP_ROLE'), 'password' => self::secret('db'),
        ]);
    }

    public static function http(string $url): HttpClientInterface
    {
        return HttpClient::createForBaseUri($url, ['timeout' => 5, 'max_duration' => 8, 'max_redirects' => 0]);
    }
}
