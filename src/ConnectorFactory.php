<?php

namespace ICTInnovations\CrmConnectors;

use ICTInnovations\CrmConnectors\Support\Logger;
use ICTInnovations\CrmConnectors\Support\TokenStore;

/**
 * Resolve a connector by short name and instantiate it with config.
 *
 *   $crm = ConnectorFactory::make('zoho', $config, $tokens, $logger);
 *   $crm->run($payload);
 *
 * Names are case-insensitive; both the short alias ('zoho') and the class
 * slug ('zohocrmhttp') resolve. Use ConnectorFactory::available() to list.
 */
final class ConnectorFactory
{
    /** short alias => class basename under Connector\ */
    private const MAP = [
        'activecampaign' => 'Activecampaignhttp',
        'agile'          => 'Agilecrmhttp',
        'apptivo'        => 'Apptivocrmhttp',
        'capsule'        => 'Capsulecrmhttp',
        'close'          => 'Closecrmhttp',
        'copper'         => 'Coppercrmhttp',
        'creatio'        => 'Creatiocrmhttp',
        'dynamics365'    => 'Dynamics365crmhttp',
        'freshsales'     => 'Freshsalescrmhttp',
        'keap'           => 'Keapcrmhttp',
        'lessannoying'   => 'Lessannoyingcrmhttp',
        'monday'         => 'Mondaycrmhttp',
        'pipedrive'      => 'Pipedrivecrmhttp',
        'salesforce'     => 'Salesforcehttp',
        'streak'         => 'Streakcrmhttp',
        'sugarcrm'       => 'Sugarcrmhttp',
        'suitecrm'       => 'Suitecrmhttp',
        'vtiger'         => 'Vtigercrmhttp',
        'yetiforce'      => 'Yetiforcecrmhttp',
        'zendesksell'    => 'Zendesksellcrmhttp',
        'zoho'           => 'Zohocrmhttp',
    ];

    public static function available(): array
    {
        return array_keys(self::MAP);
    }

    public static function make(string $name, array $config = [],
                                ?TokenStore $tokens = null, ?Logger $logger = null): AbstractCrmConnector
    {
        $key = strtolower(trim($name));
        // accept full slug too, e.g. 'zohocrmhttp'
        $class = self::MAP[$key] ?? null;
        if ($class === null) {
            foreach (self::MAP as $slug) {
                if (strtolower($slug) === $key) {
                    $class = $slug;
                    break;
                }
            }
        }
        if ($class === null) {
            throw new \InvalidArgumentException(
                "Unknown connector '$name'. Available: " . implode(', ', self::available()));
        }
        $fqcn = __NAMESPACE__ . '\\Connector\\' . $class;
        if (!class_exists($fqcn)) {
            throw new \RuntimeException("Connector class $fqcn not found");
        }
        return new $fqcn($config, $tokens, $logger);
    }
}
