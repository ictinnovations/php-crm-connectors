<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Streak CRM Integration.
 * Auth: Google OAuth2 refresh-token flow. Token returned by Google.
 * Base: https://www.streak.com/api/v1 — data is organised as Boxes
 * inside Pipelines. Contacts are nested under Boxes.
 ****************************************************************** */

class Streakcrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'streakcrmhttp';

  public $integrationData = array(
    'token_url'     => 'https://oauth2.googleapis.com/token',
    'api_base'      => 'https://www.streak.com/api',
    'client_id'     => '',
    'client_secret' => '',
    'refresh_token' => '',
    'pipeline_key'  => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='streakcrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['streakcrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Streak CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('token_url'=>array('Token URL',true),'api_base'=>array('API Base',true),
                   'client_id'=>array('Google Client ID',true),'client_secret'=>array('Google Client Secret',true),
                   'refresh_token'=>array('Refresh Token',true),
                   'pipeline_key'=>array('Default Pipeline Key',true)) as $k => $m) {
      $form['streakcrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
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
    $expires = isset($res['json']['expires_in']) ? (int)$res['json']['expires_in'] : 3600;
    $this->tokenPut('access_token', $res['json']['access_token'], time() + max(60, $expires - 60));
    return $res['json']['access_token'];
  }

  protected function authHeaders() { return array('Authorization: Bearer ' . $this->authenticate()); }
  protected function v1() { return rtrim((string)$this->integrationData['api_base'], '/') . '/v1'; }
  protected function v2() { return rtrim((string)$this->integrationData['api_base'], '/') . '/v2'; }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    // Streak search across boxes/contacts by phone
    $res = $this->jsonGet($this->v1() . '/search?query=' . urlencode($phone), $this->authHeaders());
    if (!empty($res['json']['contacts'][0]['key'])) return $res['json']['contacts'][0]['key'];
    if (!empty($res['json']['results']['contacts'][0]['key'])) return $res['json']['results']['contacts'][0]['key'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $res = $this->jsonGet($this->v1() . '/search?query=' . urlencode($email), $this->authHeaders());
    if (!empty($res['json']['contacts'][0]['key'])) return $res['json']['contacts'][0]['key'];
    if (!empty($res['json']['results']['contacts'][0]['key'])) return $res['json']['results']['contacts'][0]['key'];
    return null;
  }

  public function createContact(array $c)
  {
    // Streak: create a Box (record) under the configured pipeline; contact info goes in fields.
    $pipeline = $this->integrationData['pipeline_key'];
    if (empty($pipeline)) return null;
    $name = trim((isset($c['first_name'])?$c['first_name']:'') . ' ' . (isset($c['last_name'])?$c['last_name']:'')) ?: 'ICTContact';
    $body = array(
      'name'         => $name,
      'pipelineKey'  => $pipeline,
    );
    $res = $this->jsonPost($this->v1() . '/pipelines/' . urlencode($pipeline) . '/boxes', $body, $this->authHeaders());
    $boxKey = !empty($res['json']['key']) ? $res['json']['key'] : null;
    if (empty($boxKey)) return null;

    // Attach phone/email as box-level fields (Streak uses custom field IDs — best-effort fallback)
    if (!empty($c['phone']) || !empty($c['email'])) {
      $fields = array();
      if (!empty($c['phone'])) $fields['phone'] = $c['phone'];
      if (!empty($c['email'])) $fields['email'] = $c['email'];
      $this->formPost($this->v1() . '/boxes/' . urlencode($boxKey), $fields, $this->authHeaders());
    }
    return $boxKey;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->formPost($this->v1() . '/boxes/' . urlencode($remoteId), $fields, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'boxKey'  => $remoteId,
      'message' => isset($note['content']) ? $note['content'] : (string)$note,
    );
    $res = $this->jsonPost($this->v1() . '/comments', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createActivity($remoteId, array $activity) { return $this->createTask($remoteId, $activity); }

  public function createTask($remoteId, array $task)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'boxKey' => $remoteId,
      'text'   => isset($task['subject']) ? $task['subject'] : 'ICTContact Call',
      'notes'  => isset($task['note']) ? $task['note'] : '',
      'status' => 'DONE',
    );
    $res = $this->jsonPost($this->v1() . '/tasks', $body, $this->authHeaders());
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
    $this->createNote($id, array('content' => sprintf(
      "ICTContact: %s | Disposition: %s | Agent: %s | Duration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'].' '.$p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments'])));
    return array('remote_id' => $id, 'remote_module' => 'Box');
  }
}
