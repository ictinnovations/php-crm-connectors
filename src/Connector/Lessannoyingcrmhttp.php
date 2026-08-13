<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Less Annoying CRM Integration.
 * Auth: RPC-style — all calls POST / with JSON {UserCode, APIToken,
 *       Function, Parameters: {...}}.
 ****************************************************************** */

class Lessannoyingcrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'lessannoyingcrmhttp';

  public $integrationData = array(
    'api_url'   => 'https://api.lessannoyingcrm.com',
    'user_code' => '',
    'api_token' => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='lessannoyingcrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['lessannoyingcrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Less Annoying CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('api_url'=>array('API URL',true),'user_code'=>array('User Code',true),
                   'api_token'=>array('API Token',true)) as $k => $m) {
      $form['lessannoyingcrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  protected function rpc($function, array $parameters)
  {
    $body = array(
      'UserCode'   => $this->integrationData['user_code'],
      'APIToken'   => $this->integrationData['api_token'],
      'Function'   => $function,
      'Parameters' => $parameters,
    );
    return $this->jsonPost((string)$this->integrationData['api_url'], $body);
  }

  public function authenticate() { return !empty($this->integrationData['api_token']); }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $res = $this->rpc('SearchContacts', array('SearchTerm' => $phone, 'NumRows' => 5));
    if (!empty($res['json']['Result'][0]['ContactId'])) return $res['json']['Result'][0]['ContactId'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $res = $this->rpc('SearchContacts', array('SearchTerm' => $email, 'NumRows' => 5));
    if (!empty($res['json']['Result'][0]['ContactId'])) return $res['json']['Result'][0]['ContactId'];
    return null;
  }

  public function createContact(array $c)
  {
    $params = array(
      'FirstName' => isset($c['first_name']) ? $c['first_name'] : '',
      'LastName'  => isset($c['last_name'])  ? $c['last_name']  : '',
      'Phone'     => !empty($c['phone']) ? array(array('Type'=>'Work','Phone'=>$c['phone'])) : array(),
      'Email'     => !empty($c['email']) ? array(array('Type'=>'Work','Address'=>$c['email'])) : array(),
    );
    $res = $this->rpc('CreateContact', $params);
    if (!empty($res['json']['ContactId'])) return $res['json']['ContactId'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $fields['ContactId'] = $remoteId;
    $res = $this->rpc('EditContact', $fields);
    return !empty($res['json']['Status']) && $res['json']['Status'] === 'Success';
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $res = $this->rpc('CreateNote', array(
      'ContactId' => $remoteId,
      'Note'      => isset($note['content']) ? $note['content'] : (string)$note,
    ));
    return !empty($res['json']['Status']) && $res['json']['Status'] === 'Success';
  }

  public function createActivity($remoteId, array $activity)
  {
    // LessAnnoying has no native call activity — add as a note
    return $this->createNote($remoteId, array(
      'content' => (isset($activity['subject']) ? $activity['subject'] : 'Call') . "\n"
                 . (isset($activity['note']) ? $activity['note'] : '')));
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
      "ICTContact: %s | Disposition: %s | Agent: %s | Duration: %ds\n%s",
      (string)$p['campaign_name'], (string)$p['disposition_crm'],
      trim($p['agent_title'].' '.$p['agent_name']),
      (int)$p['duration'], (string)$p['history_comments'])));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
