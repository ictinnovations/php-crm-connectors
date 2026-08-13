<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Freshsales (Freshworks CRM) Integration.
 * Auth: static header `Authorization: Token token=<key>`.
 ****************************************************************** */

class Freshsalescrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'freshsalescrmhttp';

  public $integrationData = array(
    'api_base'  => '',     // e.g. https://YOURDOMAIN.myfreshworks.com/crm/sales/api
    'api_token' => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='freshsalescrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['freshsalescrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Freshsales Configuration'),'#attributes'=>array('class'=>'inside'));
    $form['freshsalescrmhttp_config']['api_base'] = array('#type'=>'textfield','#title'=>t('API Base'),
      '#description'=>t('e.g. https://YOURDOMAIN.myfreshworks.com/crm/sales/api'),
      '#required'=>true,'#default_value'=>$this->integrationData['api_base']);
    $form['freshsalescrmhttp_config']['api_token'] = array('#type'=>'textfield','#title'=>t('API Token'),
      '#required'=>true,'#default_value'=>$this->integrationData['api_token']);
    return $form;
  }

  protected function authHeaders() { return array('Authorization: Token token=' . (string)$this->integrationData['api_token']); }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }
  public function authenticate() { return !empty($this->integrationData['api_token']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $url = $this->base() . '/lookup?q=' . urlencode($phone) . '&f=mobile_number,work_number&entities=contact';
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['contacts']['contacts'][0]['id'])) return $res['json']['contacts']['contacts'][0]['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = $this->base() . '/lookup?q=' . urlencode($email) . '&f=email&entities=contact';
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['contacts']['contacts'][0]['id'])) return $res['json']['contacts']['contacts'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array('contact' => array(
      'first_name'    => isset($c['first_name']) ? $c['first_name'] : '',
      'last_name'     => !empty($c['last_name']) ? $c['last_name'] : 'Unknown',
      'mobile_number' => isset($c['phone']) ? $c['phone'] : '',
      'email'         => isset($c['email']) ? $c['email'] : '',
    ));
    $res = $this->jsonPost($this->base() . '/contacts', $body, $this->authHeaders());
    if (!empty($res['json']['contact']['id'])) return $res['json']['contact']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->base() . '/contacts/' . urlencode($remoteId),
                          array('contact' => $fields), $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array('note' => array(
      'description'      => isset($note['content']) ? $note['content'] : (string)$note,
      'targetable_id'    => (int)$remoteId,
      'targetable_type'  => 'Contact',
    ));
    $res = $this->jsonPost($this->base() . '/notes', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $body = array('phone_call' => array(
      'title'                => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'phone_number'         => isset($activity['phone']) ? $activity['phone'] : '',
      'call_direction'       => 1,                // outbound
      'is_completed'         => true,
      'note'                 => array('description' => isset($activity['note']) ? $activity['note'] : ''),
      'targetable_id'        => (int)$remoteId,
      'targetable_type'      => 'Contact',
      'call_duration'        => isset($activity['duration']) ? (int)$activity['duration'] : 0,
    ));
    $res = $this->jsonPost($this->base() . '/phone_calls', $body, $this->authHeaders());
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
    $this->createActivity($id, array(
      'subject'=>'ICTContact: '.$p['campaign_name'],
      'phone'=>$p['phone'], 'duration'=>$p['duration'],
      'note'=>$p['disposition_crm'].' - '.$p['history_comments']));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
