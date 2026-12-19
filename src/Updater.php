<?php

namespace Garnall\Updater;

use stdClass;

/**
 * Offers updates for one plugin in WP admin from a private update server.
 *
 * The server answers GET {update url}/plugin/{slug} with the latest build for
 * the site's channel, which it picks from the site key (X-Api-Key): production
 * gets stable releases, staging gets dev builds too. The key is the site's
 * random secret, defined in wp-config.php under the constant named by the
 * key_constant option. Without it the server isn't asked and no update is
 * offered.
 *
 * {slug} is the plugin's folder, which is also the zip's top folder. Updates
 * are only offered when the plugin is installed in that folder, so a
 * differently named copy can't be "updated" into a second one.
 *
 * Each plugin ships its own copy of this class under its own namespace prefix
 * (Strauss), so plugins on the same site never share or override it.
 */
class Updater
{
    /**
     * How long an answer (or a failure) is cached. The server's signed download
     * links are valid for longer than this, so a cached link still works.
     */
    public const int CACHE_TTL = 3600;

    /** Versions the server may offer: MAJOR.MINOR.PATCH[-prerelease]. */
    public const string VERSION_PATTERN = '/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/D';

    private readonly ?string $name;

    private readonly ?string $author;

    private readonly ?string $author_profile;

    private readonly string $update_url;

    private readonly string $key_constant;

    private readonly string $homepage;

    /**
     * @param  string  $slug  Update-server slug and plugin folder, e.g. my-plugin.
     * @param  string  $basename  Installed plugin file relative to the plugins dir (plugin_basename()).
     * @param  string  $version  Installed version.
     * @param  array{update_url: string, key_constant: string, name?: string, author?: string, author_profile?: string, homepage?: string}  $options
     *
     * Options (the first two are required: without them no update is offered):
     * - update_url: the update server, https only;
     * - key_constant: the wp-config.php constant holding the site key;
     * - name, author, author_profile: shown in "View details". Each defaults to
     *   the plugin's own header (Plugin Name, Author, Author URI), never to what
     *   the server sends;
     * - homepage: the plugin's homepage link in WP admin.
     */
    public function __construct(
        private readonly string $slug,
        private readonly string $basename,
        private readonly string $version,
        array $options = [],
    ) {
        $this->name = isset($options['name']) ? (string) $options['name'] : null;
        $this->author = isset($options['author']) ? (string) $options['author'] : null;
        $this->author_profile = isset($options['author_profile']) ? (string) $options['author_profile'] : null;
        $this->update_url = rtrim((string) ($options['update_url'] ?? ''), '/');
        $this->key_constant = (string) ($options['key_constant'] ?? '');
        $this->homepage = (string) ($options['homepage'] ?? '');
    }

    /**
     * Create an updater and hook it into WordPress.
     *
     * @param  array{update_url: string, key_constant: string, name?: string, author?: string, author_profile?: string, homepage?: string}  $options
     */
    public static function register(string $slug, string $basename, string $version, array $options = []): self
    {
        $updater = new static($slug, $basename, $version, $options);
        $updater->hook();

        return $updater;
    }

    public function hook(): void
    {
        add_filter('site_transient_update_plugins', [$this, 'check_for_plugin_update']);
        add_filter('plugins_api', [$this, 'plugin_api_call'], 20, 3);
        add_action('upgrader_process_complete', [$this, 'after_update'], 10, 2);
    }

    public function cache_key(): string
    {
        return 'garnall_plugin_update_'.$this->slug;
    }

    /**
     * Whether this copy should be offered updates: installed in the slug's
     * folder, a built version (an unbuilt checkout says 0.0.0), and an https
     * update server.
     */
    private function updatable(): bool
    {
        return dirname($this->basename) === $this->slug
            && $this->version !== '0.0.0'
            && $this->update_host() !== null;
    }

