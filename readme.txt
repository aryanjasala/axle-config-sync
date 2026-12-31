=== Axle Config Sync ===
Contributors: aryanjasala
Tags: config, deploy, staging, settings, git
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keep site settings in git as JSON files. See what differs from the live site, and apply a chosen set with a preview and undo.

== Description ==

Settings live in the database, not in files. Moving them from staging to production means clicking through every screen again, copying the whole database (which overwrites live orders, comments and users), or using an export plugin per feature with no diff and no undo. Sooner or later a staging API key, a staging URL or a test email address ends up on the live site.

Axle Config Sync writes your settings to one JSON file per item, in a folder you commit to git. On the other site it shows what differs, lets you pick what to apply, previews every change, and keeps a change set so you can undo.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

Part of Axle by AryanX, a family of plugins for running WordPress sites safely.

= What it syncs =

* **Options**: the core settings screens (General, Writing, Reading, Discussion, Media, Permalinks, Privacy), plus any plugin option you track by name or `prefix_*` pattern.
* **Theme mods** of the active theme.
* **Widgets**, one file per sidebar. Block widgets included.
* **Classic menus** with their items, order, parents and locations.
* **Block navigation** menus (`wp_navigation`).
* **Roles** and their capabilities.
* **WooCommerce shipping**: zones, locations, methods and shipping classes. Off until you turn it on.
* **WooCommerce tax rates**: every rate of every tax class. Off until you turn it on.

Templates, template parts and global styles belong in the theme; Block Theme Ops exports those.

= WooCommerce shipping =

Set shipping up on staging, commit the files, apply them on the live shop. No ID goes into a file: zones are matched by name, methods by type and position, class costs by class slug. Methods that match are updated in place, so open carts and other plugins still find them. The preview shows each change, such as "Europe: flat rate 5.00 to 6.00, free shipping added", every change to a zone needs the danger confirmation, and Undo puts the old zones back.

= WooCommerce tax rates =

One file per tax class, with country, state, postcodes, cities, rate, name, priority, compound and shipping for every rate. No rate ID goes into a file. Matching rates are updated in place, missing classes are created, and every change needs the danger confirmation. Undo puts the old rates back.

= Three-way status =

After every export and apply, the plugin remembers both sides, so it can tell "changed in files" from "changed on this site" and "changed in both" (a conflict). Each item shows one of: in sync, changed in files, changed on site, conflict, only in files, only on site, or blocked.

= IDs, URLs and secrets travel safely =

* IDs become paths. A front page is stored as `{"$ref":"post","type":"page","path":"about"}`, a menu as its slug, a logo as its file in uploads. On apply they resolve to the IDs on that site. If the page does not exist there, the item is blocked with a plain message.
* URLs become placeholders. The site's own URL is written as `{{home_url}}` and expanded to the target's URL on apply. It never runs a find and replace on serialized data.
* Secrets never go into files. Values under keys like `api_key`, `token` or `password`, and values that look random, are written as `{"$secret":"ACME_API_KEY"}`. Apply reads them from the constant `AXLE_SECRET_ACME_API_KEY`, then the environment variable, then a filter. If nothing sets it, the live value is kept and the preview says why.
* `env/production.json` sets values for production only, such as the admin email.

= Drift watch =

You set `comments off` in the files. Production has had them on since Tuesday, and the next deploy would turn them off again without a word. Config Sync finds that for you.

* A **daily check** (and one on demand) compares the live values with the files. A setting has drifted when it changed on the site after the files were written.
* New drift raises a **notice on the Config Sync screens** for people who can apply, a **Site Health** test, and, if you turn them on, an **email** and a **webhook**. Both are off by default. Each message lists the item, the value in the files and on the site (secrets masked), and who changed it.
* The plugin records the user and time when a tracked setting changes, with a cheap hook that ignores every other option. If Activity Log with Undo is active, its entry is used instead.
* "Keep site value" accepts the live value (when the folder cannot be written, you get the file to download or copy), and "Put back" is the normal apply with a preview and undo. Tick rows and use one bulk action for several.
* An **expected list** holds settings a site may change on purpose. They are never reported.
* `wp axle-config-sync drift` exits with 1 when anything drifted, so a deploy script can stop before it overwrites a live change.

