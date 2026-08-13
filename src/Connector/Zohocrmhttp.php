<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Zoho CRM Integration.
 *
 * Auth shape: OAuth2 refresh-token flow against accounts.zoho.com/oauth/v2/token
 * (region-specific). Bearer is sent as `Authorization: Zoho-oauthtoken <token>`
 * — NOT a standard Bearer.
 ****************************************************************** */

class Zohocrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'zohocrmhttp';

  public $integrationData = array(
    'accounts_url'   => 'https://accounts.zoho.com',
    'api_base'       => 'https://www.zohoapis.com/crm/v6',
    'client_id'      => '',
    'client_secret'  => '',
    'refresh_token'  => '',
    'module'         => 'Contacts',
  );

  public static function search($aFilter = array())
  {
    $aFilter['type'] = 'zohocrmhttp';
    return parent::search($aFilter);
  }

  public function form($form)
  {
    $form['zohocrmhttp_config'] = array(
      '#type' => 'fieldset', '#custom' => 'custom',
      '#title' => t('Zoho CRM Configuration'),
      '#attributes' => array('class' => 'inside'),
    );
    foreach (array(
      'accounts_url'  => array('Accounts URL', true, 'e.g. https://accounts.zoho.com (or .eu, .in, .com.au)'),
      'api_base'      => array('API Base', true, 'e.g. https://www.zohoapis.com/crm/v6'),
      'client_id'     => array('Client ID', true, ''),
      'client_secret' => array('Client Secret', true, ''),
      'refresh_token' => array('Refresh Token', true, ''),
    ) as $k => $meta) {
      $form['zohocrmhttp_config'][$k] = array(
        '#type' => 'textfield', '#title' => t($meta[0]),
        '#required' => $meta[1], '#description' => t($meta[2]),
        '#default_value' => $this->integrationData[$k],
      );
    }
    $form['zohocrmhttp_config']['module'] = array(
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
    $url = rtrim((string)$this->integrationData['accounts_url'], '/') . '/oauth/v2/token';
    $res = $this->formPost($url, array(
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

  protected function authHeaders()
  {
    $token = $this->authenticate();
    return array('Authorization: Zoho-oauthtoken ' . $token);
  }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $url = rtrim((string)$this->integrationData['api_base'], '/') . '/' . $this->integrationData['module']
         . '/search?criteria=' . urlencode("(Phone:equals:$phone)");
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['data'][0]['id'])) return $res['json']['data'][0]['id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = rtrim((string)$this->integrationData['api_base'], '/') . '/' . $this->integrationData['module']
         . '/search?email=' . urlencode($email);
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['data'][0]['id'])) return $res['json']['data'][0]['id'];
    return null;
  }

  public function createContact(array $c)
  {
    $rec = array(
      'First_Name' => isset($c['first_name']) ? $c['first_name'] : '',
      'Last_Name'  => !empty($c['last_name']) ? $c['last_name'] : (isset($c['first_name']) ? $c['first_name'] : 'Unknown'),
      'Phone'      => isset($c['phone']) ? $c['phone'] : '',
      'Email'      => isset($c['email']) ? $c['email'] : '',
    );
    $url = rtrim((string)$this->integrationData['api_base'], '/') . '/' . $this->integrationData['module'];
    $res = $this->jsonPost($url, array('data' => array($rec)), $this->authHeaders());
    if (!empty($res['json']['data'][0]['details']['id'])) {
      $this->logCrm('createContact ok id=' . $res['json']['data'][0]['details']['id']);
      return $res['json']['data'][0]['details']['id'];
    }
    $this->logCrm('createContact FAILED http=' . $res['code']);
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $url = rtrim((string)$this->integrationData['api_base'], '/') . '/' . $this->integrationData['module']
         . '/' . urlencode($remoteId);
    $res = $this->jsonPut($url, array('data' => array($fields)), $this->authHeaders());
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $rec = array(
      'Note_Title'   => isset($note['subject']) ? $note['subject'] : 'ICTContact',
      'Note_Content' => isset($note['content']) ? $note['content'] : (string)$note,
      'Parent_Id'    => $remoteId,
      '$se_module'   => $this->integrationData['module'],
    );
    $url = rtrim((string)$this->integrationData['api_base'], '/') . '/Notes';
    $res = $this->jsonPost($url, array('data' => array($rec)), $this->authHeaders());
    return !empty($res['json']['data'][0]['code']) && $res['json']['data'][0]['code'] === 'SUCCESS';
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $rec = array(
      'Subject'                  => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'Call_Type'                => 'Outbound',
      'Call_Status'              => 'Completed',
      'Call_Duration_in_seconds' => isset($activity['duration']) ? (int)$activity['duration'] : 0,
      'Description'              => isset($activity['note']) ? $activity['note'] : '',
      'Who_Id'                   => $remoteId,
      'Call_Start_Time'          => date('Y-m-d\TH:i:sP', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
    );
    $url = rtrim((string)$this->integrationData['api_base'], '/') . '/Calls';
    $res = $this->jsonPost($url, array('data' => array($rec)), $this->authHeaders());
    return !empty($res['json']['data'][0]['code']) && $res['json']['data'][0]['code'] === 'SUCCESS';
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
      $this->updateContact($id, array('Description' => $p['disposition_crm']));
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
