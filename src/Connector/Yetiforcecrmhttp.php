<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * YetiForce CRM Integration.
 * Auth: two-step — POST /Users/Login with X-API-KEY header returns
 * X-TOKEN. Subsequent calls send both X-API-KEY + X-TOKEN.
 ****************************************************************** */

class Yetiforcecrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'yetiforcecrmhttp';

  public $integrationData = array(
    'base_url'   => '',     // e.g. https://yeti.example.com/webservice/WebserviceStandard
    'api_key'    => '',
    'username'   => '',
    'password'   => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='yetiforcecrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['yetiforcecrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('YetiForce CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('base_url'=>array('Base URL',true,'e.g. https://YETI/webservice/WebserviceStandard'),
                   'api_key'=>array('API Key',true,''),
                   'username'=>array('Username',true,''),
                   'password'=>array('Password',true,'')) as $k => $m) {
      $form['yetiforcecrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#description'=>t($m[2]),'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  public function authenticate()
  {
    $cached = $this->tokenGet('x_token');
    if (!empty($cached)) return $cached;
    $url = rtrim((string)$this->integrationData['base_url'], '/') . '/Users/Login';
    $res = $this->jsonPost($url,
                           array('userName'=>$this->integrationData['username'], 'password'=>$this->integrationData['password']),
                           array('X-API-KEY: ' . $this->integrationData['api_key']));
    if (empty($res['json']['result']['token'])) {
      $this->logCrm('authenticate FAILED http=' . $res['code']);
      return null;
    }
    $this->tokenPut('x_token', $res['json']['result']['token'], time() + 3600);
    return $res['json']['result']['token'];
  }

  protected function authHeaders()
  {
    return array(
      'X-API-KEY: ' . (string)$this->integrationData['api_key'],
      'X-TOKEN: ' . $this->authenticate(),
    );
  }
  protected function base() { return rtrim((string)$this->integrationData['base_url'], '/'); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    // YetiForce query: GET /Contacts/RecordsList?search_params=[[["phone","c","X"]]]
    $sp = json_encode(array(array(array('phone','c',$phone))));
    $res = $this->jsonGet($this->base() . '/Contacts/RecordsList?search_params=' . urlencode($sp) . '&limit=1', $this->authHeaders());
    if (!empty($res['json']['result']['records']) && is_array($res['json']['result']['records'])) {
      foreach ($res['json']['result']['records'] as $id => $rec) return $id;
    }
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $sp = json_encode(array(array(array('email','e',$email))));
    $res = $this->jsonGet($this->base() . '/Contacts/RecordsList?search_params=' . urlencode($sp) . '&limit=1', $this->authHeaders());
    if (!empty($res['json']['result']['records']) && is_array($res['json']['result']['records'])) {
      foreach ($res['json']['result']['records'] as $id => $rec) return $id;
    }
    return null;
  }

  public function createContact(array $c)
  {
    $body = array(
      'firstname'    => isset($c['first_name']) ? $c['first_name'] : '',
      'lastname'     => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'phone'        => isset($c['phone']) ? $c['phone'] : '',
      'email'        => isset($c['email']) ? $c['email'] : '',
      'assigned_user_id' => '',
    );
    $res = $this->jsonPost($this->base() . '/Contacts/Record/0', $body, $this->authHeaders());
    if (!empty($res['json']['result']['id'])) return $res['json']['result']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->base() . '/Contacts/Record/' . urlencode($remoteId), $fields, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'related_to'        => $remoteId,
      'commentcontent'    => isset($note['content']) ? $note['content'] : (string)$note,
      'assigned_user_id'  => '',
    );
    $res = $this->jsonPost($this->base() . '/ModComments/Record/0', $body, $this->authHeaders());
    return !empty($res['json']['result']['id']);
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'subject'           => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'description'       => isset($activity['note']) ? $activity['note'] : '',
      'activitytype'      => 'Call',
      'date_start'        => date('Y-m-d', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
      'time_start'        => date('H:i:s', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
      'parent_id'         => $remoteId,
      'assigned_user_id'  => '',
    );
    $res = $this->jsonPost($this->base() . '/Events/Record/0', $body, $this->authHeaders());
    return !empty($res['json']['result']['id']);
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
    $this->createNote($id, array('content' => sprintf(
      "ICTContact: %s | Disposition: %s | Agent: %s | Duration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'].' '.$p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments'])));
    $this->createActivity($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'time_connect'=>$p['time_connect'], 'note'=>$p['disposition_crm'].' - '.$p['history_comments']));
    return array('remote_id' => $id, 'remote_module' => 'Contacts');
  }
}
