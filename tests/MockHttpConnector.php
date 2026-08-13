<?php

namespace ICTInnovations\CrmConnectors\Tests;

use ICTInnovations\CrmConnectors\AbstractCrmConnector;

/**
 * A trivial concrete connector used to exercise the base class in isolation
 * (protected helpers, no network).
 */
class MockHttpConnector extends AbstractCrmConnector
{
    public $type = 'mock';

    public function authenticate() { return 'tok'; }
    public function findContactByPhone($phone) { return null; }
    public function findContactByEmail($email) { return null; }
    public function createContact(array $contact) { return 'MOCK-1'; }
    public function updateContact($remoteId, array $fields) { return true; }
    public function createNote($remoteId, array $note) { return true; }
    public function createActivity($remoteId, array $activity) { return true; }
    public function pushCampaignResult(array $payload)
    {
        return ['remote_id' => 'MOCK-1', 'remote_module' => 'Contacts'];
    }

    public function exposeNormalise($raw): string
    {
        return $this->normalisePhone($raw);
    }
}
