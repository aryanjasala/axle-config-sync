<p align="center"><img src=".wordpress-org/icon-256x256.png" alt="" width="88"></p>

<h1 align="center">Axle Config Sync</h1>

<p align="center">
  <a href="https://try.axlewp.com/axle-config-sync"><img src="https://img.shields.io/badge/Try%20in-WordPress%20Playground-3858e9?logo=wordpress&logoColor=white" alt="Try in WordPress Playground"></a>
  <a href="https://github.com/aryanjasala/axle-config-sync/releases/latest"><img src="https://img.shields.io/github/v/release/aryanjasala/axle-config-sync?label=release&color=2271b1" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.6%2B-3858e9?logo=wordpress&logoColor=white" alt="WordPress 6.6+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="PHP 7.4+">
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <br>
  <a href="https://github.com/aryanjasala/axle-config-sync/actions/workflows/phpcs.yml"><img src="https://github.com/aryanjasala/axle-config-sync/actions/workflows/phpcs.yml/badge.svg" alt="PHPCS"></a>
  <a href="https://github.com/aryanjasala/axle-config-sync/actions/workflows/phpstan.yml"><img src="https://github.com/aryanjasala/axle-config-sync/actions/workflows/phpstan.yml/badge.svg" alt="PHPStan"></a>
  <a href="https://github.com/aryanjasala/axle-config-sync/actions/workflows/unit-tests.yml"><img src="https://github.com/aryanjasala/axle-config-sync/actions/workflows/unit-tests.yml/badge.svg" alt="Unit tests"></a>
  <a href="https://github.com/aryanjasala/axle-config-sync/actions/workflows/e2e-tests.yml"><img src="https://github.com/aryanjasala/axle-config-sync/actions/workflows/e2e-tests.yml/badge.svg" alt="E2E tests"></a>
  <a href="https://github.com/aryanjasala/axle-config-sync/actions/workflows/plugin-check.yml"><img src="https://github.com/aryanjasala/axle-config-sync/actions/workflows/plugin-check.yml/badge.svg" alt="Plugin Check"></a>
</p>

<p align="center">Keep WordPress settings in git as JSON files, see what differs from the live site, and apply a chosen set with a preview and undo.</p>

<p align="center">
  <img src=".github/media/demo.gif" alt="Two settings changed in git: the status, the preview with before and after, Apply, and Undo from History" width="880">
</p>

---

Settings live in the database, not in files. Moving them from staging to production means clicking through every screen again, copying the whole database, or a per-feature export plugin with no diff and no undo. Axle Config Sync writes settings to one JSON file per item in a folder you commit to git, shows what differs on each site with a three-way status, and applies a chosen set with a preview, a change set and undo. IDs, URLs and secrets are made portable on the way.

> [!NOTE]
> Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.
>
> Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

## Features

- **Six providers**: core settings screens and tracked plugin options, theme mods, widgets per sidebar, classic menus with locations, block navigation, and roles
- **WooCommerce shipping**: zones, their locations and methods, and shipping classes, off until you turn them on on the Track tab. Methods are matched by type and position and updated in place, class costs travel by class slug, and every change to a zone needs the danger confirmation because it changes what customers pay
- **WooCommerce tax rates**: one file per tax class with every rate, postcodes and cities included, off until you turn them on on the Track tab. Missing classes are created, matching rates are updated in place, and every change needs the danger confirmation
- **Three-way status**: in sync, changed in files, changed on site, conflict, only in files, only on site, or blocked, so you know which side moved
- **Portable references**: pages, terms, media and menus travel as paths and slugs and resolve to the right IDs on the target. A missing page blocks the item with a plain message
- **URL placeholders**: the site URL becomes `{{home_url}}` and expands to the target's URL. Never a find and replace on serialized data
- **Secrets stay out of git**: keys and tokens are written as `{"$secret":"NAME"}` and resolve from `AXLE_SECRET_NAME`. `secrets check` fails CI when one is committed by hand
- **Per-environment values** in `env/<environment>.json`, picked by `AXLE_CONFIG_SYNC_ENV` or `wp_get_environment_type()`
- **Preview and consent**: before and after for every item; dangerous changes (default role, roles gaining admin capabilities, admin email, permalinks) need an explicit confirmation or `--allow-dangerous`
- **Drift watch**: a daily check tells you the same day when someone changes a tracked setting on the live site, with who and what (secrets masked), by admin notice, Site Health, and email or webhook when you turn them on. Keep the live value in the files, or put the files back with a preview and undo
- **Change sets and undo**: every apply is stored, rolled back on failure, and undoable. Undo checks nothing changed since, and is undoable too
- **Safe files**: Config Sync's own files are never unserialized (WP-CFM values are decoded with no classes allowed), and the screen and Site Health check the folder is not served over HTTP
- **WP-CLI** for deploys (`git pull && wp axle-config-sync apply --all --yes`), abilities for agents, REST routes, Site Health, privacy export and erase
- **Import from WP-CFM**: bring your bundles over in one step, with a preview that maps each item and says why one cannot be mapped. Nothing is applied to the site and WP-CFM's files are left alone
- **Managed in git, locked on production**: a setting that has a file says "Managed in git" on its own settings screen, in the Customizer and in the site title block, and a save is refused unless someone with the right capability chooses "Change it here anyway" (time-limited, logged, and kept out of drift until the next deploy). WP-CLI, deploys and Config Sync's own apply are never blocked

