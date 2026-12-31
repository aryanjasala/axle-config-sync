# Reference

## The config directory

One JSON file per item, meant to be committed to git:

| File | Holds |
| --- | --- |
| `config-sync.json` | Tracking rules: providers on or off, tracked plugin options, owners, "not a secret" marks |
| `manifest.json` | Source environment, WordPress version, active theme, versions of the plugins that own tracked options |
| `options/<name>.json` | One option |
| `theme-mods/<stylesheet>.json` | Theme mods of a theme (without menu locations, sidebars and Additional CSS) |
| `widgets/<sidebar>.json` | The widgets of one sidebar, in order |
| `menus/<slug>.json` | A classic menu with its items |
| `menu-locations.json` | Theme location => menu |
| `navigation/<slug>.json` | A block navigation menu (`wp_navigation`) |
| `roles/<role>.json` | A role and its capabilities |
| `woo-shipping/<zone>.json` | A WooCommerce shipping zone: name, priority, locations and methods |
| `woo-shipping/class.<slug>.json` | A shipping class |
| `woo-shipping/_other.json` | The methods for locations no zone covers |
| `woo-tax/<class>.json` | The WooCommerce tax rates of one class, `standard` included, in order |
| `env/<environment>.json` | Values for one environment only |

The tracking rules are saved to `config-sync.json` and, as a copy, to `axle_config_sync_settings`. When the folder may be public, or cannot be written, a save stays in the copy only and says so. It then wins on this site, so the next request still uses it, until `config-sync.json` changes (a deploy, a pull). The file wins again after that. The next export writes the saved rules to the file and ends the wait. The copy keeps a hash of the file as `rules_pending` while a save waits.

Each item file:

```json
{
    "schema": 1,
    "provider": "options",
    "id": "options/page_on_front",
    "owner": "core",
    "value": { "$ref": "post", "path": "about", "type": "page" }
}
```

Where it lives:

- Default: `wp-content/uploads/axle-config-sync/` (the uploads folder of the site), with an `.htaccess` deny and an `index.php` that does nothing. Config Sync also checks whether the web server really refuses the files (see below).
- An install that already has `wp-content/axle-config` and no folder in uploads keeps using the old folder, so an update never loses files.
- Uploads is often left out of git. To keep the files in a repository, use `define( 'AXLE_CONFIG_SYNC_DIR', '/srv/repo/config' );` in wp-config.php. Choose a path outside the web root if you can.
- `axle_config_sync_directory` filters the path.
- A folder that is a symlink counts as inside the web root when its own path or the folder it points to is inside uploads, wp-content or the WordPress folder, because the web server may follow the link. So it is checked and protected like any other. A network share (`//server/share/config`) is a full path. A stream path for uploads, such as `s3://` or `vip://`, is not reported as a bad value, because nobody set it.
- The constant and the filter need a full path that starts with a slash or a drive letter. A relative path is ignored, the default folder is used and the Status tab names the value, because a relative path would point somewhere else for each request.
- When both the new folder and the old `wp-content/axle-config` exist, only the new one is read. The old one is ignored. The Status tab says so in a notice with both paths, and `wp axle-config-sync env` prints the old path on the `ignored` row (empty when there is nothing to ignore). To go on with the old folder, set `AXLE_CONFIG_SYNC_DIR` to its path.

| Folder | Single site | Multisite |
| --- | --- | --- |
| Default | `wp-content/uploads/axle-config-sync/` | Each site's own uploads folder, such as `wp-content/uploads/sites/2/axle-config-sync/` |
| `AXLE_CONFIG_SYNC_DIR` | The path you set | `<path>/sites/<blog_id>/` |
| The old `wp-content/axle-config/` | Kept when it exists and uploads has no folder yet | `wp-content/axle-config/sites/<blog_id>/` |

`axle_config_sync_site_directory` filters the `sites/<blog_id>` part. It also sets each site's folder in the pull request path in the repository, on every multisite.

nginx ignores `.htaccess`. An export (screen or WP-CLI) is refused while the probe says the directory is served. On nginx an export from the screen is also refused while the check could not confirm that the folder is blocked, so values are not written to a public URL by guesswork. In that case WP-CLI prints a warning and goes on. `axle_config_sync_refuse_when_served` turns the refusal off, for a site where the rule is already in place. Only the answers 401, 403, 404 and 410 count as blocked. A redirect, a server error or a maintenance page counts as unconfirmed. An export and a save of the tracking rules ask again every time, so a server rule that changed is noticed at once. The screen and Site Health request a probe file (`reachability-check.json`, the same type as the real files) over HTTP without sending cookies or following redirects, cache the answer for an hour for the screen and Site Health, and show the result. The check uses `https` when the site is served over it, even when WordPress built an `http` URL for the uploads folder, and `https_local_ssl_verify` decides whether the certificate is verified. The cached answer belongs to the folder in use, so a new folder, or the same site after a move, is checked afresh, and "Check again" clears it:

| Result | Screen | Site Health |
| --- | --- | --- |
| Refused | Protected | Good |
| Served | Error, with the rule for your server | Critical |
| Not confirmed, server is nginx | Warning with the rule, because nginx ignores the `.htaccess` that was written. An export from the screen is refused | Recommended |
| Not confirmed, other servers | Notice with the rule | Good, with a note |
| Directory outside the web root | Nothing to check | Good |

Add this to the `server` block of the site config, then reload nginx and use "Check again". On multisite with the default folder the rule is a regular expression that covers every site, with or without the `sites/` part:

```nginx
location ^~ /wp-content/uploads/axle-config-sync/ {
	deny all;
	return 404;
}
```

```nginx
location ~ ^/wp-content/uploads/((?:sites/)?[0-9]+/)?axle-config-sync/ {
	deny all;
	return 404;
}
```

The screen shows the rule with your real paths. The first block is for a single site, the second for multisite.

The server is read from `SERVER_SOFTWARE`. Behind a proxy that hides it, name it with the `axle_config_sync_web_server` filter.

## Value encoding

JSON already tells integers from numeric strings, and booleans and `null` from everything else. On top of that:

