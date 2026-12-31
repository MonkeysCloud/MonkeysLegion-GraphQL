<?php

declare(strict_types=1);

namespace MonkeysLegion\GraphQL\Tests\Integration;

use MonkeysLegion\Core\Attribute\Provider;
use MonkeysLegion\DI\Container;
use MonkeysLegion\DI\ContainerBuilder;
use MonkeysLegion\GraphQL\Config\GraphQLConfig;
use MonkeysLegion\GraphQL\Http\GraphQLMiddleware;
use MonkeysLegion\GraphQL\Provider\GraphQLProvider;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Router\RouteCollection;
use MonkeysLegion\Router\Router;
use PHPUnit\Framework\TestCase;

final class GraphQLProviderTest extends TestCase
{
    public function testProviderUsesFrameworkConfigAndRegistersRoutes(): void
    {
        $provider = new GraphQLProvider();
        $metadata = (new \ReflectionClass($provider))->getAttributes(Provider::class);
        self::assertSame('all', $metadata[0]->newInstance()->context);
        $routes = new RouteCollection();
        $container = (new ContainerBuilder())
            ->set(Config::class, new Config(['graphql' => ['endpoint' => '/custom-graphql']]))
            ->set(RouteCollection::class, $routes)
            ->set(Router::class, new Router($routes))
            ->addDefinitions($provider->getDefinitions())
            ->build();
        $previous = Container::instance();
        Container::setInstance($container);
        try {
            $provider->register();
            self::assertSame('/custom-graphql', $container->get(GraphQLConfig::class)->endpoint());
            self::assertTrue($routes->hasName('graphql'));
            self::assertTrue($routes->hasName('graphql.get'));
            self::assertInstanceOf(GraphQLMiddleware::class, $container->get(GraphQLMiddleware::class));
        } finally {
            Container::setInstance($previous);
        }
    }

    public function testStandaloneProviderLoadsMlc3Config(): void
    {
        $root = sys_get_temp_dir() . '/ml-graphql-' . bin2hex(random_bytes(8));
        mkdir($root . '/config', 0700, true);
        $file = $root . '/config/graphql.mlc';
        file_put_contents($file, "graphql {\n    endpoint = \"/standalone-graphql\"\n}\n");
        try {
            $builder = new ContainerBuilder();
            GraphQLProvider::registerStandalone($root, $builder);
            self::assertSame('/standalone-graphql', $builder->build()->get(GraphQLConfig::class)->endpoint());
        } finally {
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }
}
