<?php

namespace ICTInnovations\CrmConnectors\Tests;

use PHPUnit\Framework\TestCase;
use ICTInnovations\CrmConnectors\Connector\Zohocrmhttp;

/** Zoho connector with the single HTTP seam mocked, to test the real flow. */
class ZohoMock extends Zohocrmhttp
{
    /** @var string[] */
    public array $calls = [];

    protected function http($method, $url, array $headers = [], $body = null)
    {
        $this->calls[] = "$method $url";
        $j = fn(array $a) => ['raw' => json_encode($a), 'code' => 200, 'error' => ''];
        if (strpos($url, '/oauth/v2/token') !== false) return $j(['access_token' => 'tok123', 'expires_in' => 3600]);
        if (strpos($url, '/search') !== false)         return $j(['data' => []]);
        if (preg_match('#/Contacts$#', $url))          return $j(['data' => [['details' => ['id' => 'REMOTE-42'], 'code' => 'SUCCESS']]]);
        if (strpos($url, '/Notes') !== false)          return $j(['data' => [['code' => 'SUCCESS']]]);
        if (strpos($url, '/Calls') !== false)          return $j(['data' => [['code' => 'SUCCESS']]]);
        return ['raw' => '{}', 'code' => 200, 'error' => ''];
    }
}

class ZohoFlowTest extends TestCase
{
    public function testPushCampaignResultCreatesAndAnnotates(): void
    {
        $crm = new ZohoMock([
            'client_id' => 'x', 'client_secret' => 'y', 'refresh_token' => 'z',
            'disposition_map' => ['Interested' => 'Qualified'],
        ]);

        $res = $crm->run([
            'remote_id' => null, 'phone' => '+1 (202) 555-0147', 'email' => 'jane@example.com',
            'first_name' => 'Jane', 'last_name' => 'Doe', 'campaign_name' => 'Summer Outreach',
            'disposition_crm' => 'Qualified', 'agent_title' => 'Mr', 'agent_name' => 'Bob',
            'duration' => 73, 'history_comments' => 'Great chat', 'time_connect' => time(),
        ]);

        $this->assertSame(['remote_id' => 'REMOTE-42', 'remote_module' => 'Contacts'], $res);

        $seq = implode('|', $crm->calls);
        $this->assertStringContainsString('oauth/v2/token', $seq);
        $this->assertStringContainsString('/Contacts', $seq);
        $this->assertStringContainsString('/Notes', $seq);
        $this->assertStringContainsString('/Calls', $seq);
    }

    public function testCachedTokenSkipsReauth(): void
    {
        $crm = new ZohoMock(['client_id' => 'x', 'client_secret' => 'y', 'refresh_token' => 'z']);
        $crm->authenticate();               // caches access_token
        $crm->calls = [];
        $again = $crm->authenticate();      // should hit the cache, no token POST
        $this->assertSame('tok123', $again);
        $this->assertEmpty($crm->calls, 'cached token must not re-POST to /oauth/v2/token');
    }
}
