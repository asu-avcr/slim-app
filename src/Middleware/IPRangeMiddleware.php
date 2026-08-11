<?php

declare(strict_types=1);

namespace SlimApp\Middleware;

use PhpIP\IP;
use PhpIP\IPBlock;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface as ResponseFactory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Views\Twig;
use SlimApp\Http\ClientIpResolver;


class IPRangeMiddleware implements MiddlewareInterface
// global middleware allowing requests from explicitly configured client IP addresses and ranges.
{
    protected ContainerInterface $container;
    protected ResponseFactory $response_factory;
    /** @var list<string> */
    protected array $allowed_hosts = [];
    /** @var list<string> */
    protected array $trusted_proxies = [];
    /** @var list<IP|IPBlock> */
    protected array $allowed_rules = [];
    protected ClientIpResolver $client_ip_resolver;


    public static function create(\Slim\App $app): static
    // create configured middleware using the application's container and response factory.
    {
        $container = $app->getContainer();
        if (!$container) throw new \RuntimeException('IP range middleware requires a container');

        $middleware = new static();
        $middleware->container = $container;
        $middleware->response_factory = $app->getResponseFactory();
        $middleware->configuration_load();
        return $middleware;
    }


    public function process(Request $request, RequestHandler $handler): Response
    // resolve the authoritative client IP and enforce the configured allow-list.
    {
        $client_ip = NULL;

        try {
            // forwarded metadata is considered only when the immediate peer is trusted
            $client_ip = $this->client_ip_resolver->resolve($request);
        } catch (\DomainException $e) {
            // malformed forwarding metadata from a trusted peer is invalid client input
            return $this->response_factory->createResponse()->withStatus(400);
        } catch (\Throwable $e) {
            return $this->response_internal_error($client_ip, $e);
        }

        // preserve downstream exception handling after authorization succeeds
        if ($this->address_matches_rules($client_ip, $this->allowed_rules)) {
            return $handler->handle($request);
        }

        try {
            // a recognized but unauthorized client is forbidden, not unauthenticated
            $response = $this->response_factory->createResponse();
            $twig = Twig::create(__DIR__ . '/../../templates');
            $response = $twig->render($response, 'http-errors/http-403-forbidden.twig.html', []);
            return $response->withStatus(403);
        } catch (\Throwable $e) {
            return $this->response_internal_error($client_ip, $e);
        }
    }


    protected function response_internal_error(?IP $client_ip, \Throwable $error): Response
    // log one middleware failure without forwarding metadata and return a fail-closed response.
    {
        if ($this->container->has('log')) {
            $this->container->get('log')->critical('Exception in ' . static::class, [
                'allowed_hosts' => $this->allowed_hosts,
                'trusted_proxies' => $this->trusted_proxies,
                'client_ip' => $client_ip?->humanReadable(),
                'error' => $error::class,
                'message' => $error->getMessage(),
            ]);
        }
        return $this->response_factory->createResponse()->withStatus(500);
    }


    protected function configuration_load(): void
    // validate and compile immutable network authorization configuration during setup.
    {
        $config = $this->container->get('config');
        $allowed_hosts = $config->get('application.allowed_hosts', []);
        $trusted_proxies = $config->get('application.trusted_proxies', []);
        if (!is_array($allowed_hosts) || !is_array($trusted_proxies)) {
            throw new \RuntimeException('invalid IP range middleware configuration');
        }

        // reject invalid entries before the application begins handling requests
        $this->allowed_rules = $this->address_rules_compile(
            $allowed_hosts,
            'application.allowed_hosts'
        );
        $this->allowed_hosts = array_values($allowed_hosts);
        $this->trusted_proxies = array_values($trusted_proxies);
        $this->client_ip_resolver = new ClientIpResolver($config);
    }


    /** @return list<IP|IPBlock> */
    protected function address_rules_compile(array $entries, string $config_path): array
    // validate and compile exact IP and CIDR rules without DNS or wildcard expansion.
    {
        $rules = [];

        // reject any invalid rule so configuration cannot partially authorize traffic
        foreach ($entries as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new \RuntimeException("invalid configuration: $config_path");
            }

            try {
                $entry = trim($entry);
                $rules[] = str_contains($entry, '/') ? IPBlock::create($entry) : IP::create($entry);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException("invalid configuration entry in $config_path", 0, $e);
            }
        }

        return $rules;
    }


    protected function address_matches_rules(IP $address, array $rules): bool
    // return whether an IP equals an exact rule or belongs to a same-family CIDR rule.
    {
        foreach ($rules as $rule) {
            if ($rule->getVersion() !== $address->getVersion()) continue;

            if ($rule instanceof IPBlock && $rule->containsIP($address)) return TRUE;
            if ($rule instanceof IP && $rule->numeric() === $address->numeric()) return TRUE;
        }

        return FALSE;
    }
}