    /** Filter on site_transient_update_plugins. */
    public function check_for_plugin_update(mixed $transient): mixed
    {
        if (! is_object($transient)) {
            return $transient;
        }

        // Not eligible (now), or no valid answer: don't ask the server, and don't
        // keep offering an earlier entry, whose link may have expired or come
        // from an update URL no longer allowed.
        $remote = $this->updatable() ? $this->latest() : null;
        if ($remote === null) {
            if (isset($transient->response) && is_array($transient->response)) {
                unset($transient->response[$this->basename]);
            }
            if (isset($transient->no_update) && is_array($transient->no_update)) {
                unset($transient->no_update[$this->basename]);
            }

            return $transient;
        }

        $item = (object) [
            'id' => $this->basename,
            'slug' => $this->slug,
            'plugin' => $this->basename,
            'new_version' => $remote['version'],
            'url' => $this->homepage,
            'package' => $remote['download_url'],
            'requires_php' => self::version_string($remote['requires_php'] ?? ''),
            'icons' => [],
            'banners' => [],
            'banners_rtl' => [],
            'compatibility' => new stdClass,
        ];

        if (version_compare($this->version, $remote['version'], '<')) {
            if (! isset($transient->response) || ! is_array($transient->response)) {
                $transient->response = [];
            }
            $transient->response[$this->basename] = $item;
            unset($transient->no_update[$this->basename]);
        } else {
            // Listed as up to date, so WP admin offers the auto-update toggle
            if (! isset($transient->no_update) || ! is_array($transient->no_update)) {
                $transient->no_update = [];
            }
            $transient->no_update[$this->basename] = $item;
            unset($transient->response[$this->basename]);
        }

        return $transient;
    }

    /** Filter on plugins_api: the "View details" modal. */
    public function plugin_api_call(mixed $result, mixed $action, mixed $args): mixed
    {
        if ($action !== 'plugin_information' || ! is_object($args) || ($args->slug ?? '') !== $this->slug
            || ! $this->updatable()) {
            return $result;
        }

        $remote = $this->latest();
        if ($remote === null) {
            return $result;
        }

        // Name and author are this plugin's own, not the server's, so a bad or
        // tampered answer can't put its own text and links into wp-admin. Only
        // the version, link and sections come from the server, and the
        // sections go through wp_kses_post (WordPress filters them again).
        $header = $this->plugin_header();
        $res = new stdClass;
        $res->name = $this->name ?? ($header['Name'] ?: ucwords(str_replace('-', ' ', $this->slug)));
        $res->slug = $this->slug;
        $res->version = $remote['version'];
        $res->author_profile = $this->author_profile ?? $header['AuthorURI'];
        // The modal shows author as HTML and doesn't link author_profile itself
        $author = $this->author ?? $header['Author'];
        $res->author = $author !== '' && $res->author_profile !== ''
            ? '<a href="'.esc_url($res->author_profile).'">'.esc_html($author).'</a>'
            : esc_html($author);
        $res->homepage = $this->homepage;
        $res->download_link = $remote['download_url'];
        $res->trunk = $remote['download_url'];
        $res->requires_php = self::version_string($remote['requires_php'] ?? '');
        $res->last_updated = is_string($remote['last_updated'] ?? null)
            && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/D', $remote['last_updated']) ? $remote['last_updated'] : '';
        $sections = is_array($remote['sections'] ?? null) ? $remote['sections'] : [];
        $res->sections = [];
        foreach (['description', 'installation', 'changelog'] as $section) {
            if (is_string($sections[$section] ?? null) && $sections[$section] !== '') {
                $res->sections[$section] = wp_kses_post($sections[$section]);
            }
        }

        return $res;
    }

    public function after_update(mixed $upgrader, mixed $options): void
    {
        if (($options['type'] ?? '') === 'plugin') {
            delete_site_transient($this->cache_key());
        }
    }

