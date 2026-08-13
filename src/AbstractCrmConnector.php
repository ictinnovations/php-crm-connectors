<?php

namespace ICTInnovations\CrmConnectors;

use ICTInnovations\CrmConnectors\Support\Logger;
use ICTInnovations\CrmConnectors\Support\NullLogger;
use ICTInnovations\CrmConnectors\Support\TokenStore;
use ICTInnovations\CrmConnectors\Support\InMemoryTokenStore;

/**
 * Framework-agnostic base for per-CRM writeback connectors.
 *
 * Provides curl-based HTTP helpers, a pluggable token cache, disposition
 * mapping, phone normalisation, and a logging seam. Each subclass owns its
 * own auth + API flow (authenticate -> find -> create/update) inside
 * pushCampaignResult(); the base does not prescribe the sequence.
 *
 * Config is a plain associative array merged over the subclass's
 * $integrationData defaults. Reserved keys:
 *   'scope'            string  token-cache namespace (set when running two
 *                              instances of the same CRM with different creds)
 *   'disposition_map'  array   [ ict_value => crm_value ] for mapDisposition()
 *
 * @see CrmConnectorInterface for the contract.
 */
abstract class AbstractCrmConnector implements CrmConnectorInterface
{
    /** @var string connector type slug, e.g. 'zohocrmhttp' */
    public $type = 'crmhttp';

    /** @var array<string,mixed> effective config (defaults + user overrides) */
    public $integrationData = [];

    protected TokenStore $tokens;
    protected Logger $logger;

    /* ---------- Contract ----------------------------------------- */

    abstract public function authenticate();
    abstract public function findContactByPhone($phone);
    abstract public function findContactByEmail($email);
    abstract public function createContact(array $contact);
    abstract public function updateContact($remoteId, array $fields);
    abstract public function createNote($remoteId, array $note);
    abstract public function createActivity($remoteId, array $activity);
    public function createTask($remoteId, array $task) { return null; }
    abstract public function pushCampaignResult(array $payload);

    public function __construct(array $config = [], ?TokenStore $tokens = null, ?Logger $logger = null)
    {
        // Subclass property initializer has set $integrationData to its defaults;
        // merge user config on top (config wins).
        $this->integrationData = array_merge($this->integrationData, $config);
        $this->tokens = $tokens ?? new InMemoryTokenStore();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Canonical campaign-result payload keys. run() fills any the caller omits
     * so connectors never hit undefined-key notices. See docs/PAYLOAD.md.
     */
    public const PAYLOAD_DEFAULTS = [
        'contact_id' => null, 'campaign_id' => null, 'spool_id' => null,
        'call_status' => null, 'campaign_name' => null,
        'phone' => null, 'first_name' => null, 'last_name' => null, 'email' => null,
        'agent_title' => null, 'agent_name' => null, 'extension_id' => null,
        'disposition' => null, 'disposition_crm' => null,
        'history_comments' => null, 'time_connect' => null, 'time_end' => null,
        'duration' => 0, 'recording_url' => null,
        'remote_id' => null, 'remote_module' => null,
    ];

    /**
     * Standalone entry point: push one campaign/call result to the CRM.
     * Returns ['remote_id' => ..., 'remote_module' => ...] on success, or null.
     * See docs/PAYLOAD.md for the expected $payload shape.
     */
    public function run(array $payload)
    {
        try {
            return $this->pushCampaignResult(array_merge(self::PAYLOAD_DEFAULTS, $payload));
        } catch (\Throwable $e) {
            $this->logCrm('run() exception: ' . $e->getMessage());
            return null;
        }
    }

    /** ICTContact daemon compatibility shim: execute([...], payload). */
    public function execute($arguments = [], $spool_id = null)
    {
        $payload = is_array($spool_id) ? $spool_id
                 : (is_array($arguments) ? $arguments : []);
        return $this->run(is_array($payload) ? $payload : []);
    }

    public function get_input_variables()
    {
        return [
            '[contact:phone]', '[contact:first_name]', '[contact:last_name]',
            '[contact:email]', '[call:disposition]', '[call:duration]',
        ];
    }

    /** ICTContact search() compatibility stub (no DB in standalone mode). */
    public static function search($aFilter = [])
    {
        return [];
    }

    /* ---------- Disposition mapping ------------------------------ */

    public function mapDisposition($ictValue)
    {
        if (empty($ictValue)) {
            return $ictValue;
        }
        $map = $this->integrationData['disposition_map'] ?? [];
        return is_array($map) && array_key_exists($ictValue, $map) ? $map[$ictValue] : $ictValue;
    }

    /* ---------- Token store -------------------------------------- */

    protected function scope(): string
    {
        return (string) ($this->integrationData['scope'] ?? $this->type);
    }

    protected function tokenGet($key)
    {
        return $this->tokens->get($this->scope(), (string) $key);
    }

    protected function tokenPut($key, $value, $expires_at = 0)
    {
        $this->tokens->put($this->scope(), (string) $key, (string) $value, (int) $expires_at);
        return true;
    }

    /* ---------- HTTP helpers (curl) ------------------------------ */

    protected function http($method, $url, array $headers = [], $body = null)
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        if (!is_null($body)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        return ['raw' => $raw, 'code' => (int) $code, 'error' => $err];
    }

    protected function jsonGet($url, array $headers = [])
    {
        $headers[] = 'Accept: application/json';
        $res = $this->http('GET', $url, $headers);
        $res['json'] = ($res['raw'] !== false) ? json_decode($res['raw'], true) : null;
        return $res;
    }

    protected function jsonPost($url, $body, array $headers = [])
    {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Accept: application/json';
        $payload   = is_array($body) ? json_encode($body) : $body;
        $res = $this->http('POST', $url, $headers, $payload);
        $res['json'] = ($res['raw'] !== false) ? json_decode($res['raw'], true) : null;
        return $res;
    }

    protected function jsonPatch($url, $body, array $headers = [])
    {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Accept: application/json';
        $payload   = is_array($body) ? json_encode($body) : $body;
        $res = $this->http('PATCH', $url, $headers, $payload);
        $res['json'] = ($res['raw'] !== false) ? json_decode($res['raw'], true) : null;
        return $res;
    }

    protected function jsonPut($url, $body, array $headers = [])
    {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Accept: application/json';
        $payload   = is_array($body) ? json_encode($body) : $body;
        $res = $this->http('PUT', $url, $headers, $payload);
        $res['json'] = ($res['raw'] !== false) ? json_decode($res['raw'], true) : null;
        return $res;
    }

    protected function formPost($url, array $fields, array $headers = [])
    {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $res = $this->http('POST', $url, $headers, http_build_query($fields));
        $res['json'] = ($res['raw'] !== false) ? json_decode($res['raw'], true) : null;
        return $res;
    }

    /* ---------- Misc helpers ------------------------------------- */

    protected function normalisePhone($raw)
    {
        return str_replace('+', '', preg_replace('/\D/', '', (string) $raw));
    }

    protected function logCrm($msg)
    {
        $this->logger->log('info', '[' . strtoupper((string) $this->type) . '] ' . $msg);
    }
}
