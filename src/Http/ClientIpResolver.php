<?php

declare(strict_types=1);

namespace SlimApp\Http;

use PhpIP\IP;
use PhpIP\IPBlock;
use Psr\Http\Message\ServerRequestInterface;


class ClientIpResolver
// Resolve one authoritative client IP across explicitly trusted reverse proxies.
{
    protected const FORWARDED_FOR_MAX_LENGTH = 2048;
    protected const FORWARDED_FOR_MAX_HOPS = 32;

    /** @var list<IP|IPBlock> */
    protected array $trusted_proxy_rules = [];
    protected ?string $client_ip_header = NULL;


    public function __construct(object $config)
    // Validate and compile the shared client identity configuration.
    {
        if (!method_exists($config, 'get')) {
            throw new \RuntimeException('client IP resolver requires a configuration service');
        }

        $trusted_proxies = $config->get('application.trusted_proxies', []);
        $client_ip_header = $config->get('application.client_ip_header');
        if (!is_array($trusted_proxies)) {
            throw new \RuntimeException('invalid configuration: application.trusted_proxies');
        }
        if ($client_ip_header !== NULL && $client_ip_header !== 'X-Forwarded-For') {
            throw new \RuntimeException('invalid configuration: application.client_ip_header');
        }

        $this->trusted_proxy_rules = $this->address_rules_compile($trusted_proxies);
        $this->client_ip_header = $client_ip_header;
    }


    public function resolve(ServerRequestInterface $request): IP
    // Return the first untrusted address walking right-to-left from the network peer.
    {
        $remote_address = $request->getServerParams()['REMOTE_ADDR'] ?? NULL;
        if (!is_string($remote_address) || filter_var($remote_address, FILTER_VALIDATE_IP) === FALSE) {
            throw new \RuntimeException('request REMOTE_ADDR is missing or invalid');
        }
        $client_ip = IP::create($remote_address);

        // ignore forwarding metadata unless both its field and immediate peer are trusted
        if ($this->client_ip_header === NULL
            || !$this->address_matches_rules($client_ip, $this->trusted_proxy_rules)) {
            return $client_ip;
        }

        $header_values = $request->getHeader($this->client_ip_header);
        if ($header_values === []) return $client_ip;
        if (count($header_values) !== 1) {
            throw new \DomainException('multiple forwarded client address fields');
        }

        $forwarded_ips = $this->forwarded_for_parse($header_values[0]);

        // discard each trusted proxy hop and stop at the first untrusted address
        for ($index = count($forwarded_ips) - 1; $index >= 0; $index--) {
            if (!$this->address_matches_rules($client_ip, $this->trusted_proxy_rules)) break;
            $client_ip = $forwarded_ips[$index];
        }

        return $client_ip;
    }


    /** @return list<IP|IPBlock> */
    protected function address_rules_compile(array $entries): array
    // Compile exact IP and CIDR proxy rules without DNS or wildcard expansion.
    {
        $rules = [];

        // reject the entire trust policy when any entry is invalid
        foreach ($entries as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new \RuntimeException('invalid configuration: application.trusted_proxies');
            }

            try {
                $entry = trim($entry);
                $rules[] = str_contains($entry, '/') ? IPBlock::create($entry) : IP::create($entry);
            } catch (\InvalidArgumentException $e) {
                throw new \RuntimeException(
                    'invalid configuration entry in application.trusted_proxies',
                    0,
                    $e
                );
            }
        }

        return $rules;
    }


    /** @return list<IP> */
    protected function forwarded_for_parse(string $header_value): array
    // Parse a bounded X-Forwarded-For chain containing only unambiguous IP literals.
    {
        if (strlen($header_value) > static::FORWARDED_FOR_MAX_LENGTH) {
            throw new \DomainException('forwarded client address field is too long');
        }

        $entries = explode(',', $header_value);
        if (count($entries) > static::FORWARDED_FOR_MAX_HOPS) {
            throw new \DomainException('forwarded client address chain is too long');
        }

        // reject ports, hostnames, obfuscated identifiers, empty hops, and zone IDs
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
    // Return whether an IP equals an exact rule or belongs to a same-family CIDR rule.
    {
        foreach ($rules as $rule) {
            if ($rule->getVersion() !== $address->getVersion()) continue;

            if ($rule instanceof IPBlock && $rule->containsIP($address)) return TRUE;
            if ($rule instanceof IP && $rule->numeric() === $address->numeric()) return TRUE;
        }

        return FALSE;
    }
}
