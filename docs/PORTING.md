# Adding a CRM connector

Every connector is a small class extending `AbstractCrmConnector`. Copy the
closest existing one under `src/Connector/` and adjust the API calls.

## Skeleton

```php
<?php
namespace ICTInnovations\CrmConnectors\Connector;

class Examplecrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
    public $type = 'examplecrmhttp';

    // Config defaults; user config is merged over these in the constructor.
    public $integrationData = [
        'api_base' => 'https://api.example.com/v1',
        'api_key'  => '',
        'module'   => 'Contacts',
    ];

    protected function authHeaders()
    {
        return ['Authorization: Bearer ' . $this->integrationData['api_key']];
    }

    public function authenticate() { return $this->integrationData['api_key'] ?: null; }

    public function findContactByPhone($phone)
    {
        if (empty($phone)) return null;
        $res = $this->jsonGet(
            rtrim($this->integrationData['api_base'], '/') . '/contacts/search?phone=' . urlencode($phone),
            $this->authHeaders());
        return $res['json']['data'][0]['id'] ?? null;
    }

    public function findContactByEmail($email) { /* ... */ return null; }

    public function createContact(array $c)
    {
        $res = $this->jsonPost(rtrim($this->integrationData['api_base'], '/') . '/contacts',
            ['first_name' => $c['first_name'] ?? '', 'last_name' => $c['last_name'] ?? 'Unknown',
             'phone' => $c['phone'] ?? '', 'email' => $c['email'] ?? ''],
            $this->authHeaders());
        return $res['json']['id'] ?? null;
    }

    public function updateContact($id, array $fields) { /* jsonPut/jsonPatch */ return true; }
    public function createNote($id, array $note)       { /* jsonPost */ return true; }
    public function createActivity($id, array $act)    { /* jsonPost */ return true; }

    public function pushCampaignResult(array $p)
    {
        if (!$this->authenticate()) return null;
        $id = $p['remote_id']
            ?: ($p['phone'] ? $this->findContactByPhone($p['phone']) : null)
            ?: ($p['email'] ? $this->findContactByEmail($p['email']) : null)
            ?: $this->createContact($p);
        if (!$id) return null;
        if (!empty($p['disposition_crm'])) $this->updateContact($id, ['status' => $p['disposition_crm']]);
        $this->createNote($id, ['subject' => 'ICTContact: ' . $p['campaign_name'], 'content' => $p['history_comments']]);
        $this->createActivity($id, ['subject' => $p['campaign_name'], 'duration' => $p['duration'], 'time_connect' => $p['time_connect']]);
        return ['remote_id' => $id, 'remote_module' => $this->integrationData['module']];
    }
}
```

## Base-class helpers you get for free

- `jsonGet`, `jsonPost`, `jsonPut`, `jsonPatch`, `formPost`, low-level `http`
- `tokenGet($key)` / `tokenPut($key, $value, $expiresAt)` — pluggable cache
- `normalisePhone($raw)` — digits only
- `mapDisposition($value)` — via config `disposition_map`
- `logCrm($msg)` — via the injected logger

## Register it

Add the short alias to `ConnectorFactory::MAP`:

```php
'example' => 'Examplecrmhttp',
```

## Test it

Subclass your connector in a test and override the single `http()` seam to
return canned JSON, then assert `pushCampaignResult()` upserts + annotates.
See `tests/ZohoFlowTest.php` for the pattern — no live CRM required.
