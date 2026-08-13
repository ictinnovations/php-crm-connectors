<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Monday.com Integration.
 * Auth: `Authorization: <token>` (no Bearer prefix). API: GraphQL.
 ****************************************************************** */

class Mondaycrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'mondaycrmhttp';

  public $integrationData = array(
    'api_url'  => 'https://api.monday.com/v2',
    'api_token'=> '',
    'board_id' => '',
    'phone_col'=> '',   // column id for phone
    'email_col'=> '',   // column id for email
  );

  public static function search($aFilter = array()) { $aFilter['type']='mondaycrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['mondaycrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Monday.com Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('api_url'=>array('API URL',true),'api_token'=>array('API Token',true),
                   'board_id'=>array('Board ID',true),
                   'phone_col'=>array('Phone Column ID',false),'email_col'=>array('Email Column ID',false)) as $k => $m) {
      $form['mondaycrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  protected function authHeaders() { return array('Authorization: ' . (string)$this->integrationData['api_token']); }
  public function authenticate() { return !empty($this->integrationData['api_token']); }

  protected function gql($query, array $variables = array())
  {
    $body = array('query' => $query);
    if (!empty($variables)) $body['variables'] = $variables;
    return $this->jsonPost((string)$this->integrationData['api_url'], $body, $this->authHeaders());
  }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    return $this->searchByColumn((string)$this->integrationData['phone_col'], $phone);
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    return $this->searchByColumn((string)$this->integrationData['email_col'], $email);
  }

  protected function searchByColumn($columnId, $value)
  {
    if (empty($columnId) || empty($value) || empty($this->integrationData['board_id'])) return null;
    $boardId = (int)$this->integrationData['board_id'];
    $query = 'query($boardId:[ID!]!, $columnId:String!, $columnValues:[String]) {'
           . '  items_page_by_column_values(board_id:$boardId, columns:[{column_id:$columnId, column_values:$columnValues}], limit:1) {'
           . '    items { id name }'
           . '  }'
           . '}';
    $res = $this->gql($query, array('boardId'=>array($boardId), 'columnId'=>$columnId, 'columnValues'=>array($value)));
    if (!empty($res['json']['data']['items_page_by_column_values']['items'][0]['id'])) {
      return $res['json']['data']['items_page_by_column_values']['items'][0]['id'];
    }
    return null;
  }

  public function createContact(array $c)
  {
    if (empty($this->integrationData['board_id'])) return null;
    $boardId = (int)$this->integrationData['board_id'];
    $name    = trim((isset($c['first_name'])?$c['first_name']:'') . ' ' . (isset($c['last_name'])?$c['last_name']:'')) ?: 'ICTContact';
    $colVals = array();
    if (!empty($this->integrationData['phone_col']) && !empty($c['phone'])) {
      $colVals[$this->integrationData['phone_col']] = array('phone'=>$c['phone'], 'countryShortName'=>'US');
    }
    if (!empty($this->integrationData['email_col']) && !empty($c['email'])) {
      $colVals[$this->integrationData['email_col']] = array('email'=>$c['email'], 'text'=>$c['email']);
    }
    $query = 'mutation($boardId:ID!, $itemName:String!, $cols:JSON) {'
           . '  create_item(board_id:$boardId, item_name:$itemName, column_values:$cols) { id }'
           . '}';
    $res = $this->gql($query, array('boardId'=>$boardId, 'itemName'=>$name, 'cols'=>json_encode($colVals)));
    if (!empty($res['json']['data']['create_item']['id'])) return $res['json']['data']['create_item']['id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId) || empty($this->integrationData['board_id'])) return false;
    $query = 'mutation($boardId:ID!, $itemId:ID!, $cols:JSON) {'
           . '  change_multiple_column_values(board_id:$boardId, item_id:$itemId, column_values:$cols) { id }'
           . '}';
    $res = $this->gql($query, array(
      'boardId' => (int)$this->integrationData['board_id'],
      'itemId'  => (int)$remoteId,
      'cols'    => json_encode($fields),
    ));
    return !empty($res['json']['data']['change_multiple_column_values']['id']);
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    $body = isset($note['content']) ? $note['content'] : (string)$note;
    $query = 'mutation($itemId:ID!, $body:String!) { create_update(item_id:$itemId, body:$body) { id } }';
    $res = $this->gql($query, array('itemId'=>(int)$remoteId, 'body'=>$body));
    return !empty($res['json']['data']['create_update']['id']);
  }

  public function createActivity($remoteId, array $activity) { return $this->createNote($remoteId, $activity); }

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
    return array('remote_id' => $id, 'remote_module' => 'Item');
  }
}
