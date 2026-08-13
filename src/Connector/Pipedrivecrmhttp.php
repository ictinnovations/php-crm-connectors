<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Pipedrive Integration — canonical CrmHttp pattern.
 *
 * Auth shape: API token in query string (?api_token=). No token endpoint.
 * Field map: Pipedrive Person (id, name, phone[], email[]).
 ****************************************************************** */

class Pipedrivecrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'pipedrivecrmhttp';

  public $integrationData = array(
    'api_base'         => 'https://api.pipedrive.com/api/v1',
    'api_token'        => '',
    'status_field'     => '',   // optional custom field hash for status writeback
    'create_activity'  => 1,
    'activity_type'    => 'call',
  );

  public static function search($aFilter = array())
  {
    $aFilter['type'] = 'pipedrivecrmhttp';
    return parent::search($aFilter);
  }

  public function form($form)
  {
    $form['pipedrivecrmhttp_config'] = array(
      '#type'       => 'fieldset',
      '#custom'     => 'custom',
      '#title'      => t('Pipedrive CRM Configuration'),
      '#attributes' => array('class' => 'inside'),
    );
    $form['pipedrivecrmhttp_config']['api_base'] = array(
      '#type'          => 'textfield',
      '#title'         => t('API Base URL'),
      '#required'      => true,
      '#description'   => t('e.g. https://api.pipedrive.com/api/v1 or https://YOURCOMPANY.pipedrive.com/api/v1'),
      '#default_value' => $this->integrationData['api_base'],
    );
    $form['pipedrivecrmhttp_config']['api_token'] = array(
      '#type'          => 'textfield',
      '#title'         => t('API Token'),
      '#required'      => true,
      '#default_value' => $this->integrationData['api_token'],
    );
    $form['pipedrivecrmhttp_config']['status_field'] = array(
      '#type'          => 'textfield',
      '#title'         => t('Custom Status Field Hash (optional)'),
      '#description'   => t('Pipedrive custom field key to receive the mapped disposition. Leave blank to skip status update.'),
      '#default_value' => $this->integrationData['status_field'],
    );
    $form['pipedrivecrmhttp_config']['create_activity'] = array(
      '#type'          => 'checkbox',
      '#title'         => t('Create Pipedrive Activity for each call'),
      '#default_value' => $this->integrationData['create_activity'],
    );
    return $form;
  }

  /* ---------- Method surface ---------------------------------- */

  public function authenticate() { return true; /* static token */ }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $url = $this->urlWithToken('/persons/search') . '&fields=phone&exact_match=false&term=' . urlencode($phone);
    $res = $this->jsonGet($url);
    return $this->extractFirstId($res);
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = $this->urlWithToken('/persons/search') . '&fields=email&exact_match=true&term=' . urlencode($email);
    $res = $this->jsonGet($url);
    return $this->extractFirstId($res);
  }

  public function createContact(array $c)
  {
    $name = trim(((string)$c['first_name']) . ' ' . ((string)$c['last_name']));
    if ($name === '') $name = !empty($c['email']) ? $c['email'] : $c['phone'];
    $body = array('name' => $name);
    if (!empty($c['phone'])) $body['phone'] = array(array('value' => $c['phone'], 'primary' => true));
    if (!empty($c['email'])) $body['email'] = array(array('value' => $c['email'], 'primary' => true));
    $url  = $this->urlWithToken('/persons');
    $res  = $this->jsonPost($url, $body);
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
    $url = $this->urlWithToken('/persons/' . urlencode($remoteId));
    $res = $this->http('PUT', $url,
                       array('Content-Type: application/json', 'Accept: application/json'),
                       json_encode($fields));
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'content'   => isset($note['content']) ? $note['content'] : (string)$note,
      'person_id' => (int)$remoteId,
    );
    $url = $this->urlWithToken('/notes');
    $res = $this->jsonPost($url, $body);
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'subject'   => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'type'      => isset($activity['type']) ? $activity['type'] : $this->integrationData['activity_type'],
      'person_id' => (int)$remoteId,
      'duration'  => isset($activity['duration']) ? $activity['duration'] : '00:00:00',
      'note'      => isset($activity['note']) ? $activity['note'] : '',
      'done'      => 1,
    );
    $url = $this->urlWithToken('/activities');
    $res = $this->jsonPost($url, $body);
    return ($res['code'] >= 200 && $res['code'] < 300);
  }

  public function pushCampaignResult(array $p)
  {
    $this->authenticate();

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
    if (empty($id)) {
      $this->logCrm('pushCampaignResult aborted - no remote id obtained');
      return null;
    }

    if (!empty($this->integrationData['status_field']) && !empty($p['disposition_crm'])) {
      $this->updateContact($id, array($this->integrationData['status_field'] => $p['disposition_crm']));
    }

    $noteContent = sprintf("ICTContact Campaign: %s\nDisposition: %s\nAgent: %s\nDuration: %ds\n%s",
      (string)$p['campaign_name'],
      (string)$p['disposition_crm'],
      trim($p['agent_title'] . ' ' . $p['agent_name']),
      (int)$p['duration'],
      (string)$p['history_comments']);
    $this->createNote($id, array('content' => $noteContent));

    if (!empty($this->integrationData['create_activity'])) {
      $h = floor($p['duration'] / 3600);
      $m = floor(($p['duration'] % 3600) / 60);
      $s = $p['duration'] % 60;
      $this->createActivity($id, array(
        'subject'  => 'ICTContact: ' . $p['campaign_name'],
        'type'     => $this->integrationData['activity_type'],
        'duration' => sprintf('%02d:%02d:%02d', $h, $m, $s),
        'note'     => $p['disposition_crm'] . ' — ' . $p['history_comments'],
      ));
    }

    return array('remote_id' => $id, 'remote_module' => 'Person');
  }

  /* ---------- Helpers ----------------------------------------- */

  protected function urlWithToken($path)
  {
    $base = rtrim((string)$this->integrationData['api_base'], '/');
    $sep  = (strpos($path, '?') !== false) ? '&' : '?';
    return $base . $path . $sep . 'api_token=' . urlencode((string)$this->integrationData['api_token']);
  }

  protected function extractFirstId($res)
  {
    if (!is_array($res) || empty($res['json']['data']['items'])) return null;
    $first = reset($res['json']['data']['items']);
    if (!empty($first['item']['id'])) return $first['item']['id'];
    if (!empty($first['id']))         return $first['id'];
    return null;
  }
}
