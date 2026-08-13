# Changelog

## 0.1.0 — 2026-08-13

Initial release. Extracted and generalized from the ICTContact CRM integration
layer (28 CRM modules in production).

- `AbstractCrmConnector`: framework-agnostic base — curl HTTP helpers,
  pluggable `TokenStore`, pluggable `Logger`, config-driven disposition map,
  phone normalisation, `run()` entry point with payload defaults.
- 21 CRM connectors behind one `CrmConnectorInterface`: Zoho, Pipedrive,
  Salesforce, Dynamics 365, SugarCRM, SuiteCRM, Freshsales, Copper, Capsule,
  ActiveCampaign, Close, Keap, Zendesk Sell, Monday, Streak, Vtiger, Apptivo,
  Agile, Creatio, Less Annoying, YetiForce.
- `ConnectorFactory` registry (short-name and slug resolution).
- `InMemoryTokenStore`, `FileTokenStore`, `NullLogger`, `CallableLogger`.
- PHPUnit suite incl. a mocked end-to-end Zoho flow; PSR-4 + Composer.
