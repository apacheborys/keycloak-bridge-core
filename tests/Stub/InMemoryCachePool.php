<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Stub;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * A PSR-6 pool for tests: the core needs no cache implementation, so it has none of its own. Keeps the expiry of
 * each key, for tests that check it.
 */
final class InMemoryCachePool implements CacheItemPoolInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    /** @var array<string, ?int> expiry as a Unix time, null for none */
    public array $expiries = [];

    public function getItem(string $key): CacheItemInterface
    {
        $hit = array_key_exists($key, $this->values)
            && ($this->expiries[$key] === null || $this->expiries[$key] > time());

        return new InMemoryCacheItem($key, $hit ? $this->values[$key] : null, $hit);
    }

    /**
     * @param array<string> $keys
     *
     * @return iterable<string, CacheItemInterface>
     */
    public function getItems(array $keys = []): iterable
    {
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->getItem($key);
        }

        return $items;
    }

    public function hasItem(string $key): bool
    {
        return $this->getItem($key)->isHit();
    }

    public function clear(): bool
    {
        $this->values = [];
        $this->expiries = [];

        return true;
    }

    public function deleteItem(string $key): bool
    {
        unset($this->values[$key], $this->expiries[$key]);

        return true;
    }

    /**
     * @param array<string> $keys
     */
    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            $this->deleteItem($key);
        }

        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        if (!$item instanceof InMemoryCacheItem) {
            return false;
        }

        $this->values[$item->getKey()] = $item->get();
        $this->expiries[$item->getKey()] = $item->expiry;

        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }

    public function commit(): bool
    {
        return true;
    }
}
