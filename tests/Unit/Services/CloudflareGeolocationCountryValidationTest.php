<?php

declare(strict_types=1);

namespace WpSlimstat\Tests\Unit\Services;

use Brain\Monkey\Functions;
use SlimStat\Services\Geolocation\Provider\CloudflareGeolocationProvider;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

/**
 * Security tests for CloudflareGeolocationProvider::locate() CF-IPCountry validation.
 */
class CloudflareGeolocationCountryValidationTest extends WpSlimstatTestCase
{
    /** @var array<string, mixed> */
    private array $savedServer = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;

        Functions\stubs([
            'sanitize_text_field' => static function ($str): string {
                $str = strip_tags((string) $str);
                $str = trim($str);
                return (string) preg_replace('/[\r\n\t ]+/', ' ', $str);
            },
            'wp_unslash' => static fn($v) => is_string($v) ? stripslashes($v) : $v,
        ]);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        parent::tearDown();
    }

    private function countryCodeFor(string $cfIpCountry): ?string
    {
        $_SERVER = [
            'REMOTE_ADDR'       => '173.245.48.1',
            'HTTP_CF_RAY'       => '8aabbccddeeff001-SJC',
            'HTTP_CF_IPCOUNTRY' => $cfIpCountry,
        ];
        $provider = new CloudflareGeolocationProvider(['precision' => 'country']);
        $result   = $provider->locate('203.0.113.5');

        return is_array($result) ? ($result['country_code'] ?? null) : null;
    }

    /**
     * @dataProvider countryHeaderProvider
     */
    public function testCfIpCountryValidation(string $input, ?string $expected, string $message): void
    {
        $this->assertSame($expected, $this->countryCodeFor($input), $message);
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: string}>
     */
    public static function countryHeaderProvider(): array
    {
        return [
            'double-quote breakout'  => ['"onload=alert(1)', null, 'double-quote breakout payload is rejected'],
            'single-quote breakout'  => ["' onerror=alert(1)", null, 'single-quote breakout payload is rejected'],
            'tag breakout'           => ['"><svg/onload=alert(1)>', null, 'tag breakout payload is rejected'],
            'script payload'         => ['<script>x</script>', null, 'script payload is rejected'],
            'three-letter code'      => ['USA', null, 'three-letter code is rejected'],
            'one-letter code'        => ['U', null, 'one-letter code is rejected'],
            'quote-bearing 3-char'   => ["a8'", null, 'quote-bearing 3-char value is rejected'],
            'whitespace inside code' => ['U S', null, 'value with whitespace is rejected'],
            'unknown XX'             => ['XX', null, 'unknown XX is dropped'],
            'empty value'            => ['', null, 'empty value is rejected'],
            'valid US'               => ['US', 'US', 'US is accepted'],
            'lowercase gb'           => ['gb', 'GB', 'lowercase gb normalizes to GB'],
            'padded de'              => [' de ', 'DE', 'whitespace-padded de normalizes to DE'],
            'tor T1'                 => ['T1', 'T1', 'Cloudflare Tor code T1 is preserved'],
            'anon proxy A1'          => ['A1', 'A1', 'Cloudflare anonymous-proxy code A1 is preserved'],
            'satellite a2'           => ['a2', 'A2', 'Cloudflare satellite code A2 is preserved'],
        ];
    }

    public function testMissingCfRayReturnsNull(): void
    {
        $_SERVER  = ['HTTP_CF_IPCOUNTRY' => 'US'];
        $provider = new CloudflareGeolocationProvider(['precision' => 'country']);
        $this->assertNull($provider->locate('203.0.113.5'));
    }
}
