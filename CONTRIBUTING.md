# Contributing to LibreNMS Nautobot

Thank you for contributing to `paulierco/librenms-nautobot`!

## Design Principles

1. **Keep Storage Simple:** Persist plugin configuration in LibreNMS's `plugins.settings` JSON column (`SettingsStore`). State that commands update at the same time belongs in the plugin's own database tables. Never edit a migration that has been released.
2. **Never Duplicate IPAM/VRF/VLAN/BGP Management:** Keep LibreNMS focused on operational context, reconciliation, physical/cabling visibility, compliance, lifecycle, and automation.
3. **Read-Only by Default:** All write features must be opt-in, permission-gated (`SettingsStore::canWrite`), audit-logged (`WriteAuditStore`), and blocked on ambiguous device matches.
4. **Nautobot 2.x & 3.x Compatibility:** Keep version-specific API behavior encapsulated in `src/Adapters/`.
5. **Keep the README Short:** It covers what the plugin does, how to install it and basic troubleshooting. Put new details in `docs/`.

## Local Verification Checklist

Before opening a pull request, run all checks from the repository root:

```bash
# 1. PHP syntax lint across all source, config, routes, and tests
find src config routes tests -name '*.php' -print0 | xargs -0 -n1 php -l

# 2. Standalone PHP unit & 10k-device scale tests
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php

# 3. Blade template syntax & compilation checks
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php

# 4. Composer manifest validation
composer validate --strict
```