- `stdClass` becomes `{"$object":"stdClass","value":{...}}`. An object of any other class is refused as "unsupported value" and the item is not exported.
- A string that is not valid UTF-8 becomes `{"$binary":"<base64>"}`.
- An array that uses a tag key itself is wrapped in `{"$array":{...}}`.
- Map keys are sorted and output is pretty-printed, so git diffs stay small.

Config Sync's own files are never passed to `unserialize()` or `maybe_unserialize()`. A serialized PHP object in one of them is written to the site as a plain string. Only the WP-CFM import calls `unserialize()`, on the values of a WP-CFM bundle, with `allowed_classes` set to false. A value that holds an object is refused with a reason.

## Three-way status

After every export and apply, `axle_config_sync_state` (not autoloaded) stores two hashes per item: the file side and the site side at that moment. Comparing with the hashes now:

| State | Meaning |
| --- | --- |
| In sync | File and site hold the same value |
| Changed in files | Only the file moved since the last sync (or there was no sync yet) |
| Changed on site | Only the site moved |
| Conflict | Both moved. Apply needs force |
| Only in files | The item does not exist on the site; apply creates it |
| Only on site | No file yet; export writes one |
| Blocked | Apply cannot write it: a reference does not resolve, a secret has no value and no live value to keep, the file is broken, or a theme mod is for an inactive theme |

A value a sanitize callback changes on the way in is "applied with changes" and then counts as in sync.

## Drift watch

A setting has drifted when its site side moved after the last export or apply: the states "Changed on site" and "Conflict". A file that changed in git is not drift. The next deploy from the files would overwrite a drifted setting, which is the point of watching.

