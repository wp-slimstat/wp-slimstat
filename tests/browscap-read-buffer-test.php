<?php
/** Exercise the real detector and disk cache; count repeated reads without timing assertions. */
define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor-prefixed/autoload.php';

use SlimStat\Dependencies\BrowscapPHP\Cache\BrowscapCache;
use SlimStat\Dependencies\BrowscapPHP\Helper\Quoter;
use SlimStat\Dependencies\BrowscapPHP\Parser\Helper\Pattern;
use SlimStat\Dependencies\BrowscapPHP\Parser\Helper\SubKey;
use SlimStat\Dependencies\League\Flysystem\Filesystem;
use SlimStat\Dependencies\League\Flysystem\Local\LocalFilesystemAdapter;
use SlimStat\Dependencies\MatthiasMullie\Scrapbook\Adapters\Flysystem;
use SlimStat\Dependencies\MatthiasMullie\Scrapbook\Psr16\SimpleCache;
use SlimStat\Dependencies\Psr\Log\NullLogger;
use SlimStat\Services\Browscap;

class wp_slimstat {
    public static function log($message, $level) { throw new RuntimeException($message); }
}

// Only transport is instrumented: the production service, parser and cache all run unchanged.
class BrowscapReadStream {
    public $context;
    public static $root;
    public static $reads = [];
    private $handle;
    private function path($url) { return self::$root . substr($url, strlen('browscap-read://cache')); }
    public function url_stat($url, $flags) { return @stat($this->path($url)); }
    public function stream_open($url, $mode, $options, &$opened) {
        self::$reads[$url] = (self::$reads[$url] ?? 0) + 1;
        $this->handle = @fopen($this->path($url), $mode);
        return false !== $this->handle;
    }
    public function stream_read($count) { return fread($this->handle, $count); }
    public function stream_eof() { return feof($this->handle); }
    public function stream_stat() { return fstat($this->handle); }
    public function stream_close() { fclose($this->handle); }
}

$root = sys_get_temp_dir() . '/slimstat-browscap-reads-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
BrowscapReadStream::$root = $root;
stream_wrapper_register('browscap-read', BrowscapReadStream::class);
$originalAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
$checks = 0;
function buffer_check($ok, $message) {
    ++$GLOBALS['checks'];
    if (!$ok) { throw new RuntimeException($message); }
}
try {
    file_put_contents($root . '/version.txt', '1');
    $cache = new BrowscapCache(new SimpleCache(new Flysystem(new Filesystem(new LocalFilesystemAdapter($root)))), new NullLogger());
    $cache->setItem('browscap.version', 1, false);
    $agent = 'slimstatprobe/1.0';
    $_SERVER['HTTP_USER_AGENT'] = $agent;
    $hash = Pattern::getHashForPattern($agent)[0];
    $cache->setItem('browscap.patterns.' . SubKey::getPatternCacheSubkey($hash), [
        $hash . "\t" . strlen($agent) . "\t" . (new Quoter())->pregQuote($agent),
    ]);
    $partHash = Pattern::getHashForParts($agent);
    $partKey = 'browscap.iniparts.' . SubKey::getIniPartCacheSubKey($partHash);
    $input = ['browser' => 'Default Browser', 'browser_version' => '', 'platform' => 'unknown',
              'browser_type' => 0, 'user_agent' => $agent];
    foreach ([0, 1, 2, 3] as $type) {
        $cache->setItem($partKey, [$partHash . "\t" . json_encode([
            'Browser' => 'Probe ' . $type, 'Version' => '12.5', 'Platform' => 'Linux',
            'Crawler' => $type === 1, 'isMobileDevice' => $type === 2,
            'Device_Pointing_Method' => $type === 3 ? 'touchscreen' : 'mouse',
        ])]);
        BrowscapReadStream::$reads = [];
        $result = Browscap::get_browser_from_browscap($input, 'browscap-read://cache/');
        buffer_check($result === array_merge($input, ['browser' => 'Probe ' . $type,
            'browser_version' => 12.5, 'platform' => 'linux', 'browser_type' => $type]),
            'Real detection preserves fields and reads fresh data on each invocation');
        buffer_check(count(BrowscapReadStream::$reads) === 3, 'Real version, pattern and data files were read');
        buffer_check(max(BrowscapReadStream::$reads) <= 2,
            'Cache existence and value checks must reuse each loaded file; observed ' . json_encode(BrowscapReadStream::$reads));
    }
    unlink($root . '/version.txt');
    clearstatcache();
    buffer_check(Browscap::get_browser_from_browscap($input, 'browscap-read://cache/') === $input,
        'Missing database retains the fallback without reusing old buffered data');
    echo "PASS: $checks real Browscap read-buffer assertions\n";
} finally {
    foreach (glob($root . '/*') as $file) { unlink($file); }
    rmdir($root);
    stream_wrapper_unregister('browscap-read');
    if ($originalAgent === null) { unset($_SERVER['HTTP_USER_AGENT']); }
    else { $_SERVER['HTTP_USER_AGENT'] = $originalAgent; }
}
