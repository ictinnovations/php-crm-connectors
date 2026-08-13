<?php

namespace ICTInnovations\CrmConnectors;

/**
 * The contract every CRM connector fulfils. `pushCampaignResult()` is the
 * orchestrator you normally call (via AbstractCrmConnector::run()); the finer
 * methods are the building blocks it uses and are public so you can drive a
 * CRM directly (lookup / create / annotate) without a campaign payload.
 */
interface CrmConnectorInterface
{
    /** Obtain/refresh an access token or login session. Returns token|true|null. */
    public function authenticate();

    /** @return string|null remote record id */
    public function findContactByPhone($phone);

    /** @return string|null remote record id */
    public function findContactByEmail($email);

    /**
     * @param array $contact ['first_name','last_name','phone','email']
     * @return string|null new remote record id
     */
    public function createContact(array $contact);

    /** @return bool */
    public function updateContact($remoteId, array $fields);

    /** @return bool */
    public function createNote($remoteId, array $note);

    /** @return bool */
    public function createActivity($remoteId, array $activity);

    /**
     * Upsert the contact and attach the call outcome (note + activity).
     * @return array{remote_id:string, remote_module:string}|null
     */
    public function pushCampaignResult(array $payload);
}
