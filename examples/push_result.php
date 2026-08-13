<?php
/**
 * Push a call outcome to a CRM.
 *
 *   composer install   # or use tests/bootstrap.php as the autoloader
 *   CRM=zoho ZOHO_CLIENT_ID=.. ZOHO_CLIENT_SECRET=.. ZOHO_REFRESH_TOKEN=.. \
 *     php examples/push_result.php
 */

require __DIR__ . '/../vendor/autoload.php';  // or: require __DIR__ . '/../tests/bootstrap.php';

use ICTInnovations\CrmConnectors\ConnectorFactory;
use ICTInnovations\CrmConnectors\Support\FileTokenStore;
use ICTInnovations\CrmConnectors\Support\CallableLogger;

$crm = ConnectorFactory::make(
    getenv('CRM') ?: 'zoho',
    [
        'client_id'     => getenv('ZOHO_CLIENT_ID'),
        'client_secret' => getenv('ZOHO_CLIENT_SECRET'),
        'refresh_token' => getenv('ZOHO_REFRESH_TOKEN'),
        'module'        => 'Leads',
        'disposition_map' => ['Interested' => 'Qualified'],
    ],
    new FileTokenStore(sys_get_temp_dir() . '/crm-tokens.json'),
    new CallableLogger(fn($lvl, $msg) => fwrite(STDERR, "[$lvl] $msg\n"))
);

$result = $crm->run([
    'phone'           => '+1 (202) 555-0147',
    'first_name'      => 'Jane',
    'last_name'       => 'Doe',
    'email'           => 'jane@example.com',
    'campaign_name'   => 'Summer Outreach',
    'disposition'     => 'Interested',
    'disposition_crm' => $crm->mapDisposition('Interested'),
    'duration'        => 73,
    'history_comments'=> 'Asked for a callback next week.',
    'time_connect'    => time(),
]);

echo $result
    ? "Pushed. remote_id={$result['remote_id']} module={$result['remote_module']}\n"
    : "Push failed (check credentials / logs).\n";
