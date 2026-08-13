<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Capsule CRM Integration.
 *
 * Auth: Bearer Personal Access Token. Base: https://api.capsulecrm.com/api/v2
 ****************************************************************** */

class Capsulecrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'capsulecrmhttp';

  public $integrationData = array(
    'api_base'  => 'https://api.capsulecrm.com/api/v2',
    'api_token' => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='capsulecrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['capsulecrmhttp_config'] = array(
      '#type'=>'fieldset','#custom'=>'custom','#title'=>t('Capsule CRM Configuration'),
      '#attributes'=>array('class'=>'inside'));
    $form['capsulecrmhttp_config']['api_base'] = array('#type'=>'textfield','#title'=>t('API Base'),
      '#default_value'=>$this->integrationData['api_base'],'#required'=>true);
    $form['capsulecrmhttp_config']['api_token'] = array('#type'=>'textfield','#title'=>t('Personal Access Token'),
      '#default_value'=>$this->integrationData['api_token'],'#required'=>true);
    return $form;
  }

  protected function authHeaders() { return array('Authorization: Bearer ' . (string)$this->integrationData['api_token']); }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }

  public function authenticate() { return !empty($this->integrationData['api_token']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $res = $this->jsonGet($this->base() . '/parties/search?q=' . urlencode($phone) . '&perPage=10', $this->authHeaders());
    if (empty($res['json']['parties'])) return null;
    foreach ($res['json']['parties'] as $p) {
      if (!empty($p['phoneNumbers'])) {
        foreach ($p['phoneNumbers'] as $pn) {
          if (preg_replace('/\D/','',$pn['number']) === preg_replace('/\D/','',$phone)) return $p['id'];
        }
      }
    }
    return $res['json']['parties'][0]['id'];
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $res = $this->jsonGet($this->base() . '/parties/search?q=' . urlencode($email), $this->authHeaders());
    if (!empty($res['json']['parties'][0]['id'])) return $res['json']['parties'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array('party' => array(
      'type'           => 'person',
      'firstName'      => isset($c['first_name']) ? $c['first_name'] : '',
      'lastName'       => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'phoneNumbers'   => !empty($c['phone']) ? array(array('type'=>'Work','number'=>$c['phone'])) : array(),
      'emailAddresses' => !empty($c['email']) ? array(array('type'=>'Work','address'=>$c['email'])) : array(),
    ));
    $res = $this->jsonPost($this->base() . '/parties', $body, $this->authHeaders());
    if (!empty($res['json']['party']['id'])) return $res['json']['party']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->base() . '/parties/' . urlencode($remoteId),
                          array('party' => $fields), $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array('entry' => array(
      'type'    => 'note',
      'content' => isset($note['content']) ? $note['content'] : (string)$note,
      'party'   => array('id' => (int)$remoteId),
    ));
    $res = $this->jsonPost($this->base() . '/entries', $body, $this->authHeaders());
    return !empty($res['json']['entry']['id']);
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    // Capsule uses 'entry' type=call for activity log
    $body = array('entry' => array(
      'type'           => 'call',
      'content'        => isset($activity['note']) ? $activity['note'] : (string)$activity,
      'durationInMinutes' => isset($activity['duration']) ? max(1, ceil($activity['duration']/60)) : 1,
      'party'          => array('id' => (int)$remoteId),
    ));
    $res = $this->jsonPost($this->base() . '/entries', $body, $this->authHeaders());
    return !empty($res['json']['entry']['id']);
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

    $this->createActivity($id, array(
      'note' => sprintf("ICTContact: %s\nDisposition: %s\nAgent: %s\n%s",
        (string)$p['campaign_name'], (string)$p['disposition_crm'],
        trim($p['agent_title'].' '.$p['agent_name']),
        (string)$p['history_comments']),
      'duration' => $p['duration'],
    ));
    return array('remote_id' => $id, 'remote_module' => 'Party');
  }
}
