<?php declare(strict_types=1);

namespace MonkeysLegion\GraphQL\Provider;

use MonkeysLegion\Contracts\AbstractServiceProvider;
use MonkeysLegion\Core\Attribute\Provider;
use MonkeysLegion\DI\ContainerBuilder;
use MonkeysLegion\Env\EnvManager;
use MonkeysLegion\Env\Loaders\DotenvLoader;
use MonkeysLegion\Env\Repositories\NativeEnvRepository;
use MonkeysLegion\GraphQL\Builder\ArgumentBuilder;
use MonkeysLegion\GraphQL\Builder\EnumBuilder;
use MonkeysLegion\GraphQL\Builder\FieldBuilder;
use MonkeysLegion\GraphQL\Builder\InputTypeBuilder;
use MonkeysLegion\GraphQL\Builder\SchemaBuilder;
use MonkeysLegion\GraphQL\Builder\TypeBuilder;
use MonkeysLegion\GraphQL\Cache\SchemaCache;
use MonkeysLegion\GraphQL\Cache\SchemaCacheWarmer;
use MonkeysLegion\GraphQL\Config\GraphQLConfig;
use MonkeysLegion\GraphQL\Error\ErrorHandler;
use MonkeysLegion\GraphQL\Executor\BatchExecutor;
use MonkeysLegion\GraphQL\Executor\QueryExecutor;
use MonkeysLegion\GraphQL\Http\GraphiQLMiddleware;
use MonkeysLegion\GraphQL\Http\GraphQLMiddleware;
use MonkeysLegion\GraphQL\Http\RequestParser;
use MonkeysLegion\GraphQL\Loader\DataLoaderRegistry;
use MonkeysLegion\GraphQL\Resolver\ResolverFactory;
use MonkeysLegion\GraphQL\Scanner\AttributeScanner;
use MonkeysLegion\GraphQL\Security\PersistedQueries;
use MonkeysLegion\GraphQL\Security\RateLimiter;
use MonkeysLegion\GraphQL\Subscription\InMemoryPubSub;
use MonkeysLegion\GraphQL\Subscription\PubSubInterface;
use MonkeysLegion\GraphQL\Subscription\SubscriptionManager;
use MonkeysLegion\GraphQL\Subscription\SubscriptionServer;
use MonkeysLegion\GraphQL\Subscription\WsAuthenticator;
use MonkeysLegion\GraphQL\Upload\UploadMiddleware;
use MonkeysLegion\GraphQL\Validation\InputValidator;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Mlc\Loader;
use MonkeysLegion\Mlc\Parsers\MlcParser;
use MonkeysLegion\Router\RouteCollection;
use MonkeysLegion\Router\Router;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Auto-registered service provider for MonkeysLegion-GraphQL.
 *
 * Registers all GraphQL services, middleware, and commands into
 * the MonkeysLegion DI container.
 */
#[Provider]
final class GraphQLProvider extends AbstractServiceProvider
{
    /** @var object|null Logger instance (MonkeysLoggerInterface if available) */
    private static ?object $logger = null;

    public function getDefinitions(): array
    {
        $builder = new ContainerBuilder();
        self::define($builder, static fn(ContainerInterface $c): array => $c->has(Config::class)
            ? $c->get(Config::class)->toArray()
            : []);

        return $builder->build()->getDefinitions();
    }

    /** Register the routes after the framework's container has been built. */
    public function register(): void
    {
        $this->boot(\MonkeysLegion\DI\Container::instance());
    }

    public function boot(ContainerInterface $container): void
    {
        $container->get('graphql.facade');
        $container->get('graphql.routes');
    }

    /** Register services in an explicitly managed standalone container. */
    public static function registerStandalone(string $root, ContainerBuilder $builder): void
    {
        self::define($builder, static function () use ($root): array {
            if (!is_file($root . '/config/graphql.mlc')) {
                return [];
            }

            $env = new EnvManager(new DotenvLoader(), new NativeEnvRepository());
            $loader = new Loader(new MlcParser($env, $root), $root . '/config');

            return $loader->loadOne('graphql', useCache: false)->toArray();
        });
    }

