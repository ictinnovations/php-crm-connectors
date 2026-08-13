<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Copper CRM Integration.
 * Auth: 3 static headers. Base: https://api.copper.com/developer_api/v1
 ****************************************************************** */

class Coppercrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'coppercrmhttp';

  public $integrationData = array(
    'api_base'    => 'https://api.copper.com/developer_api/v1',
    'access_token'=> '',
    'application' => 'developer_api',
    'user_email'  => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='coppercrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['coppercrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Copper CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('api_base'=>array('API Base',true),'access_token'=>array('Access Token',true),
                   'application'=>array('Application',true),'user_email'=>array('User Email',true)) as $k => $m) {
      $form['coppercrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  protected function authHeaders()
  {
    return array(
      'X-PW-AccessToken: ' . (string)$this->integrationData['access_token'],
      'X-PW-Application: ' . (string)$this->integrationData['application'],
      'X-PW-UserEmail: '   . (string)$this->integrationData['user_email'],
    );
  }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }
  public function authenticate() { return !empty($this->integrationData['access_token']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $res = $this->jsonPost($this->base() . '/people/search',
                           array('phone_numbers' => array($phone), 'page_size' => 5),
                           $this->authHeaders());
    if (!empty($res['json'][0]['id'])) return $res['json'][0]['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $res = $this->jsonPost($this->base() . '/people/search',
                           array('emails' => array($email), 'page_size' => 5),
                           $this->authHeaders());
    if (!empty($res['json'][0]['id'])) return $res['json'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array(
      'name'          => trim((isset($c['first_name'])?$c['first_name']:'') . ' ' . (isset($c['last_name'])?$c['last_name']:'')) ?: 'ICTContact',
      'first_name'    => isset($c['first_name']) ? $c['first_name'] : '',
      'last_name'     => isset($c['last_name'])  ? $c['last_name']  : '',
      'emails'        => !empty($c['email']) ? array(array('email'=>$c['email'],'category'=>'work')) : array(),
      'phone_numbers' => !empty($c['phone']) ? array(array('number'=>$c['phone'],'category'=>'work')) : array(),
    );
    $res = $this->jsonPost($this->base() . '/people', $body, $this->authHeaders());
    if (!empty($res['json']['id'])) return $res['json']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->base() . '/people/' . urlencode($remoteId), $fields, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'type'          => array('category'=>'user', 'id'=>0),
      'details'       => isset($note['content']) ? $note['content'] : (string)$note,
      'activity_date' => time(),
      'parent'        => array('type'=>'person', 'id'=>(int)$remoteId),
    );
    $res = $this->jsonPost($this->base() . '/activities', $body, $this->authHeaders());
    return !empty($res['json']['id']);
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'type'          => array('category'=>'user', 'id'=>0),
      'details'       => 'Call: ' . (isset($activity['note']) ? $activity['note'] : ''),
      'activity_date' => isset($activity['time_connect']) ? (int)$activity['time_connect'] : time(),
      'parent'        => array('type'=>'person', 'id'=>(int)$remoteId),
    );
    $res = $this->jsonPost($this->base() . '/activities', $body, $this->authHeaders());
    return !empty($res['json']['id']);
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
      'time_connect'=>$p['time_connect'],
      'note'=>sprintf("Campaign: %s; Disposition: %s; Agent: %s; Duration: %ds; %s",
        $p['campaign_name'], $p['disposition_crm'],
        trim($p['agent_title'].' '.$p['agent_name']), (int)$p['duration'], $p['history_comments'])));
    return array('remote_id' => $id, 'remote_module' => 'Person');
  }
}
