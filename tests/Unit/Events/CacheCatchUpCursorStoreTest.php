<?php

declare(strict_types=1);

namespace Apacheborys\KeycloakBridgeCore\Tests\Unit\Events;

use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Tests\Stub\InMemoryCachePool;
use Apacheborys\KeycloakPhpClient\Event\EventFeedCursor;
use PHPUnit\Framework\TestCase;

final class CacheCatchUpCursorStoreTest extends TestCase
{
    public function testKeepsOneCursorPerRealm(): void
    {
        $store = new CacheCatchUpCursorStore(new InMemoryCachePool());
        $cursor = new EventFeedCursor(1_000, ['e-1' => 990]);

        self::assertNull($store->load('demo'));
        $store->save('demo', $cursor);

        self::assertEquals($cursor, $store->load('demo'));
        self::assertNull($store->load('other'));
    }

    public function testIgnoresWhatIsNotACursor(): void
    {
        $pool = new InMemoryCachePool();
        $store = new CacheCatchUpCursorStore($pool);
        $store->save('demo', new EventFeedCursor(5));
        $key = (string) array_key_first($pool->values);
        self::assertSame('keycloak_bridge.catch_up.' . hash('sha256', 'demo'), $key);

        foreach (['text', ['time' => 'x']] as $junk) {
            $item = $pool->getItem($key);
            $item->set($junk);
            $pool->save($item);

            self::assertNull($store->load('demo'));
        }
    }
}
