<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Zendesk Sell (Base CRM) Integration.
 * Auth: Bearer token (OAuth2 or static API token).
 * Base: https://api.getbase.com/v2
 ****************************************************************** */

class Zendesksellcrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'zendesksellcrmhttp';

  public $integrationData = array(
    'api_base' => 'https://api.getbase.com/v2',
    'api_token'=> '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='zendesksellcrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['zendesksellcrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Zendesk Sell Configuration'),'#attributes'=>array('class'=>'inside'));
    $form['zendesksellcrmhttp_config']['api_base'] = array('#type'=>'textfield','#title'=>t('API Base'),
      '#default_value'=>$this->integrationData['api_base'],'#required'=>true);
    $form['zendesksellcrmhttp_config']['api_token'] = array('#type'=>'textfield','#title'=>t('API Token'),
      '#default_value'=>$this->integrationData['api_token'],'#required'=>true);
    return $form;
  }

  protected function authHeaders() { return array('Authorization: Bearer ' . (string)$this->integrationData['api_token']); }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }
  public function authenticate() { return !empty($this->integrationData['api_token']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $res = $this->jsonGet($this->base() . '/contacts?phone=' . urlencode($phone) . '&per_page=1', $this->authHeaders());
    if (!empty($res['json']['items'][0]['data']['id'])) return $res['json']['items'][0]['data']['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $res = $this->jsonGet($this->base() . '/contacts?email=' . urlencode($email) . '&per_page=1', $this->authHeaders());
    if (!empty($res['json']['items'][0]['data']['id'])) return $res['json']['items'][0]['data']['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array('data' => array(
      'first_name' => isset($c['first_name']) ? $c['first_name'] : '',
      'last_name'  => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'phone'      => isset($c['phone']) ? $c['phone'] : '',
      'email'      => isset($c['email']) ? $c['email'] : '',
      'is_organization' => false,
    ));
    $res = $this->jsonPost($this->base() . '/contacts', $body, $this->authHeaders());
    if (!empty($res['json']['data']['id'])) return $res['json']['data']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->base() . '/contacts/' . urlencode($remoteId),
                          array('data' => $fields), $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array('data' => array(
      'resource_type' => 'contact',
      'resource_id'   => (int)$remoteId,
      'content'       => isset($note['content']) ? $note['content'] : (string)$note,
    ));
    $res = $this->jsonPost($this->base() . '/notes', $body, $this->authHeaders());
    return !empty($res['json']['data']['id']);
  }

  public function createActivity($remoteId, array $activity) { return $this->createTask($remoteId, $activity); }

  public function createTask($remoteId, array $task)
  {
    if (empty($remoteId)) return false;
    $body = array('data' => array(
      'content'       => isset($task['subject']) ? $task['subject'] : 'ICTContact Call',
      'resource_type' => 'contact',
      'resource_id'   => (int)$remoteId,
      'completed'     => true,
    ));
    $res = $this->jsonPost($this->base() . '/tasks', $body, $this->authHeaders());
    return !empty($res['json']['data']['id']);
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
      "ICTContact: %s | Disposition: %s | Agent: %s | Duration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'].' '.$p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments'])));
    $this->createTask($id, array('subject'=>'ICTContact: '.$p['campaign_name']));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
