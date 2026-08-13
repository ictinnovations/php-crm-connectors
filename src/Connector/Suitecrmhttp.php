<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * SuiteCRM Integration (V8 JSON:API).
 *
 * Auth shape: OAuth2 via /Api/access_token with configurable grant
 * (client_credentials or password). Bearer cached in crm_token_store.
 * Ported from supplied Suitecrmhttp.php reference with Rev 2 fixes.
 ****************************************************************** */

class Suitecrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'suitecrmhttp';

  public $integrationData = array(
    'base_url'      => '',          // e.g. https://suite.example.com
    'grant_type'    => 'client_credentials',
    'client_id'     => '',
    'client_secret' => '',
    'username'      => '',
    'password'      => '',
    'module'        => 'Contacts',
  );

  public static function search($aFilter = array())
  {
    $aFilter['type'] = 'suitecrmhttp';
    return parent::search($aFilter);
  }

  public function form($form)
  {
    $form['suitecrmhttp_config'] = array(
      '#type'       => 'fieldset',
      '#custom'     => 'custom',
      '#title'      => t('SuiteCRM Configuration'),
      '#attributes' => array('class' => 'inside'),
    );
    $form['suitecrmhttp_config']['base_url'] = array(
      '#type' => 'textfield', '#title' => t('Base URL'), '#required' => true,
      '#description' => t('No trailing slash. e.g. https://suite.example.com'),
      '#default_value' => $this->integrationData['base_url'],
    );
    $form['suitecrmhttp_config']['grant_type'] = array(
      '#type' => 'select', '#title' => t('Grant Type'),
      '#options' => array('client_credentials' => 'Client Credentials', 'password' => 'Password'),
      '#default_value' => $this->integrationData['grant_type'],
    );
    $form['suitecrmhttp_config']['client_id'] = array(
      '#type' => 'textfield', '#title' => t('Client ID'), '#required' => true,
      '#default_value' => $this->integrationData['client_id'],
    );
    $form['suitecrmhttp_config']['client_secret'] = array(
      '#type' => 'textfield', '#title' => t('Client Secret'), '#required' => true,
      '#default_value' => $this->integrationData['client_secret'],
    );
    $form['suitecrmhttp_config']['username'] = array(
      '#type' => 'textfield', '#title' => t('Username (password grant only)'),
      '#default_value' => $this->integrationData['username'],
    );
    $form['suitecrmhttp_config']['password'] = array(
      '#type' => 'textfield', '#title' => t('Password (password grant only)'),
      '#default_value' => $this->integrationData['password'],
    );
    $form['suitecrmhttp_config']['module'] = array(
      '#type' => 'select', '#title' => t('Default Module'),
      '#options' => array('Contacts' => 'Contacts', 'Leads' => 'Leads'),
      '#default_value' => $this->integrationData['module'],
    );
    return $form;
  }

  /* ---------- Auth -------------------------------------------- */

  public function authenticate()
  {
    $cached = $this->tokenGet('access_token');
    if (!empty($cached)) return $cached;

    $base = rtrim((string)$this->integrationData['base_url'], '/');
    if (empty($base)) return null;
    $body = array(
      'grant_type'    => $this->integrationData['grant_type'],
      'client_id'     => $this->integrationData['client_id'],
      'client_secret' => $this->integrationData['client_secret'],
    );
    if ($this->integrationData['grant_type'] === 'password') {
      $body['username'] = $this->integrationData['username'];
      $body['password'] = $this->integrationData['password'];
    }
    $res = $this->jsonPost($base . '/Api/access_token', $body,
                           array('Content-Type: application/vnd.api+json'));
    if (empty($res['json']['access_token'])) {
      $this->logCrm('authenticate FAILED http=' . $res['code']);
      return null;
    }
    $token   = $res['json']['access_token'];
    $expires = isset($res['json']['expires_in']) ? (int)$res['json']['expires_in'] : 3600;
    $this->tokenPut('access_token', $token, time() + max(60, $expires - 60));
    return $token;
  }

  protected function authHeaders()
  {
    $token = $this->authenticate();
    return array(
      'Authorization: Bearer ' . $token,
      'Content-Type: application/vnd.api+json',
      'Accept: application/vnd.api+json',
    );
  }

  /* ---------- Method surface ---------------------------------- */

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $base = rtrim((string)$this->integrationData['base_url'], '/');
    $url  = $base . '/Api/V8/module/' . $this->integrationData['module']
          . '?fields[' . $this->integrationData['module'] . ']=id,phone_work,phone_mobile'
          . '&filter[operator]=or'
          . '&filter[phone_work][eq]=' . urlencode($phone)
          . '&filter[phone_mobile][eq]=' . urlencode($phone)
          . '&page[size]=1';
    $res  = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['data'][0]['id'])) return $res['json']['data'][0]['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $base = rtrim((string)$this->integrationData['base_url'], '/');
    $url  = $base . '/Api/V8/module/' . $this->integrationData['module']
          . '?fields[' . $this->integrationData['module'] . ']=id,email1'
          . '&filter[email1][eq]=' . urlencode($email)
          . '&page[size]=1';
    $res  = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['data'][0]['id'])) return $res['json']['data'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $base = rtrim((string)$this->integrationData['base_url'], '/');
    $body = array('data' => array(
      'type' => $this->integrationData['module'],
      'attributes' => array(
        'first_name'  => isset($c['first_name']) ? $c['first_name'] : '',
        'last_name'   => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
        'phone_work'  => isset($c['phone']) ? $c['phone'] : '',
        'email1'      => isset($c['email']) ? $c['email'] : '',
      ),
    ));
    $res = $this->jsonPost($base . '/Api/V8/module', $body, $this->authHeaders());
    if (!empty($res['json']['data']['id'])) {
      $this->logCrm('createContact ok id=' . $res['json']['data']['id']);
      return $res['json']['data']['id'];
    }
    $this->logCrm('createContact FAILED http=' . $res['code']);
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $base = rtrim((string)$this->integrationData['base_url'], '/');
    $body = array('data' => array(
      'type' => $this->integrationData['module'],
      'id'   => $remoteId,
      'attributes' => $fields,
    ));
    $res = $this->jsonPatch($base . '/Api/V8/module', $body, $this->authHeaders());
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $base = rtrim((string)$this->integrationData['base_url'], '/');
    $body = array('data' => array(
      'type' => 'Notes',
      'attributes' => array(
        'name'        => isset($note['subject']) ? $note['subject'] : 'ICTContact Note',
        'description' => isset($note['content']) ? $note['content'] : (string)$note,
        'parent_type' => $this->integrationData['module'],
        'parent_id'   => $remoteId,
      ),
    ));
    $res = $this->jsonPost($base . '/Api/V8/module', $body, $this->authHeaders());
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $base = rtrim((string)$this->integrationData['base_url'], '/');
    $body = array('data' => array(
      'type' => 'Calls',
      'attributes' => array(
        'name'              => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
        'description'       => isset($activity['note']) ? $activity['note'] : '',
        'direction'         => 'Outbound',
        'status'            => 'Held',
        'duration_hours'    => floor(((int)$activity['duration']) / 3600),
        'duration_minutes'  => floor((((int)$activity['duration']) % 3600) / 60),
        'date_start'        => date('Y-m-d H:i:s', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
        'parent_type'       => $this->integrationData['module'],
        'parent_id'         => $remoteId,
      ),
    ));
    $res = $this->jsonPost($base . '/Api/V8/module', $body, $this->authHeaders());
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function pushCampaignResult(array $p)
  {
    if (!$this->authenticate()) return null;

    $id = !empty($p['remote_id']) ? $p['remote_id'] : null;
    if (empty($id) && !empty($p['phone'])) $id = $this->findContactByPhone($p['phone']);
    if (empty($id) && !empty($p['email'])) $id = $this->findContactByEmail($p['email']);
    if (empty($id)) {
      $id = $this->createContact(array(
        'first_name' => $p['first_name'],
        'last_name'  => $p['last_name'],
        'phone'      => $p['phone'],
        'email'      => $p['email'],
      ));
    }
    if (empty($id)) return null;

    if (!empty($p['disposition_crm'])) {
      $this->updateContact($id, array('description' => $p['disposition_crm']));
    }

    $noteText = sprintf("ICTContact Campaign: %s\nDisposition: %s\nAgent: %s\nDuration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'] . ' ' . $p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments']);
    $this->createNote($id, array('subject' => 'ICTContact', 'content' => $noteText));

    $this->createActivity($id, array(
      'subject'      => 'ICTContact: ' . $p['campaign_name'],
      'time_connect' => $p['time_connect'],
      'duration'     => $p['duration'],
      'note'         => $p['disposition_crm'] . ' — ' . $p['history_comments'],
    ));

    return array('remote_id' => $id, 'remote_module' => $this->integrationData['module']);
  }
}
