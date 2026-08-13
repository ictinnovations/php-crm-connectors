<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * SugarCRM Integration (REST v11).
 *
 * Auth shape: OAuth2 password grant via /rest/v11/oauth2/token with
 * platform=base. Token sent as OAuth-Token header. Refresh token cached.
 ****************************************************************** */

class Sugarcrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'sugarcrmhttp';

  public $integrationData = array(
    'base_url'      => '',                  // e.g. https://sugar.example.com
    'client_id'     => 'sugar',
    'client_secret' => '',
    'username'      => '',
    'password'      => '',
    'platform'      => 'base',
    'api_version'   => 'v11',
    'module'        => 'Contacts',
  );

  public static function search($aFilter = array())
  {
    $aFilter['type'] = 'sugarcrmhttp';
    return parent::search($aFilter);
  }

  public function form($form)
  {
    $form['sugarcrmhttp_config'] = array(
      '#type' => 'fieldset', '#custom' => 'custom',
      '#title' => t('SugarCRM Configuration'),
      '#attributes' => array('class' => 'inside'),
    );
    foreach (array(
      'base_url'      => array('Base URL', true),
      'client_id'     => array('Client ID', true),
      'client_secret' => array('Client Secret', false),
      'username'      => array('Username', true),
      'password'      => array('Password', true),
      'platform'      => array('Platform', true),
      'api_version'   => array('API Version', false),
    ) as $k => $meta) {
      $form['sugarcrmhttp_config'][$k] = array(
        '#type' => 'textfield', '#title' => t($meta[0]), '#required' => $meta[1],
        '#default_value' => $this->integrationData[$k],
      );
    }
    $form['sugarcrmhttp_config']['module'] = array(
      '#type' => 'select', '#title' => t('Module'),
      '#options' => array('Contacts' => 'Contacts', 'Leads' => 'Leads'),
      '#default_value' => $this->integrationData['module'],
    );
    return $form;
  }

  public function authenticate()
  {
    $cached = $this->tokenGet('access_token');
    if (!empty($cached)) return $cached;
    $url = rtrim((string)$this->integrationData['base_url'], '/') . '/rest/' . $this->integrationData['api_version'] . '/oauth2/token';
    $res = $this->jsonPost($url, array(
      'grant_type'    => 'password',
      'client_id'     => $this->integrationData['client_id'],
      'client_secret' => $this->integrationData['client_secret'],
      'username'      => $this->integrationData['username'],
      'password'      => $this->integrationData['password'],
      'platform'      => $this->integrationData['platform'],
    ));
    if (empty($res['json']['access_token'])) {
      $this->logCrm('authenticate FAILED http=' . $res['code']);
      return null;
    }
    $expires = isset($res['json']['expires_in']) ? (int)$res['json']['expires_in'] : 3600;
    $this->tokenPut('access_token', $res['json']['access_token'], time() + max(60, $expires - 60));
    if (!empty($res['json']['refresh_token'])) {
      $this->tokenPut('refresh_token', $res['json']['refresh_token'], 0);
    }
    return $res['json']['access_token'];
  }

  protected function authHeaders()
  {
    $token = $this->authenticate();
    return array('OAuth-Token: ' . $token);
  }

  protected function apiUrl($path)
  {
    return rtrim((string)$this->integrationData['base_url'], '/')
         . '/rest/' . $this->integrationData['api_version'] . $path;
  }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $url = $this->apiUrl('/' . $this->integrationData['module'])
         . '?fields=id&max_num=1'
         . '&filter[0][$or][0][phone_work][$equals]=' . urlencode($phone)
         . '&filter[0][$or][1][phone_mobile][$equals]=' . urlencode($phone);
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['records'][0]['id'])) return $res['json']['records'][0]['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = $this->apiUrl('/' . $this->integrationData['module'])
         . '?fields=id&max_num=1&filter[0][email][$equals]=' . urlencode($email);
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['records'][0]['id'])) return $res['json']['records'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array(
      'first_name' => isset($c['first_name']) ? $c['first_name'] : '',
      'last_name'  => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'phone_work' => isset($c['phone']) ? $c['phone'] : '',
    );
    if (!empty($c['email'])) {
      $body['email'] = array(array('email_address' => $c['email'], 'primary_address' => 1));
    }
    $res = $this->jsonPost($this->apiUrl('/' . $this->integrationData['module']), $body, $this->authHeaders());
    if (!empty($res['json']['id'])) {
      $this->logCrm('createContact ok id=' . $res['json']['id']);
      return $res['json']['id'];
    }
    $this->logCrm('createContact FAILED http=' . $res['code']);
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->apiUrl('/' . $this->integrationData['module'] . '/' . urlencode($remoteId)),
                          $fields, $this->authHeaders());
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'name'         => isset($note['subject']) ? $note['subject'] : 'ICTContact Note',
      'description'  => isset($note['content']) ? $note['content'] : (string)$note,
      'parent_type'  => $this->integrationData['module'],
      'parent_id'    => $remoteId,
    );
    $res = $this->jsonPost($this->apiUrl('/Notes'), $body, $this->authHeaders());
    return !empty($res['json']['id']);
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $duration = isset($activity['duration']) ? (int)$activity['duration'] : 0;
    $body = array(
      'name'              => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'status'            => 'Held',
      'direction'         => 'Outbound',
      'duration_hours'    => floor($duration / 3600),
      'duration_minutes'  => floor(($duration % 3600) / 60),
      'date_start'        => date('Y-m-d H:i:s', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
      'description'       => isset($activity['note']) ? $activity['note'] : '',
      'parent_type'       => $this->integrationData['module'],
      'parent_id'         => $remoteId,
    );
    $res = $this->jsonPost($this->apiUrl('/Calls'), $body, $this->authHeaders());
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
        'first_name' => $p['first_name'], 'last_name' => $p['last_name'],
        'phone' => $p['phone'], 'email' => $p['email'],
      ));
    }
    if (empty($id)) return null;

    if (!empty($p['disposition_crm'])) {
      $this->updateContact($id, array('description' => $p['disposition_crm']));
    }
    $this->createNote($id, array(
      'subject' => 'ICTContact: ' . $p['campaign_name'],
      'content' => sprintf("Disposition: %s\nAgent: %s\nDuration: %ds\n%s",
        (string)$p['disposition_crm'],
        trim($p['agent_title'] . ' ' . $p['agent_name']),
        (int)$p['duration'], (string)$p['history_comments']),
    ));
    $this->createActivity($id, array(
      'subject'      => 'ICTContact: ' . $p['campaign_name'],
      'time_connect' => $p['time_connect'],
      'duration'     => $p['duration'],
      'note'         => $p['disposition_crm'] . ' — ' . $p['history_comments'],
    ));
    return array('remote_id' => $id, 'remote_module' => $this->integrationData['module']);
  }
}