    /**
     * GET {update url}/plugin/{slug}, cached for CACHE_TTL (failures too), for
     * that site key and update URL only.
     *
     * An answer, fresh or cached, is only used when it is for this slug and its
     * download link is an https URL on the update server's own host, so a bad
     * or tampered answer can't point WordPress at another server.
     *
     * @return array|null The package (version, download_url, …), or null.
     */
    public function latest(): ?array
    {
        $key = $this->site_key();
        if ($key === null || $this->update_host() === null) {
            return null;
        }

        // A cached answer (or failure) is only used for the same site key and
        // update URL it was fetched with: the key picks the channel, so a staging
        // database copied to production, or a changed key, must ask again. It
        // also goes through the same checks as a fresh one.
        $for = hash('sha256', $this->update_url."\n".$key);
        $cached = get_site_transient($this->cache_key());
        if (is_array($cached) && array_key_exists('package', $cached) && ($cached['for'] ?? null) === $for) {
            if ($cached['package'] === null) {
                return null;
            }
            if ($this->valid_package($cached['package'])) {
                return $cached['package'];
            }
        }

        $response = wp_remote_get($this->update_url.'/plugin/'.rawurlencode($this->slug), [
            'timeout' => 10,
            // The API never redirects; following one could send the site key elsewhere
            'redirection' => 0,
            'headers' => [
                'Accept' => 'application/json',
                // The server picks the channel (stable or dev) from this key
                'X-Api-Key' => $key,
            ],
        ]);

        $package = null;
        if (! is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            if ($this->valid_package($body)) {
                $package = $body;
            }
        }

        set_site_transient($this->cache_key(), ['package' => $package, 'for' => $for], self::CACHE_TTL);

        return $package;
    }

    /**
     * A usable answer: for this slug, with a version string and an https
     * download link on the update server's host.
     */
    private function valid_package(mixed $body): bool
    {
        if (! is_array($body)
            || ! is_string($body['slug'] ?? null) || $body['slug'] !== $this->slug
            || ! is_string($body['version'] ?? null) || preg_match(self::VERSION_PATTERN, $body['version']) !== 1
            || ! is_string($body['download_url'] ?? null)) {
            return false;
        }

        $link = parse_url($body['download_url']);
        $server = parse_url($this->update_url);

        return is_array($link) && is_array($server)
            && strtolower($link['scheme'] ?? '') === 'https'
            && strtolower($link['host'] ?? '') === $this->update_host()
            && ($link['port'] ?? 443) === ($server['port'] ?? 443)
            && ! isset($link['user'])
            && ! isset($link['pass']);
    }

    /**
     * The plugin's own Name, Author and Author URI headers ('' when unknown).
     *
     * @return array{Name: string, Author: string, AuthorURI: string}
     */
    private function plugin_header(): array
    {
        $header = ['Name' => '', 'Author' => '', 'AuthorURI' => ''];
        if (! function_exists('get_plugin_data') && defined('ABSPATH') && is_file(ABSPATH.'wp-admin/includes/plugin.php')) {
            require_once ABSPATH.'wp-admin/includes/plugin.php';
        }
        if (! function_exists('get_plugin_data') || ! defined('WP_PLUGIN_DIR')) {
            return $header;
        }

        // No markup or translation: plain header values
        $data = get_plugin_data(WP_PLUGIN_DIR.'/'.$this->basename, false, false);
        foreach ($header as $field => $value) {
            $header[$field] = is_string($data[$field] ?? null) ? $data[$field] : '';
        }

        return $header;
    }

    /** A PHP version requirement such as "8.4", or '' for anything else. */
    private static function version_string(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d+(\.\d+){0,2}$/D', $value) === 1 ? $value : '';
    }

    /** The update server's host, or null unless the update URL is https. */
    private function update_host(): ?string
    {
        $url = parse_url($this->update_url);
        if (! is_array($url) || strtolower($url['scheme'] ?? '') !== 'https' || empty($url['host'])) {
            return null;
        }

        return strtolower($url['host']);
    }

    /** The site's update key (the key constant in wp-config.php), or null when it isn't set. */
    protected function site_key(): ?string
    {
        $key = $this->key_constant !== '' && defined($this->key_constant) ? constant($this->key_constant) : null;

        if (! is_string($key)) {
            return null;
        }
        $key = trim($key);

        return $key !== '' ? $key : null;
    }
}
