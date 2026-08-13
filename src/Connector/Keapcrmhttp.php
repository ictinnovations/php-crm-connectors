<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Keap (Infusionsoft) Integration.
 * Auth: OAuth2 refresh token against /token endpoint.
 ****************************************************************** */

class Keapcrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'keapcrmhttp';

  public $integrationData = array(
    'token_url'     => 'https://api.infusionsoft.com/token',
    'api_base'      => 'https://api.infusionsoft.com/crm/rest/v1',
    'client_id'     => '',
    'client_secret' => '',
    'refresh_token' => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='keapcrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['keapcrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Keap (Infusionsoft) Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('token_url'=>array('Token URL',true),'api_base'=>array('API Base',true),
                   'client_id'=>array('Client ID',true),'client_secret'=>array('Client Secret',true),
                   'refresh_token'=>array('Refresh Token',true)) as $k => $m) {
      $form['keapcrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  public function authenticate()
  {
    $cached = $this->tokenGet('access_token');
    if (!empty($cached)) return $cached;
    $res = $this->formPost((string)$this->integrationData['token_url'], array(
      'grant_type'    => 'refresh_token',
      'client_id'     => $this->integrationData['client_id'],
      'client_secret' => $this->integrationData['client_secret'],
      'refresh_token' => $this->integrationData['refresh_token'],
    ));
    if (empty($res['json']['access_token'])) {
      $this->logCrm('authenticate FAILED http=' . $res['code']);
      return null;
    }
    $expires = isset($res['json']['expires_in']) ? (int)$res['json']['expires_in'] : 86400;
    $this->tokenPut('access_token', $res['json']['access_token'], time() + max(60, $expires - 60));
    if (!empty($res['json']['refresh_token'])) $this->tokenPut('refresh_token', $res['json']['refresh_token'], 0);
    return $res['json']['access_token'];
  }

  protected function authHeaders() { return array('Authorization: Bearer ' . $this->authenticate()); }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    // Keap has no direct phone filter; fetch by general query
    $res = $this->jsonGet($this->base() . '/contacts?limit=10', $this->authHeaders());
    if (empty($res['json']['contacts'])) return null;
    foreach ($res['json']['contacts'] as $c) {
      if (!empty($c['phone_numbers'])) {
        foreach ($c['phone_numbers'] as $pn) {
          if (preg_replace('/\D/','',$pn['number']) === preg_replace('/\D/','',$phone)) return $c['id'];
        }
      }
    }
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $res = $this->jsonGet($this->base() . '/contacts?email=' . urlencode($email), $this->authHeaders());
    if (!empty($res['json']['contacts'][0]['id'])) return $res['json']['contacts'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array(
      'given_name'      => isset($c['first_name']) ? $c['first_name'] : '',
      'family_name'     => !empty($c['last_name']) ? $c['last_name'] : 'Unknown',
      'email_addresses' => !empty($c['email']) ? array(array('email'=>$c['email'],'field'=>'EMAIL1')) : array(),
      'phone_numbers'   => !empty($c['phone']) ? array(array('number'=>$c['phone'],'field'=>'PHONE1')) : array(),
    );
    $res = $this->jsonPost($this->base() . '/contacts', $body, $this->authHeaders());
    if (!empty($res['json']['id'])) return $res['json']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPatch($this->base() . '/contacts/' . urlencode($remoteId), $fields, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'contact_id' => (int)$remoteId,
      'title'      => isset($note['subject']) ? $note['subject'] : 'ICTContact Note',
      'body'       => isset($note['content']) ? $note['content'] : (string)$note,
      'user_id'    => 0,
    );
    $res = $this->jsonPost($this->base() . '/notes', $body, $this->authHeaders());
    return !empty($res['json']['id']);
  }

  public function createActivity($remoteId, array $activity) { return $this->createTask($remoteId, $activity); }

  public function createTask($remoteId, array $task)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'contact'       => array('id' => (int)$remoteId),
      'title'         => isset($task['subject']) ? $task['subject'] : 'ICTContact Call',
      'description'   => isset($task['note']) ? $task['note'] : '',
      'completed'     => true,
      'priority'      => 1,
    );
    $res = $this->jsonPost($this->base() . '/tasks', $body, $this->authHeaders());
    return !empty($res['json']['id']);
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
    $this->createNote($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'content'=>sprintf("Disposition: %s\nAgent: %s\nDuration: %ds\n%s",
        (string)$p['disposition_crm'], trim($p['agent_title'].' '.$p['agent_name']),
        (int)$p['duration'], (string)$p['history_comments'])));
    $this->createTask($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'note'=>$p['disposition_crm'].' - '.$p['history_comments']));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
