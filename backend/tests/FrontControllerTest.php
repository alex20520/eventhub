<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[BackupGlobals(true)]
#[TestDox('Доверие к прокси при динамической адресации Docker')]
final class FrontControllerTest extends TestCase
{
    public static function proxyCases(): iterable
    {
        yield 'resolved proxy' => ['localhost', '127.0.0.1', '198.51.100.23'];
        yield 'resolved adapter in configured list' => ['eventhub-proxy.invalid, localhost', '127.0.0.1', '198.51.100.23'];
        yield 'list does not trust direct clients' => ['localhost,localhost', '192.0.2.45', '192.0.2.45'];
        yield 'list of failed hosts does not trust the peer' => ['eventhub-proxy.invalid, eventhub-frontend.invalid', '127.0.0.1', '127.0.0.1'];
        yield 'direct client cannot spoof headers' => ['localhost', '192.0.2.45', '192.0.2.45'];
        yield 'DNS failure does not trust the peer' => ['eventhub-proxy.invalid', '127.0.0.1', '127.0.0.1'];
        yield 'explicit deployment configuration still works' => [null, '192.0.2.10', '198.51.100.23'];
    }

    #[DataProvider('proxyCases')]
    #[TestDox('Доверие к прокси настраивается без фиксированной подсети Docker: $_dataName')]
    public function testProxyTrust(?string $hostname, string $peer, string $expectedClient): void
    {
        $oldProxies = Request::getTrustedProxies();
        $oldHeaders = Request::getTrustedHeaderSet();
        Request::setTrustedProxies([], 0);
        $_SERVER['SYMFONY_TRUSTED_PROXIES'] = $_ENV['SYMFONY_TRUSTED_PROXIES'] = '192.0.2.10';
        // The dev environment uses deployment proxy settings; test has a fixed test peer.
        $factory = require dirname(__DIR__).'/public/index.php';
        $kernel = $factory(['APP_ENV' => 'dev', 'APP_DEBUG' => false, 'TRUSTED_PROXY_HOST' => $hostname]);

        try {
            $kernel->boot();
            $request = Request::create('/', server: [
                'REMOTE_ADDR' => $peer,
                'HTTP_X_FORWARDED_FOR' => '198.51.100.23',
            ]);
            self::assertSame($expectedClient, $request->getClientIp());
        } finally {
            $kernel->shutdown();
            Request::setTrustedProxies($oldProxies, $oldHeaders);
        }
    }
}
