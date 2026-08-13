<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Salesforce Integration.
 *
 * Auth shape: OAuth2 refresh-token flow against /services/oauth2/token.
 * Returns access_token + instance_url; instance_url becomes the API base.
 * Tokens cached in crm_token_store (access_token + instance_url).
 ****************************************************************** */

class Salesforcehttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'salesforcehttp';

  public $integrationData = array(
    'login_url'      => 'https://login.salesforce.com',
    'client_id'      => '',
    'client_secret'  => '',
    'refresh_token'  => '',
    'api_version'    => 'v58.0',
    'module'         => 'Contact',
  );

  public static function search($aFilter = array())
  {
    $aFilter['type'] = 'salesforcehttp';
    return parent::search($aFilter);
  }

  public function form($form)
  {
    $form['salesforcehttp_config'] = array(
      '#type' => 'fieldset', '#custom' => 'custom',
      '#title' => t('Salesforce Configuration'),
      '#attributes' => array('class' => 'inside'),
    );
    foreach (array(
      'login_url'     => array('Login URL', true,  'https://login.salesforce.com or https://test.salesforce.com (sandbox)'),
      'client_id'     => array('Consumer Key', true, ''),
      'client_secret' => array('Consumer Secret', true, ''),
      'refresh_token' => array('Refresh Token', true, 'Obtain via OAuth web flow once; stored here and rotated automatically.'),
      'api_version'   => array('API Version', false, 'e.g. v58.0'),
    ) as $k => $meta) {
      $form['salesforcehttp_config'][$k] = array(
        '#type' => 'textfield', '#title' => t($meta[0]),
        '#required' => $meta[1], '#description' => t($meta[2]),
        '#default_value' => $this->integrationData[$k],
      );
    }
    $form['salesforcehttp_config']['module'] = array(
      '#type' => 'select', '#title' => t('Default Object'),
      '#options' => array('Contact' => 'Contact', 'Lead' => 'Lead'),
      '#default_value' => $this->integrationData['module'],
    );
    return $form;
  }

  /* ---------- Auth -------------------------------------------- */

  public function authenticate()
  {
    $cached = $this->tokenGet('access_token');
    if (!empty($cached)) return $cached;

    $url = rtrim((string)$this->integrationData['login_url'], '/') . '/services/oauth2/token';
    $res = $this->formPost($url, array(
      'grant_type'    => 'refresh_token',
      'client_id'     => $this->integrationData['client_id'],
      'client_secret' => $this->integrationData['client_secret'],
      'refresh_token' => $this->integrationData['refresh_token'],
    ));
    if (empty($res['json']['access_token']) || empty($res['json']['instance_url'])) {
      $this->logCrm('authenticate FAILED http=' . $res['code']);
      return null;
    }
    $this->tokenPut('access_token', $res['json']['access_token'], time() + 1800);
    $this->tokenPut('instance_url', $res['json']['instance_url'], 0);
    return $res['json']['access_token'];
  }

  protected function apiBase()
  {
    $instance = $this->tokenGet('instance_url');
    if (empty($instance)) { $this->authenticate(); $instance = $this->tokenGet('instance_url'); }
    return rtrim((string)$instance, '/') . '/services/data/' . $this->integrationData['api_version'];
  }

  protected function authHeaders()
  {
    $token = $this->authenticate();
    return array('Authorization: Bearer ' . $token);
  }

  /* ---------- Method surface ---------------------------------- */

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $soql = "SELECT Id FROM " . $this->integrationData['module']
          . " WHERE Phone = '" . $this->escape($phone) . "' OR MobilePhone = '" . $this->escape($phone) . "' LIMIT 1";
    return $this->soqlFirstId($soql);
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $soql = "SELECT Id FROM " . $this->integrationData['module']
          . " WHERE Email = '" . $this->escape($email) . "' LIMIT 1";
    return $this->soqlFirstId($soql);
  }

  public function createContact(array $c)
  {
    $body = array(
      'FirstName' => isset($c['first_name']) ? $c['first_name'] : '',
      'LastName'  => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'Phone'     => isset($c['phone']) ? $c['phone'] : '',
      'Email'     => isset($c['email']) ? $c['email'] : '',
    );
    if ($this->integrationData['module'] === 'Lead' && empty($body['Company'])) {
      $body['Company'] = trim($body['FirstName'] . ' ' . $body['LastName']) ?: 'ICTContact Lead';
    }
    $url = $this->apiBase() . '/sobjects/' . $this->integrationData['module'];
    $res = $this->jsonPost($url, $body, $this->authHeaders());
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
    $url = $this->apiBase() . '/sobjects/' . $this->integrationData['module'] . '/' . urlencode($remoteId);
    $res = $this->jsonPatch($url, $fields, $this->authHeaders());
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'ParentId' => $remoteId,
      'Title'    => isset($note['subject']) ? $note['subject'] : 'ICTContact Note',
      'Body'     => isset($note['content']) ? $note['content'] : (string)$note,
    );
    $url = $this->apiBase() . '/sobjects/Note';
    $res = $this->jsonPost($url, $body, $this->authHeaders());
    return !empty($res['json']['id']);
  }

  public function createActivity($remoteId, array $activity)
  {
    return $this->createTask($remoteId, $activity);
  }

  public function createTask($remoteId, array $task)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'Subject'               => isset($task['subject']) ? $task['subject'] : 'ICTContact Call',
      'WhoId'                 => $remoteId,
      'Status'                => 'Completed',
      'CallType'              => 'Outbound',
      'CallDurationInSeconds' => isset($task['duration']) ? (int)$task['duration'] : 0,
      'Description'           => isset($task['note']) ? $task['note'] : '',
      'ActivityDate'          => date('Y-m-d', isset($task['time_connect']) ? $task['time_connect'] : time()),
    );
    $url = $this->apiBase() . '/sobjects/Task';
    $res = $this->jsonPost($url, $body, $this->authHeaders());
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
        'first_name' => $p['first_name'],
        'last_name'  => $p['last_name'],
        'phone'      => $p['phone'],
        'email'      => $p['email'],
      ));
    }
    if (empty($id)) return null;

    if (!empty($p['disposition_crm'])) {
      $this->updateContact($id, array('Description' => $p['disposition_crm']));
    }

    $this->createTask($id, array(
      'subject'      => 'ICTContact: ' . $p['campaign_name'],
      'time_connect' => $p['time_connect'],
      'duration'     => $p['duration'],
      'note'         => $p['disposition_crm'] . ' — ' . $p['history_comments'],
    ));

    return array('remote_id' => $id, 'remote_module' => $this->integrationData['module']);
  }

  /* ---------- Helpers ----------------------------------------- */

  protected function soqlFirstId($soql)
  {
    $url = $this->apiBase() . '/query?q=' . urlencode($soql);
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['records'][0]['Id'])) return $res['json']['records'][0]['Id'];
    return null;
  }

  protected function escape($s) { return str_replace("'", "\\'", (string)$s); }
}
