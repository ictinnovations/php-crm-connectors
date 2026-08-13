<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Vtiger CRM Integration.
 *
 * Auth shape: two-step challenge–response (getchallenge → md5(token+accessKey)
 * → sessionName). Session is cached in crm_token_store with 5-minute TTL.
 * Ported from the user-supplied Vtigerhttp.php reference with Rev 2 fixes:
 * adds createContact(), mapDisposition(), unified method surface.
 ****************************************************************** */

class Vtigercrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'vtigercrmhttp';

  public $integrationData = array(
    'api_url'      => '',          // e.g. https://yourcrm.example.com/webservice.php
    'username'     => '',
    'accesskey'    => '',
    'module'       => 'Contacts',  // default record type
    'session_ttl'  => 270,         // seconds; default ~4.5 min
  );

  private $sessionName = null;

  public static function search($aFilter = array())
  {
    $aFilter['type'] = 'vtigercrmhttp';
    return parent::search($aFilter);
  }

  public function form($form)
  {
    $form['vtigercrmhttp_config'] = array(
      '#type'       => 'fieldset',
      '#custom'     => 'custom',
      '#title'      => t('Vtiger CRM Configuration'),
      '#attributes' => array('class' => 'inside'),
    );
    $form['vtigercrmhttp_config']['api_url'] = array(
      '#type'          => 'textfield',
      '#title'         => t('Webservice URL'),
      '#required'      => true,
      '#description'   => t('e.g. https://YOURCRM/webservice.php'),
      '#default_value' => $this->integrationData['api_url'],
    );
    $form['vtigercrmhttp_config']['username'] = array(
      '#type'          => 'textfield',
      '#title'         => t('Username'),
      '#required'      => true,
      '#default_value' => $this->integrationData['username'],
    );
    $form['vtigercrmhttp_config']['accesskey'] = array(
      '#type'          => 'textfield',
      '#title'         => t('Access Key'),
      '#required'      => true,
      '#description'   => t('From My Preferences → Access Key inside Vtiger.'),
      '#default_value' => $this->integrationData['accesskey'],
    );
    $form['vtigercrmhttp_config']['module'] = array(
      '#type'          => 'select',
      '#title'         => t('Default Module'),
      '#options'       => array('Contacts' => 'Contacts', 'Leads' => 'Leads'),
      '#default_value' => $this->integrationData['module'],
    );
    return $form;
  }

  /* ---------- Auth (two-step challenge) ------------------------ */

  public function authenticate()
  {
    $cached = $this->tokenGet('session_name');
    if (!empty($cached)) { $this->sessionName = $cached; return $this->sessionName; }

    $url = $this->integrationData['api_url'];
    if (empty($url) || empty($this->integrationData['username']) || empty($this->integrationData['accesskey'])) {
      $this->logCrm('authenticate aborted - missing config');
      return null;
    }

    // Step 1 — getchallenge
    $step1 = $this->jsonGet($url . '?operation=getchallenge&username=' . urlencode($this->integrationData['username']));
    if (empty($step1['json']['success']) || empty($step1['json']['result']['token'])) {
      $this->logCrm('authenticate step1 FAILED');
      return null;
    }
    $token = $step1['json']['result']['token'];

    // Step 2 — login with md5(token + accessKey)
    $step2 = $this->formPost($url, array(
      'operation' => 'login',
      'username'  => $this->integrationData['username'],
      'accessKey' => md5($token . $this->integrationData['accesskey']),
    ));
    if (empty($step2['json']['success']) || empty($step2['json']['result']['sessionName'])) {
      $this->logCrm('authenticate step2 FAILED');
      return null;
    }
    $this->sessionName = $step2['json']['result']['sessionName'];
    $ttl = max(60, (int)$this->integrationData['session_ttl']);
    $this->tokenPut('session_name', $this->sessionName, time() + $ttl);
    return $this->sessionName;
  }

  /* ---------- Method surface ---------------------------------- */

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    return $this->queryFirstId("SELECT id FROM " . $this->integrationData['module']
      . " WHERE phone='" . $this->escape($phone) . "' OR mobile='" . $this->escape($phone) . "' LIMIT 1;");
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    return $this->queryFirstId("SELECT id FROM " . $this->integrationData['module']
      . " WHERE email='" . $this->escape($email) . "' LIMIT 1;");
  }

  public function createContact(array $c)
  {
    if (empty($this->sessionName) && !$this->authenticate()) return null;
    $element = array(
      'lastname'           => !empty($c['last_name']) ? $c['last_name'] : (!empty($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'firstname'          => isset($c['first_name']) ? $c['first_name'] : '',
      'phone'              => isset($c['phone']) ? $c['phone'] : '',
      'email'              => isset($c['email']) ? $c['email'] : '',
      'assigned_user_id'   => '',
    );
    $res = $this->formPost($this->integrationData['api_url'], array(
      'operation'   => 'create',
      'sessionName' => $this->sessionName,
      'elementType' => $this->integrationData['module'],
      'element'     => json_encode($element),
    ));
    if (!empty($res['json']['success']) && !empty($res['json']['result']['id'])) {
      $this->logCrm('createContact ok id=' . $res['json']['result']['id']);
      return $res['json']['result']['id'];
    }
    $this->logCrm('createContact FAILED: ' . substr((string)$res['raw'], 0, 200));
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId) || (empty($this->sessionName) && !$this->authenticate())) return false;
    // Vtiger update requires fetching current first to satisfy required fields
    $cur = $this->retrieve($remoteId);
    if (!is_array($cur)) return false;
    $merged = array_merge($cur, $fields, array('id' => $remoteId));
    $res = $this->formPost($this->integrationData['api_url'], array(
      'operation'   => 'update',
      'sessionName' => $this->sessionName,
      'element'     => json_encode($merged),
    ));
    return !empty($res['json']['success']);
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId) || (empty($this->sessionName) && !$this->authenticate())) return false;
    $element = array(
      'commentcontent'        => isset($note['content']) ? $note['content'] : (string)$note,
      'related_to'            => $remoteId,
      'assigned_user_id'      => '',
    );
    $res = $this->formPost($this->integrationData['api_url'], array(
      'operation'   => 'create',
      'sessionName' => $this->sessionName,
      'elementType' => 'ModComments',
      'element'     => json_encode($element),
    ));
    return !empty($res['json']['success']);
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId) || (empty($this->sessionName) && !$this->authenticate())) return false;
    $element = array(
      'subject'           => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'activitytype'      => 'Call',
      'date_start'        => date('Y-m-d', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
      'time_start'        => date('H:i:s', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
      'due_date'          => date('Y-m-d', isset($activity['time_end']) ? $activity['time_end'] : time()),
      'duration_hours'    => floor(((int)$activity['duration']) / 3600),
      'duration_minutes'  => floor((((int)$activity['duration']) % 3600) / 60),
      'eventstatus'       => 'Held',
      'visibility'        => 'Public',
      'description'       => isset($activity['note']) ? $activity['note'] : '',
      'parent_id'         => $remoteId,
      'assigned_user_id'  => '',
    );
    $res = $this->formPost($this->integrationData['api_url'], array(
      'operation'   => 'create',
      'sessionName' => $this->sessionName,
      'elementType' => 'Events',
      'element'     => json_encode($element),
    ));
    return !empty($res['json']['success']);
  }

  public function pushCampaignResult(array $p)
  {
    if (!$this->authenticate()) return null;

    $id = !empty($p['remote_id']) ? $p['remote_id'] : null;
    if (empty($id) && !empty($p['phone']))  $id = $this->findContactByPhone($p['phone']);
    if (empty($id) && !empty($p['email']))  $id = $this->findContactByEmail($p['email']);
    if (empty($id)) {
      $id = $this->createContact(array(
        'first_name' => $p['first_name'],
        'last_name'  => $p['last_name'],
        'phone'      => $p['phone'],
        'email'      => $p['email'],
      ));
    }
    if (empty($id)) { $this->logCrm('pushCampaignResult aborted - no remote id'); return null; }

    if (!empty($p['disposition_crm'])) {
      $this->updateContact($id, array('description' => $p['disposition_crm']));
    }

    $noteContent = sprintf("ICTContact Campaign: %s\nDisposition: %s\nAgent: %s\nDuration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'] . ' ' . $p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments']);
    $this->createNote($id, array('content' => $noteContent));

    $this->createActivity($id, array(
      'subject'      => 'ICTContact: ' . $p['campaign_name'],
      'time_connect' => $p['time_connect'],
      'time_end'     => $p['time_end'],
      'duration'     => $p['duration'],
      'note'         => $p['disposition_crm'] . ' — ' . $p['history_comments'],
    ));

    return array('remote_id' => $id, 'remote_module' => $this->integrationData['module']);
  }

  /* ---------- Helpers ----------------------------------------- */

  protected function queryFirstId($soql)
  {
    if (empty($this->sessionName) && !$this->authenticate()) return null;
    $url = $this->integrationData['api_url']
         . '?operation=query&sessionName=' . urlencode($this->sessionName)
         . '&query=' . urlencode($soql);
    $res = $this->jsonGet($url);
    if (!empty($res['json']['success']) && !empty($res['json']['result'][0]['id'])) {
      return $res['json']['result'][0]['id'];
    }
    return null;
  }

  protected function retrieve($remoteId)
  {
    if (empty($this->sessionName) && !$this->authenticate()) return null;
    $url = $this->integrationData['api_url']
         . '?operation=retrieve&sessionName=' . urlencode($this->sessionName)
         . '&id=' . urlencode($remoteId);
    $res = $this->jsonGet($url);
    if (!empty($res['json']['success']) && is_array($res['json']['result'])) {
      return $res['json']['result'];
    }
    return null;
  }

  protected function escape($s) { return str_replace("'", "\\'", (string)$s); }
}
