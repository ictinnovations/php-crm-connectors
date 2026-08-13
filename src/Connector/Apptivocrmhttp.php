<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Apptivo CRM Integration.
 * Auth: apiKey + accessKey query params (Apptivo's REST is action-based).
 * Base: https://api.apptivo.com/app/dao/v6
 ****************************************************************** */

class Apptivocrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'apptivocrmhttp';

  public $integrationData = array(
    'api_base'   => 'https://api.apptivo.com/app/dao/v6',
    'api_key'    => '',
    'access_key' => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='apptivocrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['apptivocrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Apptivo CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('api_base'=>array('API Base',true),
                   'api_key'=>array('API Key',true), 'access_key'=>array('Access Key',true)) as $k => $m) {
      $form['apptivocrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  protected function withAuth($url)
  {
    $sep = (strpos($url, '?') !== false) ? '&' : '?';
    return $url . $sep
         . 'apiKey='    . urlencode((string)$this->integrationData['api_key'])
         . '&accessKey='. urlencode((string)$this->integrationData['access_key']);
  }
  protected function base() { return rtrim((string)$this->integrationData['api_base'], '/'); }
  public function authenticate() { return !empty($this->integrationData['api_key']) && !empty($this->integrationData['access_key']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $url = $this->withAuth($this->base() . '/contacts?action=searchByPhone&phone=' . urlencode($phone));
    $res = $this->jsonGet($url);
    if (!empty($res['json']['data'][0]['objectId'])) return $res['json']['data'][0]['objectId'];
    if (!empty($res['json']['contacts'][0]['objectId'])) return $res['json']['contacts'][0]['objectId'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = $this->withAuth($this->base() . '/contacts?action=searchByEmail&email=' . urlencode($email));
    $res = $this->jsonGet($url);
    if (!empty($res['json']['data'][0]['objectId'])) return $res['json']['data'][0]['objectId'];
    if (!empty($res['json']['contacts'][0]['objectId'])) return $res['json']['contacts'][0]['objectId'];
    return null;
  }

  public function createContact(array $c)
  {
    $obj = array(
      'firstName'    => isset($c['first_name']) ? $c['first_name'] : '',
      'lastName'     => !empty($c['last_name']) ? $c['last_name'] : 'Unknown',
      'phoneNumbers' => !empty($c['phone']) ? array(array('phoneType'=>'Work','phoneNumber'=>$c['phone'])) : array(),
      'emailAddresses' => !empty($c['email']) ? array(array('emailType'=>'Work','emailAddress'=>$c['email'])) : array(),
    );
    $url = $this->withAuth($this->base() . '/contacts?action=create');
    $res = $this->formPost($url, array('objectData' => json_encode($obj)));
    if (!empty($res['json']['contact']['objectId'])) return $res['json']['contact']['objectId'];
    if (!empty($res['json']['objectId'])) return $res['json']['objectId'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $fields['objectId'] = $remoteId;
    $url = $this->withAuth($this->base() . '/contacts?action=update');
    $res = $this->formPost($url, array('objectData' => json_encode($fields)));
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $obj = array(
      'noteText'      => isset($note['content']) ? $note['content'] : (string)$note,
      'objectRefName' => 'Contact',
      'objectRefId'   => $remoteId,
    );
    $url = $this->withAuth($this->base() . '/notes?action=create');
    $res = $this->formPost($url, array('objectData' => json_encode($obj)));
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $obj = array(
      'activityType'   => 'Call',
      'activitySubject'=> isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'description'    => isset($activity['note']) ? $activity['note'] : '',
      'duration'       => isset($activity['duration']) ? (int)$activity['duration'] : 0,
      'objectRefName'  => 'Contact',
      'objectRefId'    => $remoteId,
    );
    $url = $this->withAuth($this->base() . '/activities?action=create');
    $res = $this->formPost($url, array('objectData' => json_encode($obj)));
    return $res['code'] >= 200 && $res['code'] < 300;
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
    $this->createActivity($id, array('subject'=>'ICTContact: '.$p['campaign_name'],
      'duration'=>$p['duration'], 'note'=>$p['disposition_crm'].' - '.$p['history_comments']));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