## Install

1. Download `axle-config-sync.zip` from the [latest release](https://github.com/aryanjasala/axle-config-sync/releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and activate it.

Or with WP-CLI:

```sh
wp plugin install https://github.com/aryanjasala/axle-config-sync/releases/latest/download/axle-config-sync.zip --activate
```

Needs WordPress 6.6+ and PHP 7.4+. To try it first, [try.axlewp.com/axle-config-sync](https://try.axlewp.com/axle-config-sync) opens a private WordPress in your browser with the latest release and some demo content. Nothing to install.

## Quick look

Export on staging and commit (here `AXLE_CONFIG_SYNC_DIR` points at a `config` folder of your repository):

```sh
wp axle-config-sync track 'woocommerce_*' --owner=woocommerce
wp axle-config-sync export --all
git add config && git commit -m "Update site settings"
```

On production, see what differs and apply:

```sh
git pull
wp axle-config-sync status            # exit 1 when anything differs, 2 on conflicts
wp axle-config-sync apply --all --dry-run
wp axle-config-sync apply --all --yes
wp axle-config-sync undo 12           # if it was wrong
```

Find out when someone changes a setting on production, and decide what to do:

```sh
wp axle-config-sync drift             # exit 1 when a setting drifted from its file
wp axle-config-sync export options/blogname   # keep the live value in the file
wp axle-config-sync apply options/blogname --yes   # or put the file back
```

Coming from WP-CFM:

```sh
wp axle-config-sync import wp-cfm --dry-run
wp axle-config-sync import wp-cfm
```

On production, a setting that has a file is locked on its settings screen. See what is managed:

```sh
wp axle-config-sync lock
```

## Screenshots

<table>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-1.png" alt="Status: every tracked item with its three-way state, and the bulk actions "Apply from files" and "Write to files""><br><sub>Status: every tracked item with its three-way state, and the bulk actions "Apply from files" and "Write to files"</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-2.png" alt="The preview before an apply: each change before and after, a dangerous change, and the confirmation it needs"><br><sub>The preview before an apply: each change before and after, a dangerous change, and the confirmation it needs</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-3.png" alt="One item's difference between the file and the site"><br><sub>One item's difference between the file and the site</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-4.png" alt="History: past applies with Undo"><br><sub>History: past applies with Undo</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-5.png" alt="Track: providers, plugin options, the lock on production, drift alerts and the option finder"><br><sub>Track: providers, plugin options, the lock on production, drift alerts and the option finder</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-6.png" alt="Drift: settings changed on the live site, who changed them, the Files and This site values, and the row actions"><br><sub>Drift: settings changed on the live site, who changed them, the Files and This site values, and the row actions</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-7.png" alt="Import: WP-CFM bundles, how each item maps, and what was left out"><br><sub>Import: WP-CFM bundles, how each item maps, and what was left out</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-8.png" alt="Discussion settings on production: a setting managed in git, with the notice and the Change it here anyway button"><br><sub>Discussion settings on production: a setting managed in git, with the notice and the Change it here anyway button</sub></td>
  </tr>
</table>

## Documentation

| Doc | What it covers |
| --- | --- |
| [Reference](docs/REFERENCE.md) | File format, three-way status, drift watch, WP-CFM migration, references, placeholders, secrets, environments, dangerous changes, hooks, abilities, WP-CLI, REST, data and privacy |
| [Development](docs/DEVELOPMENT.md) | Local setup, commands and tests |
| [Contributing](docs/CONTRIBUTING.md) | Pull requests, required checks and PR titles |
| [Releasing](docs/RELEASING.md) | How merged pull requests become releases |
| [Security](docs/SECURITY.md) | Reporting a vulnerability |
| [readme.txt](readme.txt) | What WordPress.org shows, with the FAQ and changelog |

## Project structure

```
axle-config-sync.php      plugin header and PSR-4 autoloader
src/
├── Plugin.php            creates the services
├── Engine.php            status, export, preview, apply, undo
├── Codec.php             exact JSON encoding, no unserialize
├── Marker.php            references and secret placeholders
├── References.php        IDs to paths and slugs, and back
├── Placeholders.php      {{home_url}} and {{site_url}}
├── Secrets.php           detection, masking, resolving
├── Environment.php       the environment and env/<name>.json
├── Directory.php         the config directory and its HTTP check
├── Rules.php             tracking rules in config-sync.json
├── State.php             hashes for three-way status
├── Danger.php            dangerous changes
├── Manifest.php          manifest.json and version checks
├── Changesets.php        change sets for undo
├── Drift.php             the drift watch, who changed it, alerts
├── Lock.php              managed in git, locked on production
├── Import/WpCfm.php      the WP-CFM import
├── Schema.php            the table and the daily purge
├── Registry.php          providers and apply order
├── Woo/                  the calls into WooCommerce
├── Providers/            options, theme mods, widgets, menus, navigation, roles
├── Privacy.php           export, erase and policy text
├── Abilities.php         abilities for agents
├── Rest/Controller.php   status, chunked apply, undo
├── Admin/                Settings > Config Sync
├── Health/SiteHealth.php the Site Health tests
└── Cli/                  wp axle-config-sync, import wp-cfm
assets/                   admin.css, admin.js, lock.js, lock.css
tests/
├── Unit/                 PHPUnit
└── e2e/                  Playwright specs, fixture and the Docker site
.wordpress-org/           screenshots
docs/                     reference, development, contributing, releasing
```

## More free plugins

Small plugins that each fill one gap in WordPress, all free with no pro version. Try them all together at [demo.axlewp.com](https://demo.axlewp.com/).

| | Plugin | What it does |
| --- | --- | --- |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-page-template-usage/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Page Template Usage](https://github.com/aryanjasala/axle-page-template-usage) | See which template every page uses, and fix the pages on a missing template |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-staging-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Staging Guard](https://github.com/aryanjasala/axle-staging-guard) | Stops staging copies from emailing real people or getting indexed, and can block live API calls |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-category-tag-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Category & Tag Trash](https://github.com/aryanjasala/axle-category-tag-trash) | A trash for categories, tags and custom terms, with undo and full restore |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-read-only-mode/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Read-Only Mode](https://github.com/aryanjasala/axle-read-only-mode) | Read-only mode for WordPress during migrations and deploys |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-block-restore/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Block Restore](https://github.com/aryanjasala/axle-block-restore) | Restore a single block from an old revision, not the whole post |
| <img src="https://raw.githubusercontent.com/aryanjasala/activity-log-with-undo/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Activity Log with Undo](https://github.com/aryanjasala/activity-log-with-undo) | An activity log where every change you can reverse has an Undo button |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-agent-approvals/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Agent Approvals](https://github.com/aryanjasala/axle-agent-approvals) | Hold risky AI agent calls for approval, preview what they change, and roll back a session |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-ai-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle AI Guard](https://github.com/aryanjasala/axle-ai-guard) | See and control every AI call your plugins make: cost, data sent, budgets and a kill switch |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-leftovers/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Leftovers](https://github.com/aryanjasala/axle-leftovers) | Find what deleted plugins and themes left behind, see who owns it and why, and clean it up with undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-license-tracker/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle License Tracker](https://github.com/aryanjasala/axle-license-tracker) | See which premium plugins are licensed, which lapsed and stopped getting updates, and what renews when |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-review/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Review](https://github.com/aryanjasala/axle-review) | Share drafts through private links, collect outside feedback as block Notes, and know when an approval is out of date |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-runtime-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Runtime Doctor](https://github.com/aryanjasala/axle-runtime-doctor) | Check OPcache coverage, the object cache, PHP support and limits, cron and more, with the fix for your host |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-sessions/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Sessions](https://github.com/aryanjasala/axle-sessions) | See every device signed in, sign out one, and limit sessions per role |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-smoke-test/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Smoke Test](https://github.com/aryanjasala/axle-smoke-test) | Check key pages after every update or deploy, see what broke and roll it back |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Trash](https://github.com/aryanjasala/axle-trash) | Templates, patterns, navigation menus, fonts and deleted users go to a trash first, with their original ID |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Doctor](https://github.com/aryanjasala/block-doctor) | Scan the site for broken blocks and fix them in bulk, with undo. See which posts use each block before you switch a plugin off |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-theme-ops/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Theme Ops](https://github.com/aryanjasala/block-theme-ops) | Find Site Editor changes that override your theme files, merge a theme update into them, reset them, send them to Git, move them to another site or lock them |
| <img src="https://raw.githubusercontent.com/aryanjasala/role-right-sizer/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Role Right-Sizer](https://github.com/aryanjasala/role-right-sizer) | Recommends the smallest role each user needs, from what they actually do |
| <img src="https://raw.githubusercontent.com/aryanjasala/update-rehearsal/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Update Rehearsal](https://github.com/aryanjasala/update-rehearsal) | Try plugin, theme, core and PHP updates, a new plugin, or life without one, on a disposable copy of your site in WordPress Playground first |

## License

Copyright Aryan Jasala. Licensed under [GPL-2.0-or-later](LICENSE.md).