= Managed in git, locked on production =

A client turns comments back on in Settings > Discussion, and next week's deploy silently turns them off again. The lock stops that when the change is made, not a day later.

* On production, a setting that has a file in your config folder says **Managed in git** on its own settings screen, in the Customizer and in the site title block. A save is refused with a notice. Only saves from the core settings screens, the Customizer and the REST settings endpoint are refused; a plugin or theme that writes a managed option on its own is let through and shows up as drift. The `axle_config_sync_lock_context` filter changes that.
* **Change it here anyway** is there for a real emergency. It needs the capability that owns the setting, lasts 30 minutes by default, only the person who chose it can save in that time, and it is logged (in Activity Log with Undo when that plugin is active). Until the next deploy puts the file value back, the setting is not reported as drift.
* WP-CLI, deploys and Config Sync's own apply are never blocked, and neither is anything while a staging copy runs. If the tracking rules or the folder cannot be read, nothing is locked. Axle Read-Only Mode is respected: no override is given during a freeze.
* Switch it off on the Track tab, or with `define( 'AXLE_CONFIG_SYNC_LOCK', false );`. Options only for now: theme mods, widgets and menus are not locked.

= Drift as a pull request =

Someone changed a setting on production and your files live in git. Instead of writing the file on the server, open a pull request with the live value.

* Set `AXLE_CONFIG_SYNC_GITHUB_TOKEN` and `AXLE_CONFIG_SYNC_GITHUB_REPO` in wp-config.php. The token is never saved in the database. Without it nothing is offered.
* Pick items on the Drift tab and choose "Open a pull request with the site values", or run `wp axle-config-sync drift-pr`.

= Lint before you commit =

`wp axle-config-sync lint` checks the config folder for a value that looks like a secret, a hard-coded home or machine address, and a role other than an administrator that can manage options, install plugins or promote users. It exits 1 when it finds one.

