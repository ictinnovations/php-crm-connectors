<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * ActiveCampaign Integration.
 *
 * Auth shape: static header `Api-Token: <key>` — no token endpoint.
 * Base URL: https://ACCOUNT.api-us1.com/api/3
 ****************************************************************** */

class Activecampaignhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'activecampaignhttp';

  public $integrationData = array(
    'api_base'   => '',       // e.g. https://account.api-us1.com/api/3
    'api_token'  => '',
    'tag_id'     => '',       // optional — tag added on every call
  );

  public static function search($aFilter = array()) { $aFilter['type']='activecampaignhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['activecampaignhttp_config'] = array(
      '#type'=>'fieldset','#custom'=>'custom','#title'=>t('ActiveCampaign Configuration'),
      '#attributes'=>array('class'=>'inside'));
    $form['activecampaignhttp_config']['api_base'] = array(
      '#type'=>'textfield','#title'=>t('API Base'),'#required'=>true,
      '#description'=>t('e.g. https://account.api-us1.com/api/3'),
      '#default_value'=>$this->integrationData['api_base']);
    $form['activecampaignhttp_config']['api_token'] = array(
      '#type'=>'textfield','#title'=>t('API Token'),'#required'=>true,
      '#default_value'=>$this->integrationData['api_token']);
    $form['activecampaignhttp_config']['tag_id'] = array(
      '#type'=>'textfield','#title'=>t('Tag ID (optional)'),
      '#description'=>t('Numeric tag id added to every contact on call. Blank = skip.'),
      '#default_value'=>$this->integrationData['tag_id']);
    return $form;
  }

  protected function authHeaders() { return array('Api-Token: ' . (string)$this->integrationData['api_token']); }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }

  public function authenticate() { return !empty($this->integrationData['api_token']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $res = $this->jsonGet($this->base() . '/contacts?filters[phone]=' . urlencode($phone), $this->authHeaders());
    if (!empty($res['json']['contacts'][0]['id'])) return $res['json']['contacts'][0]['id'];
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
    $body = array('contact' => array(
      'firstName' => isset($c['first_name']) ? $c['first_name'] : '',
      'lastName'  => isset($c['last_name'])  ? $c['last_name']  : '',
      'phone'     => isset($c['phone']) ? $c['phone'] : '',
      'email'     => isset($c['email']) ? $c['email'] : '',
    ));
    if (empty($body['contact']['email'])) {
      // ActiveCampaign requires email for create — fabricate a placeholder
      $body['contact']['email'] = 'phone_' . preg_replace('/\D/', '', (string)$c['phone']) . '@invalid.local';
    }
    $res = $this->jsonPost($this->base() . '/contacts', $body, $this->authHeaders());
    if (!empty($res['json']['contact']['id'])) return $res['json']['contact']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPut($this->base() . '/contacts/' . urlencode($remoteId),
                          array('contact' => $fields), $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = array('note' => array(
      'note'    => isset($note['content']) ? $note['content'] : (string)$note,
      'reltype' => 'Subscriber',
      'relid'   => $remoteId,
    ));
    $res = $this->jsonPost($this->base() . '/notes', $body, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createActivity($remoteId, array $activity)
  {
    // ActiveCampaign has no native call-activity object — fall back to a note.
    return $this->createNote($remoteId, array(
      'content' => isset($activity['subject']) ? $activity['subject'] . "\n" . (isset($activity['note']) ? $activity['note'] : '') : (string)$activity
    ));
  }

  protected function addTag($remoteId)
  {
    if (empty($remoteId) || empty($this->integrationData['tag_id'])) return;
    $this->jsonPost($this->base() . '/contactTags',
                    array('contactTag' => array('contact' => $remoteId, 'tag' => (int)$this->integrationData['tag_id'])),
                    $this->authHeaders());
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

    $this->createNote($id, array('content' => sprintf(
      "ICTContact: %s\nDisposition: %s\nAgent: %s\nDuration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'].' '.$p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments'])));
    $this->addTag($id);

    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
