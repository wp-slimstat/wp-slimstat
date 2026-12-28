<?php
/** Report selection, denominator and evidence safeguards. @license GPL-2.0-or-later */
namespace SlimStat\Utils {
	class NetworkMerge { public static function isMerging() { return false; } }
}
namespace SlimStat\Forms {
	class Store { public static function db() { return new \stdClass(); } }
}
namespace {
if (PHP_SAPI !== 'cli') { exit(1); }
define( 'DAY_IN_SECONDS', 86400 );
function __( $text ) { return $text; }
class wp_slimstat { public static $settings = array( 'async_load' => 'on' ); public static function pro_is_installed() { return false; } }
class wp_slimstat_admin { public static function can_view_stats() { return true; } }
function current_user_can() { return true; }
function wp_doing_ajax() { return false; }
class wp_slimstat_db { public static $filters_normalized = array(); }
class wp_slimstat_reports { public static function fs_url( ...$args ) { return implode( ' | ', $args ); } }
require __DIR__ . '/../src/Forms/Metrics.php';
require __DIR__ . '/../src/Forms/Insights.php';
require __DIR__ . '/../src/Forms/Report.php';
use SlimStat\Forms\Insights;
use SlimStat\Forms\Report;
function check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }
/** The selected window, or null when the report refuses it. */
function selection( array $utime, array $columns = array() ) {
	wp_slimstat_db::$filters_normalized = array( 'utime' => $utime, 'columns' => $columns );
	try { return Report::context(); } catch ( InvalidArgumentException $refused ) { return null; }
}
$day = 20000 * DAY_IN_SECONDS;
// `range` is the chosen length; only `end` moves when the window reaches the present.
$today = array( 'start' => $day, 'end' => $day + 5 * 3600, 'range' => DAY_IN_SECONDS - 1 );
check( $day === selection( $today )['end'], 'Today stays available while the day is still running.' );
check( null !== selection( array( 'start' => $day, 'end' => $day + 7 * DAY_IN_SECONDS - 1 ) ), 'Whole days without a stored length are accepted.' );
check( null === selection( array( 'range' => 5 * 3600 - 1, 'end' => $day + 5 * 3600 - 1 ) + $today ), 'Five hours must not be reported as the whole day.' );
check( null === selection( array( 'range' => 5 * 3600 - 1, 'end' => $day + 3600 ) + $today ), 'Five hours stay five hours when the present cuts them short.' );
check( null === selection( array( 'start' => $day, 'end' => $day + 5 * 3600 - 1 ) ), 'A partial last day without a stored length is refused.' );
check( null === selection( array( 'start' => $day + 3600 ) + $today ), 'A partial first day is refused.' );
check( null === selection( array( 'start' => $day, 'end' => $day + 367 * DAY_IN_SECONDS - 1 ) ), 'More than 366 days are refused.' );
check( 'cf7:5' === selection( $today, array( Report::FORM_FILTER => array( 'equals', 'cf7:5' ) ) )['form'], 'One selected form is accepted.' );
foreach ( array( array( 'is_empty', '' ), array( 'is_not_empty', '' ), array( 'is_not_equal_to', 'cf7:5' ), array( 'equals', 'cf7:x' ) ) as $filter ) {
	check( null === selection( $today, array( Report::FORM_FILTER => $filter ) ), 'A form filter this report cannot apply is refused, never ignored: ' . $filter[0] );
}
check( 'addon_form equals cf7:5 | slimforms' === Report::url( 'cf7:5' ), 'Form links open Form Analytics from any screen that shows the report.' );
ob_start();
Report::render();
check( '' === ob_get_clean(), 'Async mode leaves the report to its own request instead of reading it twice.' );
check( ! Insights::mobileGap( array( 'seen' => 10, 'converted' => 1 ), array( 'seen' => 10, 'converted' => 9 ) ), 'Small samples cannot trigger a recommendation.' );
check( ! Insights::mobileGap( array( 'seen' => 500, 'converted' => 50 ), array( 'seen' => 500, 'converted' => 55 ) ), 'Ordinary sampling variation is not an opportunity.' );
check( Insights::mobileGap( array( 'seen' => 500, 'converted' => 20 ), array( 'seen' => 500, 'converted' => 100 ) ), 'A substantial supported gap can prompt a check.' );
check( ! Insights::mobileGap( array( 'seen' => 500, 'converted' => 100 ), array( 'seen' => 500, 'converted' => 20 ) ), 'Do not reverse mobile and desktop.' );
check( ! Insights::mobileGap( array( 'seen' => 100, 'converted' => 101 ), array( 'seen' => 100, 'converted' => 20 ) ), 'Reject inconsistent counters.' );
check( ! Insights::mobileGap( array(), array() ), 'Missing evidence is not a zero rate.' );
echo "Form report evidence tests passed.\n";
}
