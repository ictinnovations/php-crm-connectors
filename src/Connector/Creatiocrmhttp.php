<?php

namespace ICTInnovations\CrmConnectors\Connector;

/* ******************************************************************
 * Creatio (BPMonline) CRM Integration.
 * Auth: POST /ServiceModel/AuthService.svc/Login → returns .ASPXAUTH +
 * BPMCSRF cookies. Subsequent calls send BPMCSRF header + Cookie.
 * API: OData v4 at /0/odata
 ****************************************************************** */

class Creatiocrmhttp extends \ICTInnovations\CrmConnectors\AbstractCrmConnector
{
  public $type = 'creatiocrmhttp';

  public $integrationData = array(
    'base_url' => '',     // e.g. https://mycompany.creatio.com
    'username' => '',
    'password' => '',
  );

  public static function search($aFilter = array()) { $aFilter['type']='creatiocrmhttp'; return parent::search($aFilter); }

  public function form($form)
  {
    $form['creatiocrmhttp_config'] = array('#type'=>'fieldset','#custom'=>'custom',
      '#title'=>t('Creatio CRM Configuration'),'#attributes'=>array('class'=>'inside'));
    foreach (array('base_url'=>array('Base URL',true),'username'=>array('Username',true),
                   'password'=>array('Password',true)) as $k => $m) {
      $form['creatiocrmhttp_config'][$k] = array('#type'=>'textfield','#title'=>t($m[0]),
        '#required'=>$m[1],'#default_value'=>$this->integrationData[$k]);
    }
    return $form;
  }

  public function authenticate()
  {
    $cached_csrf = $this->tokenGet('bpmcsrf');
    $cached_jar  = $this->tokenGet('aspx_cookie');
    if (!empty($cached_csrf) && !empty($cached_jar)) return true;

    $url = rtrim((string)$this->integrationData['base_url'], '/') . '/ServiceModel/AuthService.svc/Login';
    $body = json_encode(array(
      'UserName'     => $this->integrationData['username'],
      'UserPassword' => $this->integrationData['password'],
    ));

    // Use raw curl so we can capture Set-Cookie headers
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json', 'ForceUseSession: true'));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_HEADER, 1);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
    $raw = curl_exec($ch);
    $hdr_size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) { $this->logCrm('authenticate FAILED http=' . $code); return false; }

    $headers = substr($raw, 0, $hdr_size);
    $cookies = array();
    $csrf = '';
    if (preg_match_all('/Set-Cookie:\s*([^=]+)=([^;]+)/i', $headers, $m)) {
      foreach ($m[1] as $i => $name) {
        $name = trim($name);
        $val  = trim($m[2][$i]);
        $cookies[$name] = $val;
        if (strcasecmp($name, 'BPMCSRF') === 0) $csrf = $val;
      }
    }
    if (empty($csrf)) { $this->logCrm('authenticate FAILED - no BPMCSRF'); return false; }

    $jar = http_build_query($cookies, '', '; ');   // store as serialised cookie header
    $this->tokenPut('bpmcsrf',     $csrf, time() + 3600);
    $this->tokenPut('aspx_cookie', $jar,  time() + 3600);
    return true;
  }

  protected function authHeaders()
  {
    if (!$this->authenticate()) return array();
    return array(
      'Cookie: ' . $this->tokenGet('aspx_cookie'),
      'BPMCSRF: ' . $this->tokenGet('bpmcsrf'),
      'Accept: application/json; odata=verbose',
      'ForceUseSession: true',
    );
  }
  protected function base() { return rtrim((string)$this->integrationData['base_url'], '/') . '/0/odata'; }

  public function findContactByPhone($phone)
  {
    if (empty($phone)) return null;
    $filter = "Phone eq '$phone' or MobilePhone eq '$phone'";
    $url = $this->base() . '/Contact?$filter=' . urlencode($filter) . '&$top=1&$select=Id';
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['value'][0]['Id'])) return $res['json']['value'][0]['Id'];
    return null;
  }

  public function findContactByEmail($email)
  {
    if (empty($email)) return null;
    $url = $this->base() . '/Contact?$filter=' . urlencode("Email eq '$email'") . '&$top=1&$select=Id';
    $res = $this->jsonGet($url, $this->authHeaders());
    if (!empty($res['json']['value'][0]['Id'])) return $res['json']['value'][0]['Id'];
    return null;
  }

  public function createContact(array $c)
  {
    $body = array(
      'Name'        => trim((isset($c['first_name'])?$c['first_name']:'') . ' ' . (isset($c['last_name'])?$c['last_name']:'')) ?: 'ICTContact',
      'GivenName'   => isset($c['first_name']) ? $c['first_name'] : '',
      'Surname'     => isset($c['last_name'])  ? $c['last_name']  : '',
      'Phone'       => isset($c['phone']) ? $c['phone'] : '',
      'Email'       => isset($c['email']) ? $c['email'] : '',
    );
    $res = $this->jsonPost($this->base() . '/Contact', $body, $this->authHeaders());
    if (!empty($res['json']['Id'])) return $res['json']['Id'];
    return null;
  }

  public function updateContact($remoteId, array $fields)
  {
    if (empty($remoteId)) return false;
    $res = $this->jsonPatch($this->base() . '/Contact(' . urlencode($remoteId) . ')', $fields, $this->authHeaders());
    return $res['code'] >= 200 && $res['code'] < 300;
  }

  public function createNote($remoteId, array $note)
  {
    if (empty($remoteId)) return false;
    // Creatio: write note as Activity of type Note
    return $this->createActivity($remoteId, array('subject' => 'Note', 'note' => isset($note['content']) ? $note['content'] : (string)$note));
  }

  public function createActivity($remoteId, array $activity)
  {
    if (empty($remoteId)) return false;
    $body = array(
      'Title'      => isset($activity['subject']) ? $activity['subject'] : 'ICTContact Call',
      'Notes'      => isset($activity['note']) ? $activity['note'] : '',
      'StartDate'  => date('Y-m-d\TH:i:s', isset($activity['time_connect']) ? $activity['time_connect'] : time()),
      'ContactId'  => $remoteId,
    );
    $res = $this->jsonPost($this->base() . '/Activity', $body, $this->authHeaders());
    return !empty($res['json']['Id']);
  }

  public function pushCampaignResult(array $p)
  {
    if (!$this->authenticate()) return null;
    $id = !empty($p['remote_id']) ? $p['remote_id'] : null;
    if (empty($id) && !empty($p['phone'])) $id = $this->findContactByPhone($p['phone']);
    if (empty($id) && !empty($p['email'])) $id = $this->findContactByEmail($p['email']);
    if (empty($id)) {
      $id = $this->createContact(array(
        'first_name'=>$p['first_name'],'last_name'=>$p['last_name'],
        'phone'=>$p['phone'],'email'=>$p['email']));
    }
    if (empty($id)) return null;
    $this->createActivity($id, array(
      'subject'=>'ICTContact: '.$p['campaign_name'],
      'time_connect'=>$p['time_connect'],
      'note'=>sprintf("Disposition: %s\nAgent: %s\nDuration: %ds\n%s",
        (string)$p['disposition_crm'], trim($p['agent_title'].' '.$p['agent_name']),
        (int)$p['duration'], (string)$p['history_comments'])));
    return array('remote_id' => $id, 'remote_module' => 'Contact');
  }
}
