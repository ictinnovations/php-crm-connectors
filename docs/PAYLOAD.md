# Campaign-result payload

`AbstractCrmConnector::run($payload)` accepts an associative array. Any key you
omit is filled from `AbstractCrmConnector::PAYLOAD_DEFAULTS`, so you only pass
what you have. Keys the connectors read:

| Key | Type | Meaning |
|-----|------|---------|
| `remote_id` | string\|null | Known CRM record id. If set, `run()` skips the phone/email lookup and updates it directly. |
| `remote_module` | string\|null | CRM module the `remote_id` belongs to (e.g. `Contacts`, `Leads`). Returned back to you. |
| `phone` | string\|null | Contact phone. Normalised (digits only) before CRM search/create. |
| `email` | string\|null | Contact email. Secondary lookup key. |
| `first_name` | string\|null | |
| `last_name` | string\|null | Falls back to `first_name` or `"Unknown"` where the CRM requires a surname. |
| `campaign_name` | string\|null | Used in note/activity subjects. |
| `disposition` | string\|null | Your raw disposition/outcome label. |
| `disposition_crm` | string\|null | The CRM-side value. Usually `mapDisposition($disposition)`; pass it explicitly or set a `disposition_map` in config. |
| `history_comments` | string\|null | Free-text note body (agent comments, summary). |
| `agent_title`, `agent_name` | string\|null | Who handled the call; included in the note. |
| `duration` | int | Talk time in seconds (call activity). |
| `time_connect` | int\|null | Unix timestamp the call connected (activity start). |
| `time_end` | int\|null | Unix timestamp the call ended. |
| `recording_url` | string\|null | Link to the recording, if any. |
| `extension_id`, `contact_id`, `campaign_id`, `spool_id`, `call_status` | mixed | Carried through for your own correlation; connectors may ignore them. |

## Disposition mapping

Provide a `disposition_map` in the connector config to translate your outcome
labels to CRM-native values:

```php
$crm = ConnectorFactory::make('zoho', [
    /* creds... */
    'disposition_map' => ['Interested' => 'Qualified', 'DNC' => 'Do Not Contact'],
]);
$crm->mapDisposition('Interested'); // 'Qualified'  (unmapped values pass through)
```

Then set `disposition_crm => $crm->mapDisposition($yourLabel)` in the payload,
or just set `disposition` and map it yourself before calling `run()`.
