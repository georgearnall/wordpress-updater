<?php

namespace Garnall\Updater\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Garnall\Updater\Updater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class UpdaterTest extends TestCase
{
    private const SLUG = 'example-plugin';

    private const BASENAME = 'example-plugin/example-plugin.php';

    private const OPTIONS = ['update_url' => 'https://updates.example.test', 'key_constant' => 'EXAMPLE_UPDATE_KEY'];

    private function updater(string $version = '2.1.0', string $basename = self::BASENAME, array $options = []): Updater
    {
        return new KeyedUpdater(self::SLUG, $basename, $version, $options + self::OPTIONS);
    }

    private static function link(string $version, string $host = 'updates.example.test'): string
    {
        return "https://$host/plugin/".self::SLUG."_v$version/download?site=www.example.test&expires=1&sig=abc";
    }

    private function serverReturns(string $version, array $overrides = []): void
    {
        $this->fakeHttp(fn () => self::response(200, $overrides + [
            'name' => 'Example Plugin',
            'slug' => self::SLUG,
            'version' => $version,
            'download_url' => self::link($version),
            'requires_php' => '8.4',
            'sections' => ['description' => '', 'changelog' => 'Changes'],
        ]));
    }

    /** Put $package in $updater's cache, as if fetched with its key and update URL. */
    private function cached(Updater $updater, mixed $package): void
    {
        $this->serverReturns('0.0.1');
        $updater->latest();
        $this->site_transients[$updater->cache_key()]['value']['package'] = $package;
        $this->http = [];
    }

    private static function transient(): object
    {
        return (object) ['checked' => [self::BASENAME => '2.1.0'], 'response' => [], 'no_update' => []];
    }

    public function test_register_hooks_into_wordpress(): void
    {
        Filters\expectAdded('site_transient_update_plugins')->once();
        Filters\expectAdded('plugins_api')->once()->with(\Mockery::type('array'), 20, 3);
        Actions\expectAdded('upgrader_process_complete')->once()->with(\Mockery::type('array'), 10, 2);

        $this->assertInstanceOf(Updater::class, Updater::register(self::SLUG, self::BASENAME, '1.0.0', self::OPTIONS));
    }

