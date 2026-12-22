---
title: System Settings
description: System-wide settings for localization, debugging, documents, objects, and assets.
---

# System Settings

Open system settings in Pimcore Studio via the mega menu (*System* > *System Settings*). Restrict changes
to developers.

Pimcore stores these settings in `var/config/system_settings/system_settings.yaml` or in the settings store,
depending on your configuration. The production environment uses the settings store by default.

To save system settings into the settings store, add the following to your configuration:

```yaml
pimcore:
    config_location:
        system_settings:
            write_target:
                type: 'settings-store'
            read_target:
                type: 'settings-store'
```

### Switching from Symfony Configuration to the Settings Store

With the read target `settings-store`, the system settings are read from the settings store only. As long as it
holds no system settings, Pimcore falls back to the Symfony configuration, but no longer loads
`var/config/system_settings`. The settings saved in Studio before the switch are then replaced by the defaults
without any message. Copy them into the settings store before you switch:

1. Keep the targets as they are (by default, `write_target` is `symfony-config` and no `read_target` is set), so
   that the files in `var/config/system_settings` are loaded.

2. Copy the settings into the settings store:

   ```bash
   bin/console pimcore:config:copy-to-settings-store --dry-run
   bin/console pimcore:config:copy-to-settings-store
   ```

   The command copies the values as the Symfony configuration of the running environment holds them, so the
   files in `var/config/system_settings` and in `config/` are both covered. It writes to the settings store
   directly, whatever the targets are, so it also runs in the production environment. It copies the system
   settings and the settings that bundles register with it (see below), such as the appearance and branding
   settings of Pimcore Studio. At the end, it prints the configuration to set.

3. Set both targets to `settings-store` and clear the cache:

   ```yaml
   pimcore:
       config_location:
           system_settings:
               write_target:
                   type: 'settings-store'
               read_target:
                   type: 'settings-store'
   ```

4. Check the values in Studio (*System* > *System Settings*). The files in `var/config/system_settings` are no
   longer read and can be removed.

The command behaves as follows:

- An entry that already exists in the settings store is left unchanged and reported. Use `--force` to replace it
  with the values of the Symfony configuration.
- `--dry-run` lists the values that would be copied and writes nothing.
- If the files in `var/config/system_settings` are not loaded with the current targets (the `write_target` is
  not `symfony-config` or the `read_target` is `settings-store`), the command does not copy the system settings,
  as they would be the defaults, and ends with a non-zero exit code. Set the `write_target` back to
  `symfony-config`, remove the `read_target`, clear the cache and run the command again.
- Values that come from parameters or environment variables are stored as resolved values; the settings store
  does not follow later changes of the parameter or variable.
- The command changes no configuration and deletes no file. To undo it, delete the entry from the settings store
  (scope `pimcore_system_settings`, id `system_settings`) or set the targets back.

Saving the system settings in Studio with the write target `settings-store` and before setting the read target
(the way documented before this command existed) only stores the values the form shows. These no longer include
the values of `var/config/system_settings`, as Pimcore stops loading them as soon as the write target is
`settings-store`; they have to be entered again.

### Combinations of Targets

| `write_target` | `read_target` | System settings are read from | A save in Studio |
|----------------|---------------|-------------------------------|------------------|
| `symfony-config` (default) | not set (default) | Symfony configuration, including `var/config/system_settings` | writes `var/config/system_settings/system_settings.yaml`; only possible in debug mode |
| `settings-store` | not set | Symfony configuration, without `var/config/system_settings`; the settings store is not read | writes to the settings store, but the saved values are not read |
| `settings-store` | `settings-store` | settings store; while it holds no system settings, Symfony configuration without `var/config/system_settings` | writes to the settings store, and the saved values are read |
| `symfony-config` | `settings-store` | as above | writes a YAML file that is not read; only possible in debug mode |

Use the defaults or set both targets to `settings-store`.

### Adding Settings of a Bundle to the Command

A bundle adds a setting to `pimcore:config:copy-to-settings-store` with a service implementing
`Pimcore\Config\SettingsStoreCopy\ConfigProviderInterface`. Such services are tagged automatically. The
implementation names the settings store entry (scope and id) its setting is read from, the path of its
`config_location` node, and returns the values in the form the setting reads them from that entry. If the
configuration of the process does not hold the configured values, `getValues()` throws a
`Pimcore\Config\SettingsStoreCopy\ConfigNotLoadedException` with a message that says how to go on.

## Localization and Internationalization (i18n/l10n)

These settings specify content languages used in documents (properties tab), objects (localized fields),
shared translations, and anywhere else an editor selects a language. Fallback languages currently apply
to localized fields in objects and shared translations.

## Debug

Debugging settings for Pimcore, including debug email addresses and debug admin translations.

## Website

System settings for the CMS part of Pimcore.

## Documents

Settings for documents including version steps, default values, and URL settings.

## Objects

Version steps for objects.

## Assets

Settings for assets including version steps.

## Access System Config in a PHP Controller

Access the system configuration by injecting `SystemSettingsConfig`:

```php
<?php

namespace App\Controller;

use Pimcore\Bundle\CoreBundle\DependencyInjection\Configuration\DataObject\SystemSettingsConfig;
use Pimcore\Controller\FrontendController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class DefaultController extends FrontendController
{
    public function defaultAction(Request $request, SystemSettingsConfig $config): Response
    {
        $validLanguages = $config['general']['valid_languages'];
    }
}
```
