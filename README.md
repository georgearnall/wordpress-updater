# wordpress-updater

Offers updates in WP admin for WordPress plugins that aren't on wordpress.org, from your own update server. Each plugin ships its own prefixed copy, so plugins on one site never clash.

## What it does

- Asks `GET {update url}/plugin/{slug}` with the site key from a `wp-config.php` constant as `X-Api-Key`. The server picks the channel from the key: stable for production, dev builds for staging. With no key, the server isn't asked and no update is offered.
- Offers the update in WP admin (`site_transient_update_plugins`) and fills "View details" (`plugins_api`).
- Caches each answer, failures included, for an hour, so the server's download links must stay valid for longer than that.
- Only offers updates to a copy installed in the slug's folder that has a built version (not `0.0.0`).
- Only uses an answer that is for this slug, with an `x.y.z[-prerelease]` version and a `download_url` that is `https` on the update server's own host and port. The update URL must be `https`, and redirects are never followed, so the site key can't be sent anywhere else.

## Use in a plugin

Each plugin ships **its own prefixed copy** of this package, made with [Strauss](https://github.com/BrianHenryIE/strauss). Two plugins on one site can carry different versions, and an unprefixed class would make whichever loads first win, for both. With a prefix each plugin uses exactly the version it was built and tested with.

### 1. Root `composer.json` (dev, never shipped)

The plugin's root `composer.json` (the one with PHPUnit) requires the updater and Strauss, and tells Strauss to write the prefixed copy into `src/`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/georgearnall/wordpress-updater" }
    ],
    "require": {
        "georgearnall/wordpress-updater": "^1.0"
    },
    "require-dev": {
        "brianhenryie/strauss": "^0.32"
    },
    "scripts": {
        "prefix-dependencies": "@php vendor/bin/strauss",
        "post-install-cmd": ["@prefix-dependencies"],
        "post-update-cmd": ["@prefix-dependencies"]
    },
    "extra": {
        "strauss": {
            "target_directory": "src/vendor-prefixed",
            "namespace_prefix": "MyPlugin\\Vendor\\",
            "classmap_prefix": "MyPlugin_Vendor_",
            "packages": ["georgearnall/wordpress-updater"],
            "update_call_sites": false,
            "delete_vendor_packages": false
        }
    }
}
```

Commit `composer.lock`, so the updater version is explicit and Renovate proposes updates. `src/composer.json` (the shipped dependencies) doesn't change.

Strauss has to run from the directory whose `composer.json` installed it. Run from `src/`, it picks up the plugin's own autoloader and fails, which is why it lives in the root project.

### 2. Prefix at build time

In the plugin's build, after the root `composer install`:

```yaml
build-command: vendor/bin/strauss
```

This writes `src/vendor-prefixed/` (ignored by git), with the updater as `MyPlugin\Vendor\Garnall\Updater\Updater`. The `scripts` above run it after every `composer install` and `composer update` too, so the prefixed copy never lags behind the locked version.

### 3. Ignore the output

Add `src/vendor-prefixed/` to `.gitignore`.

### 4. Register it

```php
if ( file_exists( __DIR__ . '/vendor-prefixed/autoload.php' ) ) {
    require_once __DIR__ . '/vendor-prefixed/autoload.php';
}

if ( class_exists( \MyPlugin\Vendor\Garnall\Updater\Updater::class ) ) {
    \MyPlugin\Vendor\Garnall\Updater\Updater::register(
        'my-plugin',                    // update-server slug = plugin folder
        plugin_basename( __FILE__ ),
        MY_PLUGIN_VERSION,              // stamped by CI
        [
            'update_url'   => 'https://updates.example.com', // required, https only
            'key_constant' => 'MY_UPDATE_KEY',               // required: the wp-config.php constant
            'name'         => 'My Plugin',                   // optional, default: the plugin's Plugin Name header
            'author'       => 'Me',                          // optional, default: its Author header
            'author_profile' => 'https://example.com/me',    // optional, default: its Author URI header
            'homepage'     => 'https://example.com',         // optional
        ]
    );
}
```

## The server's API

`GET {update_url}/plugin/{slug}` with the `X-Api-Key` header, answering JSON:

```json
{
    "slug": "my-plugin",
    "version": "1.2.3",
    "download_url": "https://updates.example.com/…",
    "requires_php": "8.4",
    "sections": { "changelog": "…" }
}
```

`slug`, `version` and `download_url` are required. `slug` must match, and `version` must be `MAJOR.MINOR.PATCH` with an optional `-prerelease`. `download_url` must be `https` on the same host and port as `update_url`, with no user or password in it. Any other answer offers no update.

"View details" shows the plugin's own name, author and author link (the options above, or the plugin's header), never the server's. From the server it takes only the version, the download link, `requires_php` (if it looks like a version), `last_updated` (if it looks like a date) and the `description`, `installation` and `changelog` sections, which go through `wp_kses_post`.

## Development

```bash
composer install
vendor/bin/phpunit
```

Tests use [Brain Monkey](https://github.com/Brain-WP/BrainMonkey) for the WordPress functions, so no WordPress install is needed.

## Releasing

Tag `vX.Y.Z` on `main`. Plugins pick it up through Renovate (`^1.0`), or by running `composer update georgearnall/wordpress-updater` at the plugin repo's root, which also re-runs Strauss.