    /** @param \Closure(ContainerInterface): array<string, mixed> $config */
    private static function define(ContainerBuilder $c, \Closure $config): void
    {
        $c->set(GraphQLConfig::class, static fn(ContainerInterface $di): GraphQLConfig => new GraphQLConfig(
            self::flattenConfig($config($di)),
        ));

        // --- Scanner ---
        $c->set(AttributeScanner::class, static fn() => new AttributeScanner());

        // --- Builders ---
        $c->set(ArgumentBuilder::class, static fn() => new ArgumentBuilder());
        $c->set(EnumBuilder::class, static fn() => new EnumBuilder());
        $c->set(FieldBuilder::class, static fn(ContainerInterface $di) => new FieldBuilder(
            $di->get(ArgumentBuilder::class),
            $di,
        ));
        $c->set(InputTypeBuilder::class, static fn(ContainerInterface $di) => new InputTypeBuilder(
            $di->get(ArgumentBuilder::class),
        ));
        $c->set(TypeBuilder::class, static fn(ContainerInterface $di) => new TypeBuilder(
            $di->get(FieldBuilder::class),
        ));
        $c->set(SchemaBuilder::class, static fn(ContainerInterface $di) => new SchemaBuilder(
            $di->get(AttributeScanner::class),
            $di->get(TypeBuilder::class),
            $di->get(EnumBuilder::class),
            $di->get(InputTypeBuilder::class),
            $di->get(ArgumentBuilder::class),
            $di,
        ));

        // --- Error Handling ---
        $c->set(ErrorHandler::class, static fn(ContainerInterface $di) => new ErrorHandler(
            $di->get(GraphQLConfig::class)->debugMode(),
        ));

        // --- Execution ---
        $c->set(QueryExecutor::class, static fn(ContainerInterface $di) => new QueryExecutor(
            $di->get(ErrorHandler::class),
        ));
        $c->set(BatchExecutor::class, static fn(ContainerInterface $di) => new BatchExecutor(
            $di->get(QueryExecutor::class),
        ));

        // --- HTTP ---
        $c->set(RequestParser::class, static fn() => new RequestParser());
        $c->set(GraphQLMiddleware::class, static fn(ContainerInterface $di) => new GraphQLMiddleware(
            $di->get(GraphQLConfig::class),
            $di->get(SchemaBuilder::class),
            $di->get(QueryExecutor::class),
            $di->get(RequestParser::class),
            $di,
        ));
        $c->set(GraphiQLMiddleware::class, static fn(ContainerInterface $di) => new GraphiQLMiddleware(
            $di->get(GraphQLConfig::class),
        ));

        // --- Upload ---
        $c->set(UploadMiddleware::class, static fn() => new UploadMiddleware());

        // --- Resolver ---
        $c->set(ResolverFactory::class, static fn(ContainerInterface $di) => new ResolverFactory($di));

        // --- DataLoader ---
        $c->set(DataLoaderRegistry::class, static fn() => new DataLoaderRegistry());

        // --- Validation ---
        $c->set(InputValidator::class, static fn() => new InputValidator());

        // --- Cache (conditional on PSR-16 availability) ---
        $c->set(SchemaCache::class, static function (ContainerInterface $di): ?SchemaCache {
            if (!$di->has(CacheInterface::class)) {
                return null;
            }
            $config = $di->get(GraphQLConfig::class);
            return new SchemaCache(
                $di->get(CacheInterface::class),
                $config->schemaCacheTtl(),
            );
        });
        $c->set(SchemaCacheWarmer::class, static function (ContainerInterface $di): ?SchemaCacheWarmer {
            $cache = $di->get(SchemaCache::class);
            if ($cache === null) {
                return null;
            }
            return new SchemaCacheWarmer(
                $di->get(SchemaBuilder::class),
                $cache,
                $di->get(GraphQLConfig::class),
            );
        });

        // --- Security (conditional on PSR-16 cache) ---
        $c->set(PersistedQueries::class, static function (ContainerInterface $di): ?PersistedQueries {
            if (!$di->has(CacheInterface::class)) {
                return null;
            }
            return new PersistedQueries($di->get(CacheInterface::class));
        });
        $c->set(RateLimiter::class, static function (ContainerInterface $di): ?RateLimiter {
            if (!$di->has(CacheInterface::class)) {
                return null;
            }
            $config = $di->get(GraphQLConfig::class);
            return new RateLimiter(
                $di->get(CacheInterface::class),
                $config->rateLimitMaxRequests(),
                $config->rateLimitWindowSeconds(),
            );
        });

        // --- Subscriptions ---
        $c->set(PubSubInterface::class, static function (ContainerInterface $di): PubSubInterface {
            $config = $di->get(GraphQLConfig::class);
            $driver = $config->subscriptionDriver();

            if ($driver === 'redis' && extension_loaded('redis')) {
                return new \MonkeysLegion\GraphQL\Subscription\RedisPubSub(
                    $config->redisDsn(),
                );
            }

            return new InMemoryPubSub();
        });
        $c->set(WsAuthenticator::class, static fn() => new WsAuthenticator());
        $c->set(SubscriptionManager::class, static fn(ContainerInterface $di) => new SubscriptionManager(
            $di->get(PubSubInterface::class),
        ));
        $c->set(SubscriptionServer::class, static fn(ContainerInterface $di) => new SubscriptionServer(
            $di->get(SubscriptionManager::class),
            $di->get(WsAuthenticator::class),
        ));

        // --- Route Registration (monkeyslegion-router integration) ---
        $c->set('graphql.routes', static function (ContainerInterface $di): bool {
            if (!$di->has(RouteCollection::class)) {
                return false;
            }

            $router = $di->get(Router::class);
            $config = $di->get(GraphQLConfig::class);
            $endpoint = $config->endpoint();

            // Register GraphQL endpoint (POST for queries/mutations, GET for simple queries)
            $graphqlHandler = static function (\Psr\Http\Message\ServerRequestInterface $request) use ($di): \Psr\Http\Message\ResponseInterface {
                $middleware = $di->get(GraphQLMiddleware::class);
                $passthrough = new class implements \Psr\Http\Server\RequestHandlerInterface {
                    public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
                    {
                        return new \Nyholm\Psr7\Response(404, [], 'Not Found');
                    }
                };
                return $middleware->process($request, $passthrough);
            };

            $router->post($endpoint, $graphqlHandler, 'graphql');
            $router->get($endpoint, $graphqlHandler, 'graphql.get');

            // Register GraphiQL endpoint (GET only, dev environment)
            if ($config->graphiqlEnabled()) {
                $graphiqlEndpoint = $config->graphiqlEndpoint();
                $graphiqlHandler = static function (\Psr\Http\Message\ServerRequestInterface $request) use ($di): \Psr\Http\Message\ResponseInterface {
                    $middleware = $di->get(GraphiQLMiddleware::class);
                    $passthrough = new class implements \Psr\Http\Server\RequestHandlerInterface {
                        public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
                        {
                            return new \Nyholm\Psr7\Response(404, [], 'Not Found');
                        }
                    };
                    return $middleware->process($request, $passthrough);
                };
                $router->get($graphiqlEndpoint, $graphiqlHandler, 'graphiql');
            }

            return true;
        });

        // --- GraphQL Facade Bootstrapping ---
        $c->set('graphql.facade', static function (ContainerInterface $di): bool {
            \MonkeysLegion\GraphQL\GraphQL::setContainer($di);
            return true;
        });

        if (self::$logger !== null && method_exists(self::$logger, 'info')) {
            self::$logger->info('[GraphQL] Provider registered');
        }
    }

    /**
     * Set the logger instance.
     *
     * @param object $logger Logger instance (MonkeysLoggerInterface)
     *
     * @return void
     */
    public static function setLogger(object $logger): void
    {
        self::$logger = $logger;
    }

    /**
     * Flatten a nested array into dot-notation keys.
     *
     * E.g. ['graphql' => ['endpoint' => '/gql']] → ['graphql.endpoint' => '/gql']
     *
     * @param array<string, mixed> $data   Nested config data
     * @param string               $prefix Dot-notation prefix for recursion
     *
     * @return array<string, mixed>
     */
    private static function flattenConfig(array $data, string $prefix = ''): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $fullKey = $prefix !== '' ? $prefix . '.' . $key : $key;

            if (is_array($value) && !array_is_list($value)) {
                $result = array_merge($result, self::flattenConfig($value, $fullKey));
            } else {
                $result[$fullKey] = $value;
            }
        }

        return $result;
    }
}
