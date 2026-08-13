<?php

namespace ICTInnovations\CrmConnectors\Tests;

use PHPUnit\Framework\TestCase;
use ICTInnovations\CrmConnectors\ConnectorFactory;
use ICTInnovations\CrmConnectors\Support\InMemoryTokenStore;
use ICTInnovations\CrmConnectors\Support\CallableLogger;

class AbstractCrmConnectorTest extends TestCase
{
    public function testDispositionMapFromConfig(): void
    {
        $c = ConnectorFactory::make('pipedrive', ['disposition_map' => ['Sale' => 'Won']]);
        $this->assertSame('Won', $c->mapDisposition('Sale'));
        $this->assertSame('Unmapped', $c->mapDisposition('Unmapped')); // passthrough
    }

    public function testTokenStoreRoundTripAndExpiry(): void
    {
        $store = new InMemoryTokenStore();
        $store->put('scope', 'k', 'v', time() + 60);
        $this->assertSame('v', $store->get('scope', 'k'));

        $store->put('scope', 'expired', 'v', time() - 1);
        $this->assertNull($store->get('scope', 'expired'));

        $this->assertNull($store->get('scope', 'missing'));
    }

    public function testLoggerSeamReceivesMessages(): void
    {
        $lines = [];
        $logger = new CallableLogger(function ($lvl, $msg) use (&$lines) {
            $lines[] = "$lvl:$msg";
        });
        $logger->log('info', 'hello');
        $this->assertSame(['info:hello'], $lines);
    }

    public function testPhoneNormalisationViaMockFlow(): void
    {
        // normalisePhone is protected; exercise it through a tiny mock connector.
        $c = new MockHttpConnector();
        $this->assertSame('12025550147', $c->exposeNormalise('+1 (202) 555-0147'));
    }
}
