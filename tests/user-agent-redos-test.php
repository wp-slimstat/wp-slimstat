<?php
/**
 * Hostile user agents must not keep a PHP worker busy.
 *
 * Covers the unauthenticated slimtrack and /slimstat/v1/hit paths: the user agent
 * (and its override headers) is cut to a safe length, and the detection regexes
 * that used to backtrack are bounded. Real browsers and bots must still be named.
 */

declare(strict_types=1);

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value)
    {
        return $value;
    }
}

require dirname(__DIR__) . '/src/Utils/UADetector.php';

use SlimStat\Utils\UADetector;

$assertions = 0;

function redos_assert(bool $condition, string $msg): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// The report's proof of concept: long words followed by repeated "http:".
$poc = str_repeat(str_repeat('b', 200) . ' ', 19) . str_repeat('http:', 836) . '/';
$hostile = [
    'poc'       => $poc,
    'www chain' => 'www.' . str_repeat('abcd.', 2000),
    'at chain'  => str_repeat('abc ', 2000) . str_repeat('a@', 2000),
];

foreach ($hostile as $name => $agent) {
    $start = microtime(true);
    UADetector::get_browser($agent);
    $took = microtime(true) - $start;
    redos_assert($took < 1.0, sprintf('%s took %.2fs, the regex chain still backtracks', $name, $took));
}

// The cap is applied by the detector itself.
$result = UADetector::get_browser(str_repeat('x', 5000));
redos_assert(strlen($result['user_agent']) <= UADetector::MAX_USER_AGENT_LENGTH, 'user agent is not capped');

// Source check: every header Browscap reads goes through the cap.
$browscap = file_get_contents(dirname(__DIR__) . '/src/Services/Browscap.php');
redos_assert(substr_count($browscap, 'self::cap_user_agent(') >= 5, 'Browscap::_get_user_agent must cap the user agent and all four override headers');

// Normal traffic is still recognised.
$chrome = UADetector::get_browser('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
redos_assert('Chrome' === $chrome['browser'], 'Chrome no longer detected');
$bot = UADetector::get_browser('Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)');
redos_assert(1 === $bot['browser_type'], 'AhrefsBot no longer detected as a crawler');
$named = UADetector::get_browser('Foobot/1.2 (+http://foobot.com/bot.html)');
redos_assert('Foobot' === $named['browser'], 'Named bot no longer detected');

echo "OK: {$assertions} assertions\n";
