<?php

namespace Garnall\Updater\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;

/**
 * Brain Monkey set up, with in-memory site transients and recorded HTTP calls.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** @var array<string, array{value: mixed, ttl: int}> */
    protected array $site_transients = [];

    /** @var list<array{url: string, args: array}> */
    protected array $http = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        Functions\stubEscapeFunctions();
        Functions\stubs([
            'is_wp_error' => fn ($v) => $v instanceof \WP_Error,
            'wp_remote_retrieve_response_code' => fn ($r) => is_array($r) ? $r['response']['code'] : '',
            'wp_remote_retrieve_body' => fn ($r) => is_array($r) ? $r['body'] : '',
            // Stands in for WordPress's HTML filter: tags are stripped, so a test can see it ran
            'wp_kses_post' => fn ($html) => strip_tags((string) $html),
        ]);
        Functions\when('get_site_transient')->alias(fn ($name) => $this->site_transients[$name]['value'] ?? false);
        Functions\when('set_site_transient')->alias(function ($name, $value, $ttl = 0) {
            $this->site_transients[$name] = ['value' => $value, 'ttl' => $ttl];

            return true;
        });
        Functions\when('delete_site_transient')->alias(function ($name) {
            unset($this->site_transients[$name]);

            return true;
        });
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Answer wp_remote_get with $responder($url, $args), recording each call. */
    protected function fakeHttp(callable $responder): void
    {
        Functions\when('wp_remote_get')->alias(function ($url, $args = []) use ($responder) {
            $this->http[] = ['url' => $url, 'args' => $args];

            return $responder($url, $args);
        });
    }

    protected static function response(int $code, $body): array
    {
        return ['response' => ['code' => $code], 'body' => is_string($body) ? $body : json_encode($body)];
    }
}
