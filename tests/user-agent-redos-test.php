<?php
/** #483: bound parser work without truncating the full stored user agent. */
declare(strict_types=1);

namespace SlimStat\Utils {
    function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0) {
        return \UaRegexProbe::match($pattern, $subject, $matches, $flags, $offset);
    }
}
namespace SlimStat\Services {
    function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0) {
        return \UaRegexProbe::match($pattern, $subject, $matches, $flags, $offset);
    }
}
namespace SlimStat\Dependencies\BrowscapPHP {
    // Observe the library boundary: omitting its argument re-reads raw $_SERVER.
    class Browscap {
        public function __construct($cache, $logger) {}
        public function getBrowser(?string $agent = null): \stdClass {
            $GLOBALS['parser_agents'][] = $agent;
            return (object) ['browser' => 'Fixture browser', 'version' => '120', 'platform' => 'Win10',
                'crawler' => false, 'ismobiledevice' => false, 'istablet' => false, 'device_pointing_method' => 'mouse'];
        }
    }
}
namespace {
    use SlimStat\Services\Browscap;
    use SlimStat\Utils\UADetector;

    class UaRegexProbe {
        public static $calls = 0;
        public static function match($pattern, $subject, &$matches, $flags, $offset) {
            ++self::$calls;
            if (strlen($subject) > 512) { throw new \RuntimeException('Unbounded UA regex subject: ' . strlen($subject)); }
            return \preg_match($pattern, $subject, $matches, $flags, $offset);
        }
    }
    function sanitize_text_field($value) { return strip_tags($value); }
    function wp_unslash($value) { return stripslashes($value); }
    function apply_filters($hook, $value) { return $value; }
    class wp_slimstat {
        public static $settings = ['enable_browscap' => 'off'];
        public static $upload_dir;
        public static function log($message, $level) { throw new \RuntimeException($message); }
    }
    $assertions = 0;
    function redos_assert(bool $condition, string $message): void {
        global $assertions;
        ++$assertions;
        if (!$condition) { throw new \RuntimeException($message); }
    }
    define('ABSPATH', dirname(__DIR__) . '/');
    require dirname(__DIR__) . '/vendor/autoload.php';
    require dirname(__DIR__) . '/vendor-prefixed/autoload.php';
    require_once dirname(__DIR__) . '/src/Utils/UADetector.php';
    require_once dirname(__DIR__) . '/src/Services/Browscap.php';

    // Actual regex execution with a hard subject-bound oracle, including inputs from #483.
    foreach ([
        str_repeat(str_repeat('b', 200) . ' ', 19) . str_repeat('http:', 836) . '/',
        'www.' . str_repeat('abcd.', 2000),
        str_repeat('abc ', 2000) . str_repeat('a@', 2000),
    ] as $agent) {
        $start = hrtime(true);
        $browser = UADetector::get_browser($agent);
        redos_assert((hrtime(true) - $start) / 1e9 < 1, 'Hostile UA still keeps the detector busy');
        redos_assert($browser['user_agent'] === $agent, 'Detector truncated the stored UA');
        $browser = ['user_agent' => $agent, 'browser_type' => 0];
        $start = hrtime(true);
        $result = Browscap::apply_bot_safety_net($browser);
        redos_assert((hrtime(true) - $start) / 1e9 < 1, 'Bot safety net still takes unbounded time');
        redos_assert($result['user_agent'] === $agent, 'Safety net changed the stored UA');
    }

    $chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    redos_assert(UADetector::get_browser($chrome)['browser'] === 'Chrome', 'Chrome recognition regressed');
    redos_assert(UADetector::get_browser('Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)')['browser_type'] === 1, 'Crawler recognition regressed');
    redos_assert(UADetector::get_browser('Foobot/1.2 (+http://foobot.com/bot.html)')['browser'] === 'Foobot', 'Named bot recognition regressed');
    $_SERVER['HTTP_UA_OS'] = str_repeat('x', 5000) . 'Windows NT 10.0';
    UADetector::get_browser('UnknownBrowser/1.0');
    unset($_SERVER['HTTP_UA_OS']);
    redos_assert(UaRegexProbe::$calls > 0, 'Regex subject oracle was not exercised');

    $headers = ['HTTP_USER_AGENT', 'HTTP_X_DEVICE_USER_AGENT', 'HTTP_X_ORIGINAL_USER_AGENT', 'HTTP_X_MOBILE_UA', 'HTTP_X_OPERAMINI_PHONE_UA'];
    $root = sys_get_temp_dir() . '/slimstat-ua-bound-' . bin2hex(random_bytes(6));
    mkdir($root . '/browscap-cache-master', 0700, true);
    file_put_contents($root . '/browscap-cache-master/version.txt', '1');
    wp_slimstat::$upload_dir = $root;
    $originalServer = $_SERVER;
    try {
        foreach (['off', 'on'] as $enabled) {
            wp_slimstat::$settings['enable_browscap'] = $enabled;
            foreach ($headers as $header) {
                foreach ($headers as $key) { unset($_SERVER[$key]); }
                $agent = $chrome . ' ' . str_repeat('مرورگر🧪', 200) . $header . $enabled;
                $_SERVER['HTTP_USER_AGENT'] = 'Different base browser/1.0';
                $_SERVER[$header] = '  <b>' . $agent . '</b>  ';
                $GLOBALS['parser_agents'] = [];
                $result = Browscap::get_browser();
                redos_assert($result['user_agent'] === $agent, 'Header sanitization or full Unicode UA preservation failed: ' . $header);
                if ($enabled === 'on') {
                    redos_assert($GLOBALS['parser_agents'] === [substr($agent, 0, 512)], 'Browscap must receive the explicit bounded sanitized selected header');
                    redos_assert($result['browser'] === 'Fixture browser', 'Resolved Browscap path was not exercised');
                } else {
                    redos_assert($result === UADetector::get_browser($agent), 'Browscap fallback must retain detector metadata and full UA');
                }
            }
        }
    } finally {
        $_SERVER = $originalServer;
        unlink($root . '/browscap-cache-master/version.txt');
        rmdir($root . '/browscap-cache-master');
        rmdir($root);
    }
    echo "OK: {$assertions} UA security and lossless-field assertions\n";
}
