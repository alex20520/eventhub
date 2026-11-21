<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Yaml\Yaml;

#[TestDox('Соответствие маршрутов и OpenAPI')]
final class OpenApiRouteCoverageTest extends KernelTestCase
{
    #[TestDox('Пути и методы зарегистрированных продуктовых маршрутов совпадают с экспортом')]
    public function testEveryDeliveredProductRouteMatchesTheExport(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        $document = Yaml::parseFile(dirname(__DIR__, 2).'/openapi/eventhub.yaml');
        $this->assertRoutesMatchExport($router->getRouteCollection(), $document);
    }

    #[TestDox('Раздельные маршруты одного пути сохраняют все методы, включая HEAD, OPTIONS и TRACE')]
    public function testSeparateRoutesForTheSamePathKeepAllMethods(): void
    {
        $routes = new RouteCollection();
        $routes->add('read', new Route('/api/v1/events', methods: ['GET', 'HEAD']));
        $routes->add('write', new Route('/api/v1/events', methods: ['POST', 'PUT', 'PATCH', 'DELETE']));
        $routes->add('other', new Route('/api/v1/events', methods: ['GET', 'OPTIONS', 'TRACE']));
        $routes->add('health', new Route('/health', methods: ['GET']));

        $this->assertRoutesMatchExport($routes, ['paths' => ['/api/v1/events' => [
            'parameters' => [],
            'get' => [],
            'head' => [],
            'post' => [],
            'put' => [],
            'patch' => [],
            'delete' => [],
            'options' => [],
            'trace' => [],
        ]]]);
    }

    #[TestDox('Неописанный метод обнаруживается, даже если следующий маршрут того же пути описан')]
    public function testMissingMethodIsRejectedWhenAnotherRouteUsesTheSamePath(): void
    {
        $routes = new RouteCollection();
        $routes->add('create', new Route('/api/v1/events', methods: ['POST']));
        $routes->add('list', new Route('/api/v1/events', methods: ['GET']));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Product routes and OpenAPI operations must be updated together');
        $this->assertRoutesMatchExport($routes, ['paths' => ['/api/v1/events' => ['get' => []]]]);
    }

    private function assertRoutesMatchExport(RouteCollection $collection, array $document): void
    {
        $routes = [];
        foreach ($collection as $route) {
            $path = $route->getPath();
            if (str_starts_with($path, '/api/v1/')) {
                $routes[$path] = array_values(array_unique([
                    ...($routes[$path] ?? []),
                    ...array_map('strtolower', $route->getMethods()),
                ]));
                sort($routes[$path]);
            }
        }

        $operations = [];
        foreach ($document['paths'] ?? [] as $path => $pathItem) {
            $methods = array_intersect_key($pathItem, array_flip(['delete', 'get', 'head', 'options', 'patch', 'post', 'put', 'trace']));
            $operations[$path] = array_keys($methods);
            sort($operations[$path]);
        }

        ksort($routes);
        ksort($operations);
        self::assertSame($routes, $operations, 'Product routes and OpenAPI operations must be updated together');
    }
}
