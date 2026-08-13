<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Close CRM Integration.
 * Auth: Basic with apikey as username, empty password.
 * Base: https://api.close.com/api/v1
 ****************************************************************** */

class Closecrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'closecrmhttp';

  public $integrationData = array(
    'api_base' => 'https://api.close.com/api/v1',
    'api_key'  => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='closecrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['closecrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Close CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    $form['closecrmhttp_config']['api_base'] = array('#type'=>'textfield','#title'=>t('API Base'),
      '#default_value'=>$this->integrationData['api_base'],'#required'=>true);
    $form['closecrmhttp_config']['api_key'] = array('#type'=>'textfield','#title'=>t('API Key'),
      '#default_value'=>$this->integrationData['api_key'],'#required'=>true);
    return $form;
  }

  protected function authHeaders()
  {
    return array('Authorization: Basic ' . base64_encode($this->integrationData['api_key'] . ':'));
  }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }
  public function authenticate() { return !empty($this->integrationData['api_key']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    // Close: GET /contact/?query=phone:"X"
    $url = $this->base() . '/contact/?query=' . urlencode('phone:"' . $phone . '"') . '&_limit=1';
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['data'][0]['id'])) return $res['json']['data'][0]['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = $this->base() . '/contact/?query=' . urlencode('email:"' . $email . '"') . '&_limit=1';
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['data'][0]['id'])) return $res['json']['data'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    // Close requires a lead_id. Create a minimal lead, then nest a contact.
    $leadBody = array(
      'name' => trim((isset($c['first_name'])?$c['first_name']:'') . ' ' . (isset($c['last_name'])?$c['last_name']:'')) ?: 'ICTContact Lead',
      'contacts' => array(array(
        'name'   => trim((isset($c['first_name'])?$c['first_name']:'') . ' ' . (isset($c['last_name'])?$c['last_name']:'')) ?: 'ICTContact',
        'phones' => !empty($c['phone']) ? array(array('phone'=>$c['phone'],'type'=>'office')) : array(),
        'emails' => !empty($c['email']) ? array(array('email'=>$c['email'],'type'=>'office')) : array(),
      )),
    );
    $res = $this->jsonPost($this->base() . '/lead/', $leadBody, $this->authHeaders());
    if (!empty($res['json']['contacts'][0]['id'])) return $res['json']['contacts'][0]['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->base() . '/contact/' . urlencode($remoteId) . '/', $fields, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  protected function leadIdForContact($contactId)
  {
    $res = $this->jsonGet($this->base() . '/contact/' . urlencode($contactId) . '/?_fields=lead_id', $this->authHeaders());
    if (!empty($res['json']['lead_id'])) return $res['json']['lead_id'];
    return null;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $leadId = $this->leadIdForContact($remoteId);
    if (empty($leadId)) return false;
    $body = array(
      'lead_id' => $leadId,
      'note'    => isset($note['content']) ? $note['content'] : (string)$note,
    );
    $res = $this->jsonPost($this->base() . '/activity/note/', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $leadId = $this->leadIdForContact($remoteId);
    if (empty($leadId)) return false;
    $body = array(
      'lead_id'   => $leadId,
      'contact_id'=> $remoteId,
      'direction' => 'outbound',
      'status'    => 'completed',
      'duration'  => isset($activity['duration']) ? (int)$activity['duration'] : 0,
      'note'      => isset($activity['note']) ? $activity['note'] : '',
    );
    $res = $this->jsonPost($this->base() . '/activity/call/', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function pushCampaignResult(array $p)
  {
    $this->authenticate();
    $id = !empty($p['remote_id']) ? $p['remote_id'] : null;
    if (empty($id) && !empty($p['phone'])) $id = $this->findContactByPhone($p['phone']);
    if (empty($id) && !empty($p['email'])) $id = $this->findContactByEmail($p['email']);
    if (empty($id)) {
      $id = $this->createContact(array(
        'first_name'=>$p['first_name'],'last_name'=>$p['last_name'],
        'phone'=>$p['phone'],'email'=>$p['email']));
    }
    if (empty($id)) return null;

    $this->createNote($id, array('content' => sprintf(
      "ICTContact: %s\nDisposition: %s\nAgent: %s\nDuration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'].' '.$p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments'])));
    $this->createActivity($id, array('duration'=>$p['duration'],
      'note'=>$p['disposition_crm'].' - '.$p['history_comments']));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