* `wp axle-config-sync lint --hook` prints a git pre-commit hook. The GitHub repository has a standalone `bin/lint.php` (https://github.com/aryanjasala/axle-config-sync/blob/main/bin/lint.php) that does the same in CI without WordPress. It is not part of the plugin you install from WordPress.org.

= Record what a settings screen changed =

You changed the settings of a plugin on staging and cannot say which options that touched. Press **Start recording** on the Track tab, save the settings, press **Stop recording**.

* The options that changed are listed, grouped into `prefix_*` patterns with the plugin that owns them. Tick the ones to track.
* Transients, counters, timestamps and options already tracked are left out. Only option names are kept, never values, and a recording ends by itself after 30 minutes.
* `wp axle-config-sync record start`, `status` and `track` do the same from the command line.

= Check pages after an apply =

A deploy applies settings and the checkout page is a white screen for ten minutes. On the Track tab, name the pages that must keep working. Config Sync loads them before and after every apply.

* A page that worked and is broken now (a server error, a critical error screen, a missing page) undoes the change set by itself, and History says which page broke.
* A page that was already broken is left out, and a slow page is only reported. The requests go to the pages you name on this site and follow up to 3 redirects.
* It is off until you name pages, and "Undo the change set when a page breaks" can be switched off to only report. `wp axle-config-sync apply` and the REST route report the same result.

= Moving from WP-CFM =

WP-CFM was closed on WordPress.org on January 14, 2026, at the author's request, and your deploy script may still call `wp config pull`. The Import card on the Status tab (shown while WP-CFM bundles exist) and `wp axle-config-sync import wp-cfm` read your bundles (the files in `wp-content/config` and the bundle list in the database, with or without WP-CFM active), show how each item maps and which cannot be mapped and why, and write Config Sync files. Nothing is applied to the site, and WP-CFM's files are left alone. Serialized values are decoded without loading any class; a value that holds a PHP object is left out with a reason. The reference has the commands side by side.

= Safe to apply =

* Preview first: before and after for every item, with warnings for missing pages, unset secrets and plugin version differences.
* **Dangerous changes** need an extra "I have read this" (or `--allow-dangerous`): the default role, registration, the admin email, permalinks, hiding production from search engines, and roles gaining powerful capabilities. Anyone who can write to your git repository could otherwise make themselves an admin through an apply.
* Values are written through the core API, so sanitize callbacks and plugin hooks run. If a callback changes a value, the item shows "applied with changes".
* If something fails halfway, the items already written are rolled back.
* **Undo** any apply from History. Undo refuses items that changed since, unless you choose "Undo anyway" (`--force` in WP-CLI). Undo is a change set too, so you can redo.
* Config Sync's own files are never unserialized, so a tampered file cannot inject PHP objects. Values in a WP-CFM bundle are decoded with no classes allowed, and a value that holds an object is refused.
* With Axle Read-Only Mode freezing the site, apply and undo are refused.

= WP-CLI =

The deploy one-liner:

`git pull && wp axle-config-sync apply --all --yes`

* `wp axle-config-sync status [--provider=] [--state=] [--format=]` exits with 1 when anything differs, except items that exist only on the site, and 2 on conflicts, for CI.
* `wp axle-config-sync diff <item>`, `export [<item>...] [--all] [--dir=]`, `apply [<item>...] [--all] [--dry-run] [--allow-dangerous] [--force] [--yes]`.
* `wp axle-config-sync undo <changeset> [--force]` and `changesets`.
* `wp axle-config-sync track <option-or-pattern>` and `untrack`.
* `wp axle-config-sync drift [--check] [--format=]` exits with 1 when a setting changed on the site after its file was written. `expected list|add|remove` manages the expected list, and `drift-alerts` shows or sets the email and webhook.
* `wp axle-config-sync import wp-cfm [--bundle=] [--dry-run]` imports WP-CFM bundles.
* `wp axle-config-sync secrets check [--dir=]` exits with 1 when a secret is committed by hand.
* `wp axle-config-sync env` prints the environment this site thinks it is in.

= For developers =

Every default, list, limit and message has a filter, and every step of an apply fires an action, so an activity log can group one apply into one change set. Third-party providers (for settings in a plugin's own tables) plug in through `axle_config_sync_providers`. Read-only abilities for AI agents on WordPress 6.9 and later; none of them can apply, undo or export. The full list is in [the reference](https://github.com/aryanjasala/axle-config-sync/blob/main/docs/REFERENCE.md).

= Privacy =

Change sets record the user who applied or exported, and when, and keep each setting's value before and after so an apply can be undone. That includes a secret that was filled in from a constant or an environment variable, once it has been written to the site. The drift watch also keeps the user ID and the time of the last change to each tracked setting, so it can say who changed it. Those records go away after the retention period once the setting no longer drifts. The plugin adds suggested text to Settings > Privacy and takes part in Tools > Export Personal Data and Erase Personal Data (erasing keeps the history without the user, and clears the user from drift records). Change sets are deleted after 30 days, or beyond 50. When someone chooses "Change it here anyway", the plugin stores their user ID and the time. Settings files can hold the admin email address; the preview flags email addresses and suggests an environment file for them.

== Frequently Asked Questions ==

= Where are the files? =

In `wp-content/uploads/axle-config-sync/` by default, with an `.htaccess` deny and an `index.php` that does nothing. Installs that already use `wp-content/axle-config` keep that folder, so an update never loses your files. If both folders exist, only the one in uploads is read, and the Status tab says the older one is ignored. To go on with the older one, set `AXLE_CONFIG_SYNC_DIR` to its path. On multisite each site has its own uploads folder; with the constant, and with the old folder, each site gets its own `sites/<id>/` subfolder.

= Can I keep the files in my git repository? =

Yes. Uploads is often left out of git, so move the folder with `define( 'AXLE_CONFIG_SYNC_DIR', '/path/to/repo/config' );` in wp-config.php, ideally outside the web root. Use a full path that starts with a slash, a drive letter or a network share. A relative path is ignored, the default folder is used and the Status tab names the value. A folder that is a symlink into the web root is protected like any other.

= Can the web server hand out my files? =

nginx ignores `.htaccess`, so the screen and Site Health request a test file over HTTP, or HTTPS when your site uses it, and remember the answer for an hour per folder. An export and a save of the tracking rules ask again each time. When the folder is served, or when nginx is the server and the check could not get through, they show the rule to add to the server block, and an export is refused until the folder is confirmed to be blocked. On multisite the rule covers every site's folder.

= Does it change content? =

No. Posts, pages, products, orders and users are content and are never touched. It only reads them to turn IDs into paths and back.

= Can it apply on deploy by itself? =

Not without a person or a command. Put `wp axle-config-sync apply --all --yes` in your deploy script; that is the supported way.

= A value is flagged as a secret but it is not one. =

Add the item (or `item#/json/pointer`) under "Not secrets" on the Track tab. The mark is saved to `config-sync.json`, so it is reviewed in git like everything else.

= What about WP-CFM bundles? =

Import them from the card on the Status tab or with `wp axle-config-sync import wp-cfm --dry-run` and then without `--dry-run`. Options map one to one. Widgets, menus and roles are left out with the reason, because Config Sync keeps them as their own items: run `wp axle-config-sync export --all` on the live site for those. `wp config pull all` in a deploy script becomes `wp axle-config-sync apply --all --yes`.

= Who changed a setting, if I do not have Activity Log with Undo? =

Config Sync records the user and the time when a tracked setting changes. A change made from WP-CLI, a scheduled task or a REST request shows that source instead of a name. Changes to menus and widgets are recorded per provider, so they show who last touched any item of it.

= Does the drift email or webhook send my secrets? =

No. Values are masked the same way as in the files: a secret shows as `{"$secret":"NAME"}`. Long values are cut at 200 characters (`axle_config_sync_drift_value_length`). Both channels are off until you turn them on.

= Can I still change a managed setting on production? =

Yes. Choose "Change it here anyway" on the settings screen (or in the notice after a refused save), then save again within the time window. The setting is not reported as drift until the next deploy. The fix that lasts is to change the file.

= Does the lock stop WP-CLI or my deploy? =

No. WP-CLI, cron, installs, Config Sync's own apply and undo, and a deploy that defines `AXLE_CONFIG_SYNC_DEPLOYING` are never blocked. The lock only looks at signed-in people using a settings screen, the Customizer or the settings REST route on production.

= Who can use it? =

People with the `manage_options` capability (network admins on multisite). The `axle_config_sync_capability` filter changes that. WP-CLI is not limited, with or without `--user`.

= What can each person see? =

Each kind of item needs its own capability to be listed, applied or undone: `manage_options` for options, `edit_theme_options` for theme mods, widgets, menus and navigation, `promote_users` and `edit_users` for roles, `manage_woocommerce` for WooCommerce. Items a person may not change are left out of their lists. History then says "and N items you cannot see" and offers no Undo for that change set, and an undo of it through REST is refused with 403. The `axle_config_sync_item_capabilities` filter changes what an item needs. If an undo includes a kind of setting that is switched off on the Track tab, it stops with a message instead of skipping it.

= Does it work on multisite? =

Yes, per site. Network options are not synced in this version. By default only network admins can use Config Sync. The `axle_config_sync_capability` filter gives it to site admins. Roles stay with network admins, because WordPress lets only them edit users on a network.

= What happens when I delete the plugin? =

Its options, the change set table, scheduled tasks, transients and per-user dismissals are removed on every site. The folder with the settings files stays, because it holds your settings and may be a git checkout. Delete `wp-content/uploads/axle-config-sync/` (or your own folder) by hand if you do not need it.

= Why is the plugin activation list not synced? =

Activating plugins from a file would let anyone who can push to the repository switch plugins on and off on the live site, so this version leaves `active_plugins` alone.

== Screenshots ==

1. Status: every tracked item with its three-way state, and the bulk actions "Apply from files" and "Write to files".
2. The preview before an apply: each change before and after, a dangerous change, and the confirmation it needs.
3. One item's difference between the file and the site.
4. History: past applies with Undo.
5. Track: providers, plugin options, the lock on production, drift alerts and the option finder.
6. Drift: settings changed on the live site, who changed them, the Files and This site values, and the row actions.
7. Import: WP-CFM bundles, how each item maps, and what was left out.
8. Discussion settings on production: a setting managed in git, with the notice and the Change it here anyway button.

== External services ==

The plugin contacts another server only if you turn on one of the two features below. Both are off until you set them up.

It also makes requests to your own site. One checks whether the config folder is served over HTTP, or HTTPS when your site uses it: on the screen, in Site Health, before an export, before a WP-CFM import and before the tracking rules are saved. The other loads the pages you name on the Track tab, up to 20, before and after every apply, and follows up to 3 redirects.

Drift webhook (optional): it is off until you enter an address under Settings > Config Sync > Track > Alerts. When you do, the plugin sends a JSON POST to that address for each new drift. The body holds the site URL, the environment name, and for each drifted setting its ID, label, the value in the files and on the site (secrets masked, long values cut), who changed it and when. The service you point it at has its own terms and privacy policy. The drift email goes through your site's normal mail setup.

GitHub pull requests (optional): it is off until you define a GitHub token in wp-config.php. When you use it, the plugin first reads the base branch and the existing files of the one repository you name, then sends the changed config files (secrets masked), a branch name and a pull request title and description to the GitHub API at api.github.com, using your token. The title holds the site's host name. The description lists the item IDs, their file paths and the display name of whoever changed each one. GitHub's terms (https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) and privacy statement (https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement) apply.

== Changelog ==

= 1.3.1 =
* Fix: close the last gaps found before the wordpress.org review
* Fix: correct the readme, reference and screen texts for the wordpress.org review
* Fix: check each setting's own capability before it is shown, applied or undone
* Fix: move the config folder to uploads and keep file paths inside it

= 1.3.0 =
* Fix: fail when apply is given an item that does not exist
* Fix: drop a deleted site's tables on multisite
* New: move WooCommerce tax rates between sites as files
* New: move WooCommerce shipping between sites as files

= 1.2.1 =
* Fix: exit with 1 when export leaves out a named item
* Fix: keep messages out of csv, json, yaml and count output
* Fix: write config files unfiltered when apply runs without a user
* Fix: keep backslashes when applying a menu

= 1.2.0 =
* Fix: check the nonce before the capability
* Fix: show the drift notice on its own screens only
* Fix: escape helper markup with wp_kses at output
* Fix: keep only read-only abilities
* New: open a pull request with drifted settings
* New: lint the config folder before a commit
* New: check named pages after an apply and undo on failure
* New: record what a settings screen changed and track it
* Fix: refuse an export while the config directory is public
* Fix: say change sets keep real values in the privacy text
* Fix: clean up lock options and stop probing option names
* Fix: ignore a bare wildcard in the tracking rules
* Fix: lock only settings saves on production
* Fix: track every option a prefix pattern matches
* Fix: mask more secret key names and short passwords

= 1.1.0 =
* New: wrap long code values on small screens

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.3.1 =
The default folder for the settings files moves to wp-content/uploads/axle-config-sync/. A site that already uses wp-content/axle-config keeps it. Network admins only by default on multisite.
