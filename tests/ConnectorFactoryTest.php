<?php

namespace ICTInnovations\CrmConnectors\Tests;

use PHPUnit\Framework\TestCase;
use ICTInnovations\CrmConnectors\ConnectorFactory;
use ICTInnovations\CrmConnectors\AbstractCrmConnector;
use ICTInnovations\CrmConnectors\CrmConnectorInterface;

class ConnectorFactoryTest extends TestCase
{
    public function testAllRegisteredConnectorsInstantiate(): void
    {
        $names = ConnectorFactory::available();
        $this->assertGreaterThanOrEqual(21, count($names));

        foreach ($names as $name) {
            $c = ConnectorFactory::make($name);
            $this->assertInstanceOf(AbstractCrmConnector::class, $c, "$name is not a connector");
            $this->assertInstanceOf(CrmConnectorInterface::class, $c, "$name breaks the contract");
            foreach (['authenticate', 'findContactByPhone', 'findContactByEmail',
                      'createContact', 'updateContact', 'createNote', 'createActivity',
                      'pushCampaignResult', 'run'] as $m) {
                $this->assertTrue(method_exists($c, $m), "$name missing $m()");
            }
        }
    }

    public function testFullSlugResolves(): void
    {
        $this->assertInstanceOf(AbstractCrmConnector::class, ConnectorFactory::make('zohocrmhttp'));
    }

    public function testUnknownConnectorRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ConnectorFactory::make('does-not-exist');
    }
}