- A check runs daily by WP-Cron (`axle_config_sync_drift_check`, schedule `axle_config_sync_drift_schedule`), from **Settings > Config Sync > Drift**, with `wp axle-config-sync drift --check`, or through the filters below. It stores the drifted items and the hash of each value, so a value that changes again counts as new drift.
- A person sees, counts and is told about only the drifted items they may change (see [Who can do what](#who-can-do-what)). A check run by a person who cannot see an item keeps its stored entry, so the next daily run does not report it as new.
- New drift raises a notice on the Config Sync screens for people who can apply (dismiss it per user, until something else drifts), a Site Health test, and, when you turn them on, an email and a webhook. Each new drift is sent once. Email and webhook are off by default.
- The email and the webhook carry the item, the value in the files and on the site (secrets masked as `{"$secret":"NAME"}`, long values cut), and who changed it. The webhook gets a JSON `POST` from `wp_safe_remote_post`, so it must be a public http or https URL. The pull request feature (off until you define a GitHub token) is the only other call to another server; see External services in the readme.
- A change to a setting that is covered by the tracking rules records the user ID, the time and where it came from (admin, WP-CLI, cron, REST) in `axle_config_sync_drift_actors`. The hook leaves at once for every other option. The plugin's own apply, undo and export are never recorded. When Activity Log with Undo is active and has an entry for the option, its user and time are used instead. Changes to menus, navigation and widgets are recorded per provider; a change that happened before the item was last synced is ignored.
- **Keep site value** (Bulk actions: Keep site values) accepts the live value: it runs the normal export for the item and the state moves on. When the config directory is not writable, the screen offers the file to download or copy instead. **Put back** (a row action, or Bulk actions: Put back from files) is the normal apply: a preview, a change set and undo.
- The **expected list** holds items a site may change on purpose (an item ID, or a pattern such as `options/woocommerce_*`). Anything else, such as a path, is refused. They are never reported. Add to it from the screen (the row action **Expect this change**), `wp axle-config-sync expected add`, or the `axle_config_sync_drift_expected` filter.

```sh
wp axle-config-sync drift                      # table, exit 1 when anything drifted
wp axle-config-sync drift --format=json        # or ids, count, csv, yaml
wp axle-config-sync drift --check              # the daily job, by hand
wp axle-config-sync expected add options/blogdescription
wp axle-config-sync drift-alerts --email=on --email-to=ops@example.com --webhook=https://hooks.example.com/abc
```

A deploy script can stop before it overwrites a live change:

```sh
wp axle-config-sync drift --format=ids && git pull && wp axle-config-sync apply --all --yes
```

## Moving from WP-CFM

WP-CFM was closed on WordPress.org on January 14, 2026, at the author's request. Its bundles are JSON files in `wp-content/config` (`<bundle>.json`, or `blog<ID>-<bundle>.json` on multisite) that map option names to the raw option values as the database holds them, plus a `.label` key. The bundle list (name, label and option names) is also kept as JSON in the `wpcfm_settings` option. The **Import from WP-CFM** card on the Status tab, shown only while WP-CFM bundles exist, `wp axle-config-sync import wp-cfm` and the read-only `preview-wp-cfm-import` ability read both, with or without WP-CFM active.

What the import does:

1. Shows a preview that maps each WP-CFM item to a Config Sync item and says whether its file is new, replaced or already the same. Items that cannot be mapped are listed with the reason.
2. Writes Config Sync files. Plugin options are added to the tracking rules so status lists them.
3. Changes nothing else. The site is not touched, WP-CFM's files and settings are left alone, and you review the new files in git.

How items map:

| WP-CFM item | Config Sync item |
| --- | --- |
| An option such as `blogname` or `acme_settings` | `options/<name>` |
| `theme_mods_<stylesheet>` | `theme-mods/<stylesheet>` (menu locations, sidebars and Additional CSS are not part of it) |
| `siteurl`, `home`, salts and keys, `cron`, `active_plugins`, transients | Left out: never synced |
| `sidebars_widgets`, `widget_*`, `nav_menu_options`, `*user_roles` | Left out: Config Sync keeps widgets, menus and roles as their own items. Run `wp axle-config-sync export --all` on the live site |

Serialized values are decoded with `unserialize( ..., [ 'allowed_classes' => false ] )` after a check that finds no object, and a value that holds a PHP object is left out with a reason. A bundle that exists only in the database (never pushed to a file) takes the live value on this site. An option in two bundles is taken once. IDs in values (a page ID, for example) are turned into portable references against this site, so import on the site the bundle was made on, or check the references in the preview.

The commands side by side:

| WP-CFM | Config Sync |
| --- | --- |
| `wp config bundles` | `wp axle-config-sync status` and `wp axle-config-sync import wp-cfm --dry-run` |
| `wp config diff all` | `wp axle-config-sync diff <item>` |
| `wp config push all` | `wp axle-config-sync export --all` |
| `wp config pull all` | `wp axle-config-sync apply --all --yes` |

Your deploy script moves from `wp config pull all` to `git pull && wp axle-config-sync apply --all --yes`. Unlike a pull, an apply shows a preview, refuses dangerous changes without `--allow-dangerous`, stores a change set, and can be undone.

## Portable references

| Kind | In the file |
| --- | --- |
| Post or page | `{"$ref":"post","type":"page","path":"about/team"}` (a GUID when there is no slug) |
| Term | `{"$ref":"term","taxonomy":"category","slug":"news"}` |
| Attachment | `{"$ref":"attachment","file":"2026/10/logo.png"}` |
| Menu | `{"$ref":"menu","slug":"primary"}` |

Known ID fields: `page_on_front`, `page_for_posts`, `wp_page_for_privacy_policy`, `site_icon`, `default_category`, theme mods `custom_logo` and `header_image_data.attachment_id`, menu locations, menu item objects and parents, `widget_nav_menu` menus, media widget attachments, and navigation link and submenu `id` attributes. Add your own:

```php
add_filter( 'axle_config_sync_reference_fields', function ( array $fields ) {
	$fields['options/acme_settings'] = array( 'landing_page' => 'post', 'logo' => 'attachment', 'topics.*' => 'term:category' );
	return $fields;
} );
```

A reference that does not resolve blocks its item with a plain message, such as `Page "about/team" does not exist on this site.`

## URL placeholders

Every string holding this site's home or WordPress URL (http or https, plain or JSON-escaped slashes) is written with `{{home_url}}` or `{{site_url}}`, and expanded to the target's URL on apply. Serialized strings are left alone. Add placeholders with `axle_config_sync_url_placeholders`:

```php
add_filter( 'axle_config_sync_url_placeholders', function ( array $map ) {
	$map['{{cdn_url}}'] = 'https://cdn.example.com';
	return $map;
} );
```

## Secrets

A string is a secret when its item and key path has one of the words `key`, `secret`, `token`, `password`, `passwd`, `pass`, `pwd`, `passphrase`, `dsn`, `bearer`, `signing`, `cert`, `api`, `license`, `licence`, `private`, `auth`, `credential`, `webhook` (as whole words). Under `key`, `api`, `license`, `auth`, `webhook` and `cert` the value needs 8 characters or more and no spaces. Under `secret`, `token`, `password`, `passwd`, `pass`, `pwd`, `passphrase`, `dsn`, `bearer`, `signing`, `credential` and `private` any value counts, whatever its length or spaces, unless it is a plain flag such as `yes`, `valid` or `0`. A string also counts when it looks random (32 characters or more, no spaces, high entropy: letters and digits, or mixed case letters). A value also counts, whatever its key is called, when it has the shape of a credential: a URL with a user and password (`mysql://user:pass@host/db`), a `Bearer` token of 16 characters or more with a digit, a `Basic` header that decodes to `user:password`, a JSON web token, or a token with a well-known prefix (GitHub, GitLab, Slack, Stripe, AWS, Google). Plain words such as "Basic information" are not taken for one. It is written as `{"$secret":"ACME_API_KEY"}`.

Apply resolves `NAME` from, in order:

1. the constant `AXLE_SECRET_NAME`
2. `getenv( 'AXLE_SECRET_NAME' )`
3. the `axle_config_sync_secret` filter

When nothing sets it, the live value is kept and the screen says so. Mark false positives on the Track tab ("Not secrets", as `item` or `item#/pointer`); the marks are saved in `config-sync.json`.

Export refuses to write a file that still has a plain secret (for example one an `axle_config_sync_export_value` filter put back). `wp axle-config-sync secrets check` scans the folder for CI, including the files of providers that are switched off. No ability, REST route or CLI output shows a secret's value.

## WooCommerce shipping

Off until you turn on **WooCommerce shipping** on the Track tab. Needs WooCommerce, and the `manage_woocommerce` capability on top of the plugin's own to see, export, apply or undo.

- A zone has no slug, so its file is named after it. The name is remembered next to the zone, so renaming a zone changes its file instead of adding one. Two zones with one name get a short code from their locations.
- On a site that never had the file, a zone with the same name is the same zone.
- No ID goes into a file. A method is its type and its place among methods of that type (`flat_rate_1`, `flat_rate_2`), and a class cost is keyed by class slug (`class_cost:heavy`). Method settings options (`woocommerce_flat_rate_7_settings`) are no longer listed as options.
- Apply updates matching methods in place, so their instance IDs stay. It adds the missing ones and removes the extra ones. Values are cleaned by the method's own fields first, so `5,00` and `5.00` do not differ forever.
- `order` is the zone's priority, 1 being tried first. Zones that are only on the target stay, and the preview warns when one covers the same place as a zone in the files.
- A zone is applied whole or not at all. It is blocked when a method's plugin or a shipping class is missing, a price is refused, or part of the file is missing.
- Carrier keys and account numbers in method settings are written as `{"$secret":"NAME"}`. Global carrier settings are ordinary options: track them if you want them.
- Without WooCommerce the files are kept, shown as blocked, and nothing is deleted. A zone deleted on the site and changed in the file is a conflict.
- Undo puts the old zones back and deletes new ones. A method that the apply removed comes back with a new instance ID.

Not synced: payment gateways, products, and the rate tables of other shipping plugins.

## WooCommerce tax

Off until you turn on **WooCommerce tax** on the Track tab. Needs WooCommerce, and the `manage_woocommerce` capability on top of the plugin's own to see, export, apply or undo.

- One file per tax class. A rate holds country, state, postcodes, cities, rate, name, priority, compound and whether it applies to shipping. No rate ID goes into a file.
- Rates are matched by country, state, name and priority, with the same postcodes and cities first. A match is updated in place, so its ID stays. The others are added or removed.
- A class that the site lacks is created before its rates. A class name already used by a different slug blocks the item. Classes are not renamed or deleted by an apply, except that Undo removes a class the apply created.
- A class is applied whole or not at all. A rate that is not a plain number (`18,5`), is above 999, has a country that is not two letters or has no name blocks it.
- A class with more than 2,000 rates is listed as too large to sync (`axle_config_sync_woo_tax_limit`).
- Without WooCommerce the files are kept, shown as blocked, and nothing is deleted.
- Undo puts the old rates back. A rate that the apply removed comes back with a new ID.

Tax settings such as "prices include tax" are ordinary options: track them if you want them.

## Lint the config folder

`wp axle-config-sync lint` reads the files in the config folder (or `--dir=<folder>`, such as a git checkout) and fails with exit code 1 when one of them holds:

- `secret`: a value that looks like a secret (the same detection as the export, applied to the file as it will be committed).
- `home_url`: a hard-coded address of this site or of one machine (`localhost`, `127.0.0.1`, a `.local` or `.test` host), where a `{{home_url}}` placeholder belongs.
- `role_caps`: a role other than `administrator` holding a capability that hands over the site, such as `manage_options`, `install_plugins` or `promote_users`.
- `woo_class`: a shipping zone with a cost for a shipping class that has no file.

`--rules=secret,home_url` picks the checks, `--format=json` is for scripts. `wp axle-config-sync lint --hook` prints a git pre-commit hook that runs the lint. Without WordPress, for CI: `php bin/lint.php <folder>` with the same options and the same exit codes (2 on a usage error). That script is in the [GitHub repository](https://github.com/aryanjasala/axle-config-sync/blob/main/bin/lint.php) only; the package from WordPress.org does not include it.

## Drift as a pull request

On a site where git owns the files, "Keep site value" should not write a file on the server. With a GitHub token set, the Drift tab offers **Open a pull request with the site values** (bulk action) and `wp axle-config-sync drift-pr [<item>...]` does the same. Config Sync makes a branch from the base branch, commits the changed files (secrets masked, the same text as an export) and opens a pull request that lists each item and who changed it. The title holds the site's host name. Before it writes, it reads the base branch and the existing files. Nothing is written on the server. On multisite each site writes to its own subfolder of the repository path (`sites/<blog_id>/` under `AXLE_CONFIG_SYNC_GITHUB_PATH`). Merge the pull request, then deploy.

Set these in `wp-config.php` or the environment. The token is never read from the database and never stored:

| Constant | Meaning |
| --- | --- |
| `AXLE_CONFIG_SYNC_GITHUB_TOKEN` | A fine-grained token with Contents and Pull requests write access to the one repository. Without it nothing is offered. |
| `AXLE_CONFIG_SYNC_GITHUB_REPO` | `owner/name` |
| `AXLE_CONFIG_SYNC_GITHUB_BASE` | Base branch, default `main` |
| `AXLE_CONFIG_SYNC_GITHUB_PATH` | Folder of the config files in the repository, default `axle-config`. On multisite each site uses its own `sites/<blog_id>/` subfolder of it |

A file the repository already holds with the same contents is left out. The only server called is the GitHub API (`api.github.com`, or the address from `axle_config_sync_github_api_url` for GitHub Enterprise).

## Environments

The environment is `AXLE_CONFIG_SYNC_ENV` when defined, else Axle's shared environment check (`wp_get_environment_type()`, filtered by `axle_environment_type`, which Staging Guard answers on copies), filtered by `axle_config_sync_environment`. `env/<environment>.json` sets values for that environment:

```json
{
    "schema": 1,
    "values": {
        "options/admin_email": { "": "ops@example.com" },
        "options/acme_settings": { "/mode": "live" }
    }
}
```

Keys are item IDs, then JSON pointers (`""` for the whole value). Export keeps the shared file's value at those pointers, so one environment's values never land in the shared file.

## Dangerous changes

These need "I have read this" on the screen, `--allow-dangerous` on the CLI, or `allow_dangerous: true` for the REST route:

- `users_can_register`, `default_role`, `admin_email`, `permalink_structure`
- `blog_public` going from 1 to 0 on production
- a role gaining `manage_options`, `promote_users`, `edit_users`, `unfiltered_html`, `activate_plugins` or `install_plugins`, or a role being removed
- any change to a WooCommerce shipping zone, or to the methods for locations no zone covers
- any change to WooCommerce tax rates

## Apply and undo

Apply order: roles, options, theme mods, menus, navigation, widgets, WooCommerce shipping with classes before zones, WooCommerce tax (`axle_config_sync_apply_order`), so menu references resolve before widgets point at them. Values are written through `update_option`, `set_theme_mod`, `wp_update_nav_menu_item`, `wp_insert_post` and `WP_Roles`, so sanitize callbacks and plugin hooks run.

Each apply stores a change set (table `{prefix}axle_config_sync_changesets`) with every item's value before and after. If a write throws, the items already written are restored and the change set is marked rolled back. When an item cannot be restored either, the error names it and the change set that keeps its earlier value, instead of passing over it. An undo that fails halfway puts back what it already wrote, so the site is not left half undone. Undo is refused with 409 and the names of the items when a kind of setting in the change set is switched off on the Track tab, so nothing is skipped silently: turn it on, then undo. The check that the person may change each item comes first and answers 403. Undo restores the before values only when nothing changed since; otherwise it lists the items and "Undo anyway" (`--force`) overwrites them. Undo is a change set too. Change sets are kept 30 days or 50 sets.

The screen applies up to 200 items in one request (`axle_config_sync_apply_batch_size`); above that it sends chunks to the REST route, continuing one change set.

With Axle Read-Only Mode freezing the site, apply and undo are refused on the screen, the CLI, and the REST route.

## Record what a settings screen changed

On the Track tab, **Start recording**, save the settings of a plugin, then **Stop recording**. Config Sync lists the options that changed, grouped into `prefix_*` patterns with the plugin that owns them. Pick the ones to track and press **Track selected**; the patterns are added to the tracking rules like any other.

- Only option names and counts are kept, in a transient per person (30 minutes by default), so a recording survives the redirect after a save and goes away by itself. No values are stored.
- Transients, caches, counters, timestamps and the never-sync list are left out, and so are options already tracked.
- A pattern too short to be safe is not offered (the same rule as a bare `*` in the rules file). The review shows how many values would be masked as secrets, never the values.
- Only the person who started a recording sees it, and the person needs the `axle_config_sync_capability` capability.

## Check pages after an apply

On the Track tab, **Check pages after an apply** names the pages that must keep working, such as `/` and `/checkout/` (paths on this site, up to 20). Before an apply writes anything each page is loaded once; afterwards each is loaded again.

- A page that worked before and now returns a server or client error, a critical error screen or no answer is a failure. The change set is undone by itself, and History says which page broke and which change set undid it.
- A page that was already broken before the apply is left out, so a broken page cannot make every apply undo itself.
- A page that only times out is reported as slow and never undoes anything: a cache warming up looks the same.
- The requests go to the pages you name on this site (a full URL on another host is dropped) and follow up to 3 redirects, one page at a time, inside a time budget. Untick **Undo the change set when a page breaks** to only report.
- The same result comes back from `wp axle-config-sync apply` (exit code 3 when it undid the change set) and from the REST apply route as `check`. Another plugin, such as Axle Smoke Test, adds its own verdict with the `axle_config_sync_check_result` filter.

## Managed in git, locked on production

On production, a setting that is tracked and has a file in the config directory is managed in git. A save through a core settings screen (`options.php`, Permalinks, Privacy), the Customizer or `/wp/v2/settings` is refused (through `pre_update_option` and a REST check), and the screen says so. A plugin or theme that writes a managed option on its own (a setup wizard, a "set as homepage" action, a theme switch) is not refused: the write goes through, fires `axle_config_sync_lock_passed`, and shows up as drift. The `axle_config_sync_lock_context` filter widens or narrows that:

- On Settings > General, Writing, Reading, Discussion, Media, Permalinks and Privacy each managed field gets a "Managed in git" badge, and one notice lists them, each with **Change it here anyway**. In the Customizer a managed control gets a warning. A refused save shows "Not saved" with the same button on the next screen. The script behind the button loads on those screens, in the Customizer and the block editor, and on another admin screen only when a script from a plugin or theme there uses the REST API (the command palette in core does not count). The block editor shows the refusal as a notice with the button (the shared "ask at the wall" data in `axle_wall`).
- **Change it here anyway** needs the capability that owns the setting (`manage_options` for the core screens, filtered per option by `axle_config_sync_lock_option_capability`). It lasts 30 minutes by default (5 to 1440, set on the Track tab or with `axle_config_sync_lock_override_minutes`). Only the person who chose it can save during that time. It is written to Activity Log with Undo when that plugin is active, and it fires `axle_config_sync_lock_override_granted`.
- The setting is added to the expected drift until a deploy: it is not reported as drift, and an apply or a write to files of it ends that.
- It is never given while Axle Read-Only Mode has frozen the site (Read-Only Mode refuses the save itself, too).

The lock never blocks WP-CLI, WP-Cron, installs, this plugin's own apply and undo (screen, REST, CLI), or a deploy that defines `AXLE_CONFIG_SYNC_DEPLOYING` as true, and it only looks at requests from a signed-in person. It fails open: when the tracking rules or the config directory cannot be read, nothing is locked. Only environments listed by `axle_config_sync_lock_environments` (default `production`, as `AxleUi::environment_type()` answers it) are locked. Switch it off on the Track tab, with `define( 'AXLE_CONFIG_SYNC_LOCK', false );` or the `axle_config_sync_lock_enabled` filter.

Options only: theme mods, widgets, menus, navigation and roles are not locked, and network options are not covered.

## Hooks

### Filters

| Filter | Arguments | Default |
| --- | --- | --- |
| `axle_config_sync_capability` | `string $capability` | `manage_options`; `manage_network_options` on multisite |
| `axle_config_sync_item_capabilities` | `string[] $caps, string $id` | what the kind of item needs, such as `edit_theme_options`. All of them are needed, on top of `axle_config_sync_capability`. An empty list is ignored. A provider you add yourself only needs the plugin's own capability unless this filter says more |
| `axle_config_sync_lock_enabled` | `bool $enabled` | true, unless switched off on the Track tab or by `AXLE_CONFIG_SYNC_LOCK` |
| `axle_config_sync_lock_environments` | `string[] $environments` | `production` |
| `axle_config_sync_lock_managed` | `bool $managed, string $option` | true when the option is tracked and has a file |
| `axle_config_sync_lock_option_capability` | `string $capability, string $option` | `manage_options` |
| `axle_config_sync_lock_override_minutes` | `int $minutes` | 30 (5 to 1440) |
| `axle_config_sync_github_api_url` | `string $url` | `https://api.github.com` |
| `axle_config_sync_github_timeout` | `int $seconds` | 20 (5 to 60) |
| `axle_config_sync_pull_request_branch` | `string $branch, string[] $items` | `axle-config-sync/drift-<date>-<random>` |
| `axle_config_sync_pull_request_title` | `string $title, string[] $items` | |
| `axle_config_sync_pull_request_body` | `string $body, string[] $items` | item IDs, files and who changed them, no values |
| `axle_config_sync_lint_capabilities` | `string[] $caps` | the capabilities flagged on a role that is not trusted |
| `axle_config_sync_lint_trusted_roles` | `string[] $roles` | `administrator` |
| `axle_config_sync_lock_context` | `bool $is_save, string $option` | true on the core settings screens, a REST settings save and a Customizer save |
| `axle_config_sync_pattern_limit` | `int $limit` | 5000 (500 to 50000): options one `prefix_*` pattern may track |
| `axle_config_sync_record_minutes` | `int $minutes` | 30 (1 to 240): how long a recording runs |
| `axle_config_sync_record_limit` | `int $limit` | 300 (10 to 2000): different options one recording keeps |
| `axle_config_sync_record_ignore` | `bool $ignore, string $option` | true for transients, counters, timestamps and never-sync options |
| `axle_config_sync_record_patterns` | `array $patterns, string[] $names` | the suggested patterns |
| `axle_config_sync_check_enabled` | `bool $enabled` | off until pages are named on the Track tab |
| `axle_config_sync_check_auto_undo` | `bool $auto_undo` | true: a failed check undoes the change set |
| `axle_config_sync_check_urls` | `string[] $urls` | the saved pages, as paths on this site |
| `axle_config_sync_check_timeout` | `int $seconds` | 8 (1 to 30): one page, before it counts as slow |
| `axle_config_sync_check_budget` | `int $seconds` | 30 (5 to 120): all pages in one round |
| `axle_config_sync_check_request_args` | `array $args, string $path` | arguments of the loopback request |
| `axle_config_sync_check_result` | `array $check, array $baseline, int $changeset` | the result; add a failure of your own |
| `axle_config_sync_allow_wildcard` | `bool $allowed` | false, or true when `AXLE_CONFIG_SYNC_ALLOW_WILDCARD` is true: a bare `*` or a pattern with fewer than 3 fixed characters is ignored otherwise |
| `axle_config_sync_refuse_when_served` | `bool $refuse` | true: an export is refused while the web server hands out the config directory. Also true: an export from the screen is refused while the check could not confirm a block on nginx (WP-CLI warns instead) |
| `axle_config_sync_directory` | `string $path` | `wp-content/uploads/axle-config-sync`, the old `wp-content/axle-config` where it is already in use, or `AXLE_CONFIG_SYNC_DIR` |
| `axle_config_sync_site_directory` | `string $folder, int $blog_id` | `sites/<blog_id>`, for the constant, the old folder, and the pull request path in the repository (always on multisite) |
| `axle_config_sync_probe_url` | `string $url` | URL of the probe file |
| `axle_config_sync_web_server` | `string $server` | nginx, apache, litespeed, iis or unknown, from `SERVER_SOFTWARE` |
| `axle_config_sync_environment` | `string $name, string $source` | `AXLE_CONFIG_SYNC_ENV` or `wp_get_environment_type()` |
| `axle_config_sync_providers` | `array $providers` | name => `Provider` |
| `axle_config_sync_tracked_options` | `string[] $patterns` | from `config-sync.json` |
| `axle_config_sync_ignored_options` | `string[] $patterns` | transients, caches, counters, timestamps |
| `axle_config_sync_never_sync` | `string[] $patterns` | URLs, versions, cron, salts, keys; salts stay blocked |
| `axle_config_sync_secret_key_patterns` | `string[] $words` | key, secret, token, ... |
| `axle_config_sync_strong_secret_key_patterns` | `string[] $words` | secret, token, password, pass, pwd, dsn, ...: any non-flag value under these is masked |
| `axle_config_sync_is_secret` | `bool $secret, string $id, string $pointer, mixed $value` | |
| `axle_config_sync_secret` | `string\|null $value, string $name` | constant, then environment |
| `axle_config_sync_reference_fields` | `array $fields` | item => path => type |
| `axle_config_sync_resolve_reference` | `int\|null $id, array $ref` | |
| `axle_config_sync_url_placeholders` | `array $map` | `{{home_url}}`, `{{site_url}}` |
| `axle_config_sync_dangerous_items` | `string[] $items` | see above |
| `axle_config_sync_dangerous_capabilities` | `string[] $caps` | see above |
| `axle_config_sync_is_dangerous` | `bool $dangerous, string $id, mixed $before, mixed $after` | |
| `axle_config_sync_export_value` | `mixed $value, string $id, mixed $live` | portable value |
| `axle_config_sync_apply_value` | `mixed $value, string $id, mixed $live` | resolved value |
| `axle_config_sync_apply_order` | `string[] $providers` | roles, options, theme-mods, menus, navigation, widgets, woo-shipping, woo-tax |
| `axle_config_sync_woo_capability` | `string $capability` | manage_woocommerce |
| `axle_config_sync_woo_tax_limit` | `int $limit` | 2000; kept between 1 and 20000 |
| `axle_config_sync_woo_shipping_method_settings` | `array $settings, string $type, int $zone_id, string $direction` | the settings; `$direction` is `read` or `write`, so an extension can swap its own IDs |
| `axle_config_sync_apply_batch_size` | `int $size` | 200 (1 to 1000) |
| `axle_config_sync_retention_days` | `int $days` | 30 (1 to 3650) |
| `axle_config_sync_retention_count` | `int $count` | 50 (1 to 10000) |
| `axle_config_sync_file_json_flags` | `int $flags` | pretty, unescaped slashes and Unicode |
| `axle_config_sync_messages` | `array $messages` | every user-facing message |
| `axle_config_sync_drift_schedule` | `string $recurrence` | `daily` |
| `axle_config_sync_drift_states` | `string[] $states` | `changed_on_site`, `conflict` |
| `axle_config_sync_drift_expected` | `string[] $items` | the saved expected list |
| `axle_config_sync_drift_items` | `array $items` | the drifted items, before a check stores or shows them |
| `axle_config_sync_drift_actor` | `array\|null $who, string $id` | the recorded user, or Activity Log with Undo's |
| `axle_config_sync_drift_actor_limit` | `int $limit` | 300 (10 to 5000) |
| `axle_config_sync_drift_value_length` | `int $length` | 200 (20 to 5000) |
| `axle_config_sync_drift_email` | `array $mail, array $new` | `to`, `subject`, `message` |
| `axle_config_sync_drift_webhook_payload` | `array $payload, array $new` | event, site, environment, items |
| `axle_config_sync_drift_webhook_timeout` | `int $seconds` | 3 (1 to 3) |
| `axle_config_sync_drift_notice` | `bool $show` | true on the Config Sync screens while there is drift and the notice is not dismissed |
| `axle_config_sync_wpcfm_directory` | `string $path` | WP-CFM's folder, or `wp-content/config` |
| `axle_config_sync_wpcfm_map` | `array $map, string $key` | `id` and `reason` for a WP-CFM key |
| `axle_config_sync_wpcfm_max_items` | `int $max` | 2000 (1 to 20000) |
| `axle_config_sync_wpcfm_max_file_size` | `int $bytes` | 5 MB (1 KB to 50 MB) |

Example: on multisite only network admins have access by default (`manage_network_options`). Give it to site admins. Roles stay with network admins, because WordPress lets only them edit users on a network:

```php
add_filter( 'axle_config_sync_capability', fn () => 'manage_options' );
```

### Actions

| Action | Arguments |
| --- | --- |
| `axle_config_sync_exported` | `array $items, string $directory` |
| `axle_config_sync_lock_refused` | `string $option, int $user_id` |
| `axle_config_sync_lock_passed` | `string $option, int $user_id` |
| `axle_config_sync_record_started` | `int $user_id` |
| `axle_config_sync_record_stopped` | `string[] $options, int $user_id` |
| `axle_config_sync_record_tracked` | `string[] $patterns, int $user_id` |
| `axle_config_sync_checked` | `array $check, int $changeset` |
| `axle_config_sync_auto_undone` | `int $undo_id, int $changeset, string[] $pages` |
| `axle_config_sync_lock_override_granted` | `string $option, int $until, int $user_id` |
| `axle_config_sync_apply_started` | `int $changeset_id, string[] $items` |
| `axle_config_sync_item_applied` | `string $id, mixed $before, mixed $after` |
| `axle_config_sync_item_skipped` | `string $id, string $reason` |
| `axle_config_sync_apply_finished` | `int $changeset_id` |
| `axle_config_sync_apply_failed` | `int $changeset_id, WP_Error $error` |
| `axle_config_sync_rolled_back` | `int $changeset_id` |
| `axle_config_sync_undone` | `int $new_changeset_id, int $undone_changeset_id` |
| `axle_config_sync_conflict_detected` | `string[] $items` |
| `axle_config_sync_secret_unresolved` | `string $id, string $name` |
| `axle_config_sync_drift_check_started` | `string $via` |
| `axle_config_sync_drift_checked` | `array $items, array $new, string $via` |
| `axle_config_sync_drift_detected` | `array $new, array $items` |
| `axle_config_sync_drift_notified` | `string $channel, array $new` |
| `axle_config_sync_drift_kept` | `string[] $items` |
| `axle_config_sync_pull_request_opened` | `array $result, string[] $items` |
| `axle_config_sync_drift_expected_changed` | `string[] $items` |
| `axle_config_sync_wpcfm_imported` | `array $written, string[] $bundles, string[] $tracked` |

Example: tell your team's chat about new drift.

```php
add_action( 'axle_config_sync_drift_detected', function ( array $new ) {
	my_chat_post( 'Settings changed on production: ' . implode( ', ', array_keys( $new ) ) );
} );
```

Example: group an apply in your own log.

```php
add_action( 'axle_config_sync_apply_started', function ( $changeset, $items ) {
	my_log_start_group( 'config-sync-' . $changeset, $items );
}, 10, 2 );
```

### JavaScript (`wp.hooks`)

| Hook | Type | Arguments |
| --- | --- | --- |
| `axleConfigSync.diffRenderer` | filter | `html\|null, { item, before, after, element }`: return HTML to replace a diff |
| `axleConfigSync.confirmMessage` | filter | `message, { items }` |
| `axleConfigSync.previewWarnings` | filter | `warnings[], { item, element }` |
| `axleConfigSync.applied` | action | `{ changeset }` |
| `axleConfigSync.undone` | action | `{ changeset }` |

```js
wp.hooks.addFilter( 'axleConfigSync.confirmMessage', 'my-plugin', ( message, { items } ) => `${ message }\n\nDeploy window is open?` );
```

## Providers

A provider implements `AryanX\Axle\ConfigSync\Providers\Provider`: `items()`, `exists()`, `read()`, `write()`, `references()`, `resolve()`, `gate()`, `label()`, `danger()`, `owner()`, `summary()`, plus `file()` and `id_for_file()`. Extend `Providers\Base` for one-file-per-item behaviour, and add it through `axle_config_sync_providers`.

## Who can do what

Every screen, REST route and ability needs the `axle_config_sync_capability` capability. On top of that, each kind of item needs its own capability to be listed, diffed, exported, applied or undone:

| Provider | Also needs |
| --- | --- |
| Options | `manage_options` |
| Menus, navigation, widgets, theme mods | `edit_theme_options` |
| Roles | `promote_users` and `edit_users` |
| WooCommerce shipping and tax | `manage_woocommerce` |

`axle_config_sync_item_capabilities` changes what one item needs, such as giving a role access to menus. Items the person may not see are left out of the lists and the preview, and cannot be exported or applied. A pattern, such as the ones on the expected list, needs the capability of every kind of item it can reach and of every known item it covers. Tracking rules, recording and the lock settings need the options capability. History and the `list-changesets` ability show the rows that hold such an item with only the IDs the person may see and a count (`hidden_items`, shown as "and N items you cannot see"). No Undo button is shown for those rows. Undo of a change set that holds such an item is refused with 403 before anything is written. WP-CLI (with or without `--user`) and cron are not limited. On multisite WordPress lets only network admins edit users, so roles stay with them even when the filter gives the plugin to site admins.

## Abilities (WordPress 6.9+)

| Ability | Annotations | Input |
| --- | --- | --- |
| `axle-config-sync/get-status` | readonly | `provider`, `state` |
| `axle-config-sync/get-item-diff` | readonly | `item` |
| `axle-config-sync/list-changesets` | readonly | `limit` |
| `axle-config-sync/preview-apply` | readonly | `items`, `all`, `inactive_theme` |
| `axle-config-sync/get-drift` | readonly | none |
| `axle-config-sync/get-lock-status` | readonly | none |
| `axle-config-sync/preview-wp-cfm-import` | readonly | `bundles` |

Every ability is read-only: none of them can apply, undo or export. Apply and undo stay on the screen, WP-CLI and REST; export stays on the screen and WP-CLI. A client that still sends `allow_dangerous` or `force` to `preview-apply` gets a validation error, because they are no longer inputs. Permission: the `axle_config_sync_capability` capability, plus the one per item in [Who can do what](#who-can-do-what). No ability can choose "Change it here anyway": that is a person's decision on a settings screen.

## REST

`axle-config-sync/v1`: `GET /status`, `GET /drift`, `GET /lock` (only the options the person may see are named, and `hidden` counts the rest), `POST /lock/override` (`option`; needs the capability that owns the setting, not the Config Sync capability), `POST /apply` (`items`, `allow_dangerous`, `force`, `inactive_theme`, `changeset`), `POST /undo/<id>` (`force`). Same capability, plus the one per item in [Who can do what](#who-can-do-what).

## WP-CLI

| Command | What it does |
| --- | --- |
| `wp axle-config-sync status [--provider=] [--state=] [--format=]` | Every item and its state, plus warnings about too-broad or capped tracking patterns. Exit 1 when anything differs, except items that exist only on the site, and 2 on conflicts |
| `wp axle-config-sync diff <item>` | File and site values, line by line |
| `wp axle-config-sync export [<item>...] [--all] [--dir=]` | Write files. Warns when nothing was written because every provider is off |
| `wp axle-config-sync apply [<item>...] [--all] [--dry-run] [--allow-dangerous] [--force] [--inactive-theme] [--yes]` | Apply with a change set |
| `wp axle-config-sync undo <changeset> [--force]` | Undo. Items that changed since the apply need `--force` |
| `wp axle-config-sync record start\|stop\|status\|track\|clear [--user=] [--format=]` | Record the options a settings screen changes, then track the patterns found. `track [<pattern>...]` adds the suggestions or the patterns you name |
| `wp axle-config-sync changesets [--format=]` | Past applies |
| `wp axle-config-sync track <option-or-pattern> [--owner=]` / `untrack` | Tracking rules. A name that has characters an option name cannot have is refused, with the cleaned form in the message |
| `wp axle-config-sync secrets check [--dir=]` | Exit 1 when a file holds a secret |
| `wp axle-config-sync secrets mark <item[#/pointer]>` | Mark a value as not a secret ("Not secrets" on the Track tab) |
| `wp axle-config-sync lint [--dir=] [--rules=] [--format=] [--hook]` | Exit 1 when a file holds a secret, a hard-coded address or a risky role. `--hook` prints a pre-commit hook |
| `wp axle-config-sync providers [<provider> on\|off] [--format=]` | Show the providers, or turn one on or off (the checkboxes on the Track tab) |
| `wp axle-config-sync env` | The environment and where it came from |
| `wp axle-config-sync drift [--check] [--format=]` | Settings changed on the site after their files were written. Exit 1 when any. `--check` runs the full check and sends alerts |
| `wp axle-config-sync drift-pr [<item>...]` | Open a GitHub pull request with the live values of drifted items instead of writing files |
| `wp axle-config-sync expected list\|add\|remove [<item>...]` | The expected list |
| `wp axle-config-sync lock [status\|end] [--format=]` | The managed settings and open overrides, or end every open override. WP-CLI itself is never locked |
| `wp axle-config-sync drift-alerts [--email=on\|off] [--email-to=] [--webhook=]` | Show or set the email and webhook |
| `wp axle-config-sync import wp-cfm [--bundle=] [--dry-run] [--format=]` | Import WP-CFM bundles as Config Sync files |

## Site Health

- Critical: the config directory is served over HTTP.
- Critical: a file holds a secret in plain text.
- Recommended: items conflict.
- Recommended: settings drifted from the files (from the last check).
- Recommended: settings have files in git on production, but the lock is off.
- Recommended: the directory could not be checked (or the answer was not a clear refusal) and the server is nginx.

## Data and privacy

- `axle_config_sync_settings` (autoloaded, small): a copy of the tracking rules, and while a save waits to reach `config-sync.json`, a hash of the file as `rules_pending`.
- `axle_config_sync_state` (not autoloaded): hashes per item, last export and apply.
- `axle_config_sync_drift` (autoloaded, small: an ID and a hash per drifted item): the drifted items of the last check, when it ran, and the last email or webhook error. It is read on admin pages for the notice, so it is autoloaded.
- `axle_config_sync_drift_actors` (not autoloaded): who changed a tracked setting last, and when. A user ID and a time per item, 300 at most. Records of items that no longer drift are removed after the retention period.
- `axle_config_sync_settings` also holds the expected list and the alert settings under `drift`.
- User meta `axle_config_sync_drift_seen` and `axle_config_sync_steps_dismissed`: what a user dismissed.
- `axle_config_sync_lock_settings` (not autoloaded): the lock switch and how many minutes "Change it here anyway" lasts.
- `axle_config_sync_lock_overrides` (not autoloaded): per option, when the window ends, who chose it and when. `axle_config_sync_lock_released` (not autoloaded): the items changed here anyway, kept out of drift until a deploy. Both hold a user ID.
- `axle_config_sync_check` and `axle_config_sync_check_last` (not autoloaded): the pages to check after an apply, and the last result. `axle_config_sync_woo_zones` (not autoloaded): the file key of each WooCommerce shipping zone, next to its zone ID.
- `axle_config_sync_db_version`, and the transient `axle_config_sync_reachable_<hash>`, one per folder, which holds the answer of the folder check for an hour for the screen and Site Health.
- Short-lived transients: a notice waiting for the next screen, the lock notice per user, and `axle_config_sync_rec_<user>` while a recording runs.
- Table `{prefix}axle_config_sync_changesets`: id, created_gmt, user_id, via, environment, items_count, status, undo_of, payload.
- Cron `axle_config_sync_purge` and `axle_config_sync_drift_check`, both daily.

The privacy exporter lists a user's change sets, drift records and "Change it here anyway" records; the eraser sets their user to 0 and keeps the history. If you turn on the drift email or webhook, the changed settings (secrets masked) go to the address or server you set. Uninstall removes every option listed above, the user meta, the table, the cron events and the transients, on every site. It never deletes the config directory: that is your data and may be a git checkout. Delete it by hand if you do not need it.

## Not supported

- Network options (`wp_sitemeta`) on multisite, and WP-CFM network bundles.
- The lock for theme mods, widgets, menus, navigation and roles (options only for now).
- The active plugins list.
- Content, templates, template parts and global styles (Block Theme Ops).
- Settings in custom tables (form plugins, table rate shipping), which third-party providers can add.
- Menus with thousands of items are written in one request, not in batches.