    public function test_offers_a_newer_version(): void
    {
        $this->serverReturns('3.0.0');

        $result = $this->updater()->check_for_plugin_update(self::transient());

        $this->assertCount(1, $this->http);
        $this->assertSame('https://updates.example.test/plugin/example-plugin', $this->http[0]['url']);
        $this->assertSame(KeyedUpdater::KEY, $this->http[0]['args']['headers']['X-Api-Key'], 'the site key picks the channel');
        $this->assertSame(0, $this->http[0]['args']['redirection'], 'redirects are never followed');

        $item = $result->response[self::BASENAME];
        $this->assertSame(self::SLUG, $item->slug);
        $this->assertSame(self::BASENAME, $item->plugin);
        $this->assertSame('3.0.0', $item->new_version);
        $this->assertSame(self::link('3.0.0'), $item->package);
        $this->assertArrayNotHasKey(self::BASENAME, $result->no_update);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_sends_the_site_key_from_the_configured_constant(): void
    {
        define('EXAMPLE_UPDATE_KEY', "  configured-site-key\n");
        $this->serverReturns('3.0.0');

        (new Updater(self::SLUG, self::BASENAME, '2.1.0', self::OPTIONS))->check_for_plugin_update(self::transient());

        $this->assertSame('configured-site-key', $this->http[0]['args']['headers']['X-Api-Key'], 'trimmed');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_key_constant_can_be_renamed(): void
    {
        define('OTHER_UPDATE_KEY', 'other-key');
        $this->serverReturns('3.0.0');

        (new Updater(self::SLUG, self::BASENAME, '2.1.0', ['key_constant' => 'OTHER_UPDATE_KEY'] + self::OPTIONS))
            ->check_for_plugin_update(self::transient());

        $this->assertSame('other-key', $this->http[0]['args']['headers']['X-Api-Key']);
    }

    public function test_without_a_site_key_the_server_is_not_asked(): void
    {
        $this->assertFalse(defined('EXAMPLE_UPDATE_KEY'), 'no test in this process defines the key');
        $this->serverReturns('3.0.0');
        $stale = (object) ['new_version' => '3.0.0', 'package' => 'https://example.test/expired.zip'];
        $transient = (object) ['response' => [self::BASENAME => $stale], 'no_update' => []];
        // Configured, but EXAMPLE_UPDATE_KEY isn't defined
        $updater = new Updater(self::SLUG, self::BASENAME, '2.1.0', self::OPTIONS);

        $result = $updater->check_for_plugin_update($transient);
        $info = $updater->plugin_api_call(false, 'plugin_information', (object) ['slug' => self::SLUG]);

        $this->assertSame([], $this->http);
        $this->assertSame([], $result->response, 'no update is offered');
        $this->assertFalse($info);
    }

    public function test_dev_builds_are_newer_than_the_release_they_follow(): void
    {
        $this->serverReturns('3.0.0-dev.12');

        $result = $this->updater('3.0.0-dev.11')->check_for_plugin_update(self::transient());

        $this->assertSame('3.0.0-dev.12', $result->response[self::BASENAME]->new_version);
    }

    public function test_up_to_date_is_listed_as_no_update(): void
    {
        $this->serverReturns('3.0.0');

        $result = $this->updater('3.0.0')->check_for_plugin_update(self::transient());

        $this->assertSame([], $result->response);
        $this->assertSame('3.0.0', $result->no_update[self::BASENAME]->new_version);
    }

    public function test_caches_for_an_hour(): void
    {
        $this->serverReturns('3.0.0');
        $updater = $this->updater();

        $updater->check_for_plugin_update(self::transient());
        $updater->check_for_plugin_update(self::transient());

        $this->assertCount(1, $this->http);
        $this->assertSame(HOUR_IN_SECONDS, $this->site_transients[$updater->cache_key()]['ttl']);
    }

    public function test_a_cache_entry_in_the_old_format_is_refetched(): void
    {
        // The per-plugin copies cached ['package' => …, 'day' => …] under the same key
        $updater = $this->updater();
        $this->site_transients[$updater->cache_key()] = ['value' => [
            'package' => ['version' => '3.0.0', 'download_url' => self::link('3.0.0')],
            'day' => '2026-12-18',
        ], 'ttl' => 1];
        $this->serverReturns('3.1.0');

        $result = $updater->check_for_plugin_update(self::transient());

        $this->assertCount(1, $this->http);
        $this->assertSame('3.1.0', $result->response[self::BASENAME]->new_version);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_cache_entry_from_another_site_key_is_refetched(): void
    {
        // e.g. a staging database, with staging's dev build cached, copied to production
        define('EXAMPLE_UPDATE_KEY', 'staging-key');
        $this->serverReturns('3.0.0-dev.5');
        (new Updater(self::SLUG, self::BASENAME, '2.1.0', self::OPTIONS))->latest();

        $this->serverReturns('3.0.0');
        $production = (new Updater(self::SLUG, self::BASENAME, '2.1.0', ['key_constant' => 'PRODUCTION_KEY'] + self::OPTIONS));
        define('PRODUCTION_KEY', 'production-key');

        $this->assertSame('3.0.0', $production->latest()['version']);
        $this->assertCount(2, $this->http);
        $this->assertSame('production-key', $this->http[1]['args']['headers']['X-Api-Key']);
    }

    public function test_a_cached_failure_from_another_update_url_is_refetched(): void
    {
        $this->fakeHttp(fn () => self::response(500, ''));
        $this->assertNull($this->updater('2.1.0', self::BASENAME, ['update_url' => 'https://other-updates.example.test'])->latest());

        $this->serverReturns('3.0.0');

        $this->assertSame('3.0.0', $this->updater()->latest()['version']);
        $this->assertCount(2, $this->http);
    }

    public static function invalidCachedPackages(): array
    {
        return [
            'link on another host' => [['version' => '3.0.0', 'download_url' => self::link('3.0.0', 'evil.example')]],
            'http link' => [['version' => '3.0.0', 'download_url' => 'http://updates.example.test/plugin/x/download']],
            'link with credentials' => [['version' => '3.0.0', 'download_url' => 'https://u:p@updates.example.test/plugin/x/download']],
            'another slug' => [['slug' => 'other', 'version' => '3.0.0', 'download_url' => self::link('3.0.0')]],
            'not an array' => ['garbage'],
        ];
    }

    #[DataProvider('invalidCachedPackages')]
    public function test_an_invalid_cached_package_is_refetched($package): void
    {
        $updater = $this->updater();
        $this->cached($updater, $package);
        $this->serverReturns('3.1.0');

        $result = $updater->check_for_plugin_update(self::transient());

        $this->assertCount(1, $this->http);
        $this->assertSame(self::link('3.1.0'), $result->response[self::BASENAME]->package);
    }

    public function test_a_cached_package_from_another_update_url_is_refetched(): void
    {
        $this->cached($this->updater(), ['version' => '3.0.0', 'download_url' => self::link('3.0.0')]);
        $updater = $this->updater('2.1.0', self::BASENAME, ['update_url' => 'https://other-updates.example.test']);
        $this->serverReturns('3.0.0', ['download_url' => self::link('3.0.0', 'other-updates.example.test')]);

        $result = $updater->check_for_plugin_update(self::transient());

        $this->assertCount(1, $this->http);
        $this->assertSame(self::link('3.0.0', 'other-updates.example.test'), $result->response[self::BASENAME]->package);
    }

    public function test_a_cached_failure_is_not_refetched(): void
    {
        $updater = $this->updater();
        $this->cached($updater, null);
        $this->serverReturns('3.0.0');

        $this->assertNull($updater->latest());
        $this->assertSame([], $this->http);
    }

    public function test_a_failure_is_cached_and_changes_nothing(): void
    {
        $this->fakeHttp(fn () => self::response(401, ['error' => 'Unauthorized']));
        $updater = $this->updater();

        $before = self::transient();
        $result = $updater->check_for_plugin_update(clone $before);
        $updater->check_for_plugin_update(self::transient());

        $this->assertEquals($before, $result);
        $this->assertCount(1, $this->http);
    }

    public function test_a_transport_error_is_a_failure(): void
    {
        $this->fakeHttp(fn () => new \WP_Error('http_request_failed', 'timeout'));

        $this->assertNull($this->updater()->latest());
    }

    public function test_a_failed_check_drops_an_earlier_update_entry(): void
    {
        $this->fakeHttp(fn () => self::response(500, []));
        $stale = (object) ['new_version' => '3.0.0', 'package' => 'https://example.test/expired.zip'];
        $transient = (object) [
            'response' => [self::BASENAME => $stale, 'other/other.php' => $stale],
            'no_update' => [self::BASENAME => $stale],
        ];

        $result = $this->updater()->check_for_plugin_update($transient);

        $this->assertSame(['other/other.php'], array_keys($result->response));
        $this->assertSame([], $result->no_update);
    }

    public static function unusableAnswers(): array
    {
        return [
            'another slug' => [['slug' => 'other-plugin']],
            'no slug' => [['slug' => null]],
            'no version' => [['version' => '']],
            'version not x.y.z' => [['version' => '3.0']],
            'version with junk' => [['version' => '3.0.0<script>']],
            'download link on another port' => [['download_url' => 'https://updates.example.test:8443/plugin/example-plugin_v3.0.0/download']],
            'version not a string' => [['version' => ['3.0.0']]],
            'no download link' => [['download_url' => null]],
            'http download link' => [['download_url' => 'http://updates.example.test/plugin/example-plugin_v3.0.0/download']],
            'download link on another host' => [['download_url' => self::link('3.0.0', 'evil.example')]],
            'download link on a lookalike host' => [['download_url' => self::link('3.0.0', 'updates.example.test.evil.example')]],
            'download link with credentials' => [['download_url' => 'https://user:pass@updates.example.test/plugin/x/download']],
            'not a URL' => [['download_url' => 'example-plugin.zip']],
        ];
    }

    #[DataProvider('unusableAnswers')]
    public function test_an_unusable_answer_offers_no_update(array $overrides): void
    {
        $this->serverReturns('3.0.0', $overrides);

        $result = $this->updater()->check_for_plugin_update(self::transient());

        $this->assertSame([], $result->response);
        $this->assertSame([], $result->no_update);
    }

    public function test_a_non_json_answer_offers_no_update(): void
    {
        $this->fakeHttp(fn () => self::response(200, '<html>Maintenance</html>'));

        $this->assertNull($this->updater()->latest());
    }

    public function test_the_update_url_can_be_changed_and_links_must_match_its_host(): void
    {
        $this->serverReturns('3.0.0', ['download_url' => self::link('3.0.0', 'other-updates.example.test')]);

        $result = $this->updater('2.1.0', self::BASENAME, ['update_url' => 'https://other-updates.example.test/'])
            ->check_for_plugin_update(self::transient());

        $this->assertSame('https://other-updates.example.test/plugin/example-plugin', $this->http[0]['url']);
        $this->assertSame('3.0.0', $result->response[self::BASENAME]->new_version);
    }

    public function test_an_http_update_url_is_never_used(): void
    {
        $this->serverReturns('3.0.0');

        $result = $this->updater('2.1.0', self::BASENAME, ['update_url' => 'http://updates.example.test'])
            ->check_for_plugin_update(self::transient());

        $this->assertSame([], $this->http);
        $this->assertSame([], $result->response);
    }

    public function test_no_update_outside_the_slug_folder(): void
    {
        $this->serverReturns('3.0.0');

        $result = $this->updater('2.1.0', 'example-plugin-copy/example-plugin.php')->check_for_plugin_update(self::transient());

        $this->assertSame([], $result->response);
        $this->assertSame([], $this->http);
    }

    public function test_no_update_for_an_unbuilt_checkout(): void
    {
        $this->serverReturns('3.0.0');

        $this->updater('0.0.0')->check_for_plugin_update(self::transient());

        $this->assertSame([], $this->http);
    }

    public static function missingRequiredOptions(): array
    {
        return [
            'no update_url' => [['key_constant' => 'EXAMPLE_UPDATE_KEY']],
            'no key_constant' => [['update_url' => 'https://updates.example.test']],
            'neither' => [[]],
        ];
    }

    #[DataProvider('missingRequiredOptions')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_without_the_required_options_no_update_is_offered(array $options): void
    {
        define('EXAMPLE_UPDATE_KEY', 'configured-site-key');
        $this->serverReturns('3.0.0');

        $result = (new Updater(self::SLUG, self::BASENAME, '2.1.0', $options))->check_for_plugin_update(self::transient());

        $this->assertSame([], $this->http);
        $this->assertSame([], $result->response);
    }

    public function test_the_homepage_option_is_the_plugin_link(): void
    {
        $this->serverReturns('3.0.0');

        $result = $this->updater('2.1.0', self::BASENAME, ['homepage' => 'https://example.test/plugin'])->check_for_plugin_update(self::transient());

        $this->assertSame('https://example.test/plugin', $result->response[self::BASENAME]->url);
    }

    public static function ineligibleCopies(): array
    {
        return [
            'http update URL' => ['2.1.0', self::BASENAME, ['update_url' => 'http://updates.example.test']],
            'unbuilt checkout' => ['0.0.0', self::BASENAME, []],
            'outside the slug folder' => ['2.1.0', 'example-plugin-copy/example-plugin.php', []],
        ];
    }

    #[DataProvider('ineligibleCopies')]
    public function test_an_ineligible_copy_drops_earlier_entries_without_asking(string $version, string $basename, array $options): void
    {
        $this->serverReturns('3.0.0');
        $stale = (object) ['new_version' => '3.0.0', 'package' => 'https://example.test/stale.zip'];
        $transient = (object) [
            'response' => [$basename => $stale, 'other/other.php' => $stale],
            'no_update' => [$basename => $stale],
        ];

        $result = $this->updater($version, $basename, $options)->check_for_plugin_update($transient);

        $this->assertSame([], $this->http);
        $this->assertSame(['other/other.php'], array_keys($result->response));
        $this->assertSame([], $result->no_update);
    }

    public function test_a_non_object_transient_is_passed_through(): void
    {
        $this->assertFalse($this->updater()->check_for_plugin_update(false));
    }

    public function test_plugin_information_only_for_this_slug(): void
    {
        $this->serverReturns('3.0.0');
        $updater = $this->updater();

        $this->assertSame('other', $updater->plugin_api_call('other', 'plugin_information', (object) ['slug' => 'akismet']));
        $this->assertFalse($updater->plugin_api_call(false, 'query_plugins', (object) ['slug' => self::SLUG]));
        $this->assertSame([], $this->http);

        $info = $updater->plugin_api_call(false, 'plugin_information', (object) ['slug' => self::SLUG]);
        $this->assertSame(self::SLUG, $info->slug);
        $this->assertSame('Example Plugin', $info->name);
        $this->assertSame('3.0.0', $info->version);
        $this->assertSame(self::link('3.0.0'), $info->download_link);
        $this->assertSame(['changelog' => 'Changes'], $info->sections);
    }

    public function test_plugin_information_uses_the_configured_name_and_author(): void
    {
        $this->serverReturns('3.0.0', ['name' => 'Server Name', 'author' => '<a href="https://evil.example">Evil</a>', 'author_profile' => 'https://evil.example']);

        $info = $this->updater('2.1.0', self::BASENAME, ['name' => 'Configured Name', 'author' => 'Configured Author', 'author_profile' => 'https://author.example'])
            ->plugin_api_call(false, 'plugin_information', (object) ['slug' => self::SLUG]);

        $this->assertSame('Configured Name', $info->name);
        $this->assertSame('<a href="https://author.example">Configured Author</a>', $info->author, 'linked, as the modal shows it');
        $this->assertSame('https://author.example', $info->author_profile);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_plugin_information_defaults_to_the_plugin_header_never_the_server(): void
    {
        define('WP_PLUGIN_DIR', '/wp/plugins');
        Functions\expect('get_plugin_data')->once()->with('/wp/plugins/'.self::BASENAME, false, false)->andReturn([
            'Name' => 'Header Name', 'Author' => 'Header Author', 'AuthorURI' => 'https://header.example',
        ]);
        $this->serverReturns('3.0.0', ['name' => 'Server Name', 'author' => '<a href="https://evil.example">Evil</a>', 'author_profile' => 'https://evil.example']);

        $info = $this->updater()->plugin_api_call(false, 'plugin_information', (object) ['slug' => self::SLUG]);

        $this->assertSame('Header Name', $info->name);
        $this->assertSame('<a href="https://header.example">Header Author</a>', $info->author);
        $this->assertSame('https://header.example', $info->author_profile);
    }

    public function test_an_author_without_a_link_is_escaped_text(): void
    {
        $this->serverReturns('3.0.0');

        $info = $this->updater('2.1.0', self::BASENAME, ['author' => 'A & B <i>'])
            ->plugin_api_call(false, 'plugin_information', (object) ['slug' => self::SLUG]);

        $this->assertSame(htmlspecialchars('A & B <i>', ENT_QUOTES), $info->author);
    }

    public function test_plugin_information_never_shows_the_servers_name_or_author(): void
    {
        $this->serverReturns('3.0.0', ['name' => 'Server Name', 'author' => 'Server Author', 'author_profile' => 'https://evil.example']);

        $info = $this->updater()->plugin_api_call(false, 'plugin_information', (object) ['slug' => self::SLUG]);

        // No header outside WordPress, so the name comes from the slug
        $this->assertSame('Example Plugin', $info->name);
        $this->assertSame('', $info->author);
        $this->assertSame('', $info->author_profile);
    }

    public function test_plugin_information_sections_are_filtered_and_requirements_checked(): void
    {
        $this->serverReturns('3.0.0', [
            'sections' => ['description' => '<script>alert(1)</script>About', 'changelog' => ['not', 'a', 'string'], 'extra' => 'Ignored'],
            'requires_php' => '8.4<b>',
            'last_updated' => '2026-12-19 10:00:00',
        ]);

        $info = $this->updater()->plugin_api_call(false, 'plugin_information', (object) ['slug' => self::SLUG]);

        $this->assertSame(['description' => 'alert(1)About'], $info->sections, 'sections go through wp_kses_post');
        $this->assertSame('', $info->requires_php);
        $this->assertSame('2026-12-19 10:00:00', $info->last_updated);
    }

    public function test_after_a_plugin_update_the_cache_is_cleared(): void
    {
        $updater = $this->updater();
        $this->site_transients[$updater->cache_key()] = ['value' => ['package' => null], 'ttl' => 1];

        $updater->after_update(null, ['action' => 'update', 'type' => 'theme']);
        $this->assertArrayHasKey($updater->cache_key(), $this->site_transients, 'other update types leave it');

        $updater->after_update(null, ['action' => 'update', 'type' => 'plugin']);
        $this->assertArrayNotHasKey($updater->cache_key(), $this->site_transients);
    }
}

/** Updater with a site key, as if its key constant were defined. */
class KeyedUpdater extends Updater
{
    public const string KEY = 'test-site-key';

    #[\Override]
    protected function site_key(): ?string
    {
        return self::KEY;
    }
}
