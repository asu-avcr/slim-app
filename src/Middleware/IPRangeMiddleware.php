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


class IPRangeMiddleware implements MiddlewareInterface
// global middleware allowing requests from explicitly configured client IP addresses and ranges.
{
    protected const FORWARDED_FOR_MAX_LENGTH = 2048;
    protected const FORWARDED_FOR_MAX_HOPS = 32;

    protected ContainerInterface $container;
    protected ResponseFactory $response_factory;
    /** @var list<string> */
    protected array $allowed_hosts = [];
    /** @var list<string> */
    protected array $trusted_proxies = [];
    /** @var list<IP|IPBlock> */
    protected array $allowed_rules = [];
    /** @var list<IP|IPBlock> */
    protected array $trusted_proxy_rules = [];
    protected ?string $client_ip_header = NULL;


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
            $client_ip = $this->client_ip_resolve(
                $request,
                $this->trusted_proxy_rules,
                $this->client_ip_header
            );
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
        $client_ip_header = $config->get('application.client_ip_header');
        if (!is_array($allowed_hosts) || !is_array($trusted_proxies)) {
            throw new \RuntimeException('invalid IP range middleware configuration');
        }
        if ($client_ip_header !== NULL && $client_ip_header !== 'X-Forwarded-For') {
            throw new \RuntimeException('invalid configuration: application.client_ip_header');
        }

        // reject invalid entries before the application begins handling requests
        $this->allowed_rules = $this->address_rules_compile(
            $allowed_hosts,
            'application.allowed_hosts'
        );
        $this->trusted_proxy_rules = $this->address_rules_compile(
            $trusted_proxies,
            'application.trusted_proxies'
        );
        $this->allowed_hosts = array_values($allowed_hosts);
        $this->trusted_proxies = array_values($trusted_proxies);
        $this->client_ip_header = $client_ip_header;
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


    protected function client_ip_resolve(Request $request, array $trusted_proxy_rules, ?string $header): IP
    // resolve the first untrusted address walking right-to-left from the immediate network peer.
    {
        $remote_address = $request->getServerParams()['REMOTE_ADDR'] ?? NULL;
        if (!is_string($remote_address) || filter_var($remote_address, FILTER_VALIDATE_IP) === FALSE) {
            throw new \RuntimeException('request REMOTE_ADDR is missing or invalid');
        }
        $client_ip = IP::create($remote_address);

        // ignore all forwarding headers unless both the header and immediate peer are trusted
        if ($header === NULL || !$this->address_matches_rules($client_ip, $trusted_proxy_rules)) {
            return $client_ip;
        }

        $header_values = $request->getHeader($header);
        if ($header_values === []) return $client_ip;
        if (count($header_values) !== 1) {
            throw new \DomainException('multiple forwarded client address fields');
        }

        $forwarded_ips = $this->forwarded_for_parse($header_values[0]);

        // discard trusted proxy hops; stop at the first untrusted address
        for ($index = count($forwarded_ips) - 1; $index >= 0; $index--) {
            if (!$this->address_matches_rules($client_ip, $trusted_proxy_rules)) break;
            $client_ip = $forwarded_ips[$index];
        }

        return $client_ip;
    }


    /** @return list<IP> */
    protected function forwarded_for_parse(string $header_value): array
    // parse a bounded X-Forwarded-For chain containing only unambiguous IP literals.
    {
        if (strlen($header_value) > static::FORWARDED_FOR_MAX_LENGTH) {
            throw new \DomainException('forwarded client address field is too long');
        }

        $entries = explode(',', $header_value);
        if (count($entries) > static::FORWARDED_FOR_MAX_HOPS) {
            throw new \DomainException('forwarded client address chain is too long');
        }

        // ports, hostnames, obfuscated identifiers, empty hops, and zone IDs are not accepted
        $addresses = [];
        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry === '' || filter_var($entry, FILTER_VALIDATE_IP) === FALSE) {
                throw new \DomainException('invalid forwarded client address');
            }
            $addresses[] = IP::create($entry);
        }

        return $addresses;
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
