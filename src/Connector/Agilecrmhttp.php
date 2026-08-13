<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Agile CRM Integration.
 * Auth: Basic (email:api_key). Base: https://{domain}.agilecrm.com/dev
 ****************************************************************** */

class Agilecrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'agilecrmhttp';

  public $integrationData = array(
    'domain'   => '',        // e.g. mycompany
    'email'    => '',
    'api_key'  => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='agilecrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['agilecrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Agile CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('domain'=>array('Subdomain',true,'e.g. mycompany (for mycompany.agilecrm.com)'),
                   'email'=>array('Login Email',true,''),
                   'api_key'=>array('API Key',true,'')) as $k => $m) {
      $form['agilecrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#description'=>t($m[2]),'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  protected function authHeaders()
  {
    $basic = base64_encode($this->integrationData['email'] . ':' . $this->integrationData['api_key']);
    return array('Authorization: Basic ' . $basic);
  }
  protected function base() { return 'https://' . (string)$this->integrationData['domain'] . '.agilecrm.com/dev'; }
  public function authenticate() { return !empty($this->integrationData['domain']) && !empty($this->integrationData['api_key']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $url = $this->base() . '/api/contacts/search?q=' . urlencode($phone) . '&page_size=5';
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json'][0]['id'])) return $res['json'][0]['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = $this->base() . '/api/contacts/search/email/' . urlencode($email);
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['id'])) return $res['json']['id'];
    if (!empty($res['json'][0]['id'])) return $res['json'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $props = array();
    if (!empty($c['first_name'])) $props[] = array('type'=>'SYSTEM','name'=>'first_name','value'=>$c['first_name']);
    if (!empty($c['last_name']))  $props[] = array('type'=>'SYSTEM','name'=>'last_name','value'=>$c['last_name']);
    if (!empty($c['email']))      $props[] = array('type'=>'SYSTEM','name'=>'email','subtype'=>'work','value'=>$c['email']);
    if (!empty($c['phone']))      $props[] = array('type'=>'SYSTEM','name'=>'phone','subtype'=>'work','value'=>$c['phone']);
    $res = $this->jsonPost($this->base() . '/api/contacts', array('properties' => $props), $this->authHeaders());
    if (!empty($res['json']['id'])) return $res['json']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $props = array();
    foreach ($fields as $name => $value) {
      $props[] = array('type'=>'SYSTEM','name'=>$name,'value'=>$value);
    }
    $body = array('id' => $remoteId, 'properties' => $props);
    $res = $this->jsonPut($this->base() . '/api/contacts/edit-properties', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'subject'     => isset($note['subject']) ? $note['subject'] : 'ICTContact',
      'description' => isset($note['content']) ? $note['content'] : (string)$note,
      'contact_ids' => array((string)$remoteId),
    );
    $res = $this->jsonPost($this->base() . '/api/notes', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createActivity($remoteId, array $activity) { return $this->createTask($remoteId, $activity); }

  public function createTask($remoteId, array $task)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'type'     => 'CALL',
      'subject'  => isset($task['subject']) ? $task['subject'] : 'ICTContact Call',
      'priority' => 'NORMAL',
      'status'   => 'COMPLETED',
      'due'      => isset($task['time_connect']) ? (int)$task['time_connect'] : time(),
      'contacts' => array(array('id' => (string)$remoteId)),
      'notes'    => isset($task['note']) ? $task['note'] : '',
    );
    $res = $this->jsonPost($this->base() . '/api/tasks', $body, $this->authHeaders());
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

    $this->createNote($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'content'=>sprintf("Disposition: %s\nAgent: %s\nDuration: %ds\n%s",
        (string)$p['disposition_crm'], trim($p['agent_title'].' '.$p['agent_name']),
        (int)$p['duration'], (string)$p['history_comments'])));
    $this->createTask($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'time_connect'=>$p['time_connect'], 'note'=>$p['disposition_crm'].' - '.$p['history_comments']));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
