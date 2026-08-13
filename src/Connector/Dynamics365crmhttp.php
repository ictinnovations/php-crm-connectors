<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Microsoft Dynamics 365 Integration.
 * Auth: Azure AD OAuth2 refresh-token flow.
 * API: Web API v9.2 (OData v4).
 ****************************************************************** */

class Dynamics365crmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'dynamics365crmhttp';

  public $integrationData = array(
    'tenant_id'     => '',
    'client_id'     => '',
    'client_secret' => '',
    'refresh_token' => '',
    'org_url'       => '',     // e.g. https://YOURORG.crm.dynamics.com
    'api_version'   => 'v9.2',
  );

  public static function search($aFilter = array()) { $aFilter['type']='dynamics365crmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['dynamics365crmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Microsoft Dynamics 365 Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('tenant_id'=>array('Azure Tenant ID',true),'client_id'=>array('Client ID',true),
                   'client_secret'=>array('Client Secret',true),'refresh_token'=>array('Refresh Token',true),
                   'org_url'=>array('Organization URL',true),'api_version'=>array('API Version',false)) as $k => $m) {
      $form['dynamics365crmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  public function authenticate()
  {
    $cached = $this->tokenGet('access_token');
    if (!empty($cached)) return $cached;
    $tokenUrl = 'https://login.microsoftonline.com/' . urlencode((string)$this->integrationData['tenant_id'])
              . '/oauth2/v2.0/token';
    $orgUrl = rtrim((string)$this->integrationData['org_url'], '/');
    $res = $this->formPost($tokenUrl, array(
      'grant_type'    => 'refresh_token',
      'client_id'     => $this->integrationData['client_id'],
      'client_secret' => $this->integrationData['client_secret'],
      'refresh_token' => $this->integrationData['refresh_token'],
      'scope'         => $orgUrl . '/.default offline_access',
    ));
    if (empty($res['json']['access_token'])) {
      $this->logCrm('authenticate FAILED http=' . $res['code']);
      return null;
    }
    $expires = isset($res['json']['expires_in']) ? (int)$res['json']['expires_in'] : 3600;
    $this->tokenPut('access_token', $res['json']['access_token'], time() + max(60, $expires - 60));
    if (!empty($res['json']['refresh_token'])) $this->tokenPut('refresh_token', $res['json']['refresh_token'], 0);
    return $res['json']['access_token'];
  }

  protected function authHeaders()
  {
    return array(
      'Authorization: Bearer ' . $this->authenticate(),
      'OData-MaxVersion: 4.0',
      'OData-Version: 4.0',
      'Accept: application/json',
    );
  }
  protected function base() {
    return rtrim((string)$this->integrationData['org_url'], '/') . '/api/data/' . $this->integrationData['api_version'];
  }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $filter = "mobilephone eq '$phone' or telephone1 eq '$phone'";
    $url = $this->base() . '/contacts?$select=contactid&$top=1&$filter=' . urlencode($filter);
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['value'][0]['contactid'])) return $res['json']['value'][0]['contactid'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $filter = "emailaddress1 eq '$email'";
    $url = $this->base() . '/contacts?$select=contactid&$top=1&$filter=' . urlencode($filter);
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['value'][0]['contactid'])) return $res['json']['value'][0]['contactid'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array(
      'firstname'     => isset($c['first_name']) ? $c['first_name'] : '',
      'lastname'      => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'mobilephone'   => isset($c['phone']) ? $c['phone'] : '',
      'emailaddress1' => isset($c['email']) ? $c['email'] : '',
    );
    $headers = $this->authHeaders();
    $headers[] = 'Prefer: return=representation';
    $res = $this->jsonPost($this->base() . '/contacts', $body, $headers);
    if (!empty($res['json']['contactid'])) return $res['json']['contactid'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPatch($this->base() . '/contacts(' . urlencode($remoteId) . ')', $fields, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'subject'   => isset($note['subject']) ? $note['subject'] : 'ICTContact Note',
      'notetext'  => isset($note['content']) ? $note['content'] : (string)$note,
      'objectid_contact@odata.bind' => '/contacts(' . $remoteId . ')',
    );
    $res = $this->jsonPost($this->base() . '/annotations', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createActivity($remoteId, array $activity) { return $this->createTask($remoteId, $activity); }

  public function createTask($remoteId, array $task)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'subject'     => isset($task['subject']) ? $task['subject'] : 'ICTContact Call',
      'description' => isset($task['note']) ? $task['note'] : '',
      'statecode'   => 1,        // Completed
      'regardingobjectid_contact@odata.bind' => '/contacts(' . $remoteId . ')',
    );
    $res = $this->jsonPost($this->base() . '/tasks', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function pushCampaignResult(array $p)
  {
    if (!$this->authenticate()) return null;
    $id = !empty($p['remote_id']) ? $p['remote_id'] : null;
    if (empty($id) && !empty($p['phone'])) $id = $this->findContactByPhone($p['phone']);
    if (empty($id) && !empty($p['email'])) $id = $this->findContactByEmail($p['email']);
    if (empty($id)) {
      $id = $this->createContact(array(
        'first_name'=>$p['first_name'],'last_name'=>$p['last_name'],
        'phone'=>$p['phone'],'email'=>$p['email']));
    }
    if (empty($id)) return null;
    if (!empty($p['disposition_crm'])) {
      $this->updateContact($id, array('description' => $p['disposition_crm']));
    }
    $this->createNote($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'content'=>sprintf("Disposition: %s\nAgent: %s\nDuration: %ds\n%s",
        (string)$p['disposition_crm'], trim($p['agent_title'].' '.$p['agent_name']),
        (int)$p['duration'], (string)$p['history_comments'])));
    $this->createTask($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'note'=>$p['disposition_crm'].' - '.$p['history_comments']));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
