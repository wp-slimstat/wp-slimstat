<?php
/** @license GPL-2.0-or-later */
namespace SlimStat\Ecommerce;

use SlimStat\Tracker\Acquisition;

/** Pure projection of WC CRUD objects. WooCommerce remains the source of truth. */
final class OrderData
{
	/** Order facts only; URL credentials, query strings and fragments never enter the copy. */
	public static function dimensions($order): array
	{
		$country = strtoupper((string) ($order->get_billing_country() ?: $order->get_shipping_country()));
		$entry = (string) $order->get_meta('_wc_order_attribution_session_entry');
		$path = wp_parse_url($entry, PHP_URL_PATH);
		$device = strtolower((string) $order->get_meta('_wc_order_attribution_device_type'));
		return [
			'country' => preg_match('/\A[A-Z]{2}\z/', $country) ? $country : '',
			'landing' => is_string($path) && '/' === substr($path, 0, 1) ? mb_substr($path, 0, 255) : '',
			'device' => in_array($device, ['desktop', 'mobile', 'tablet'], true) ? $device : '',
		];
	}

	/** Reuse WooCommerce's own classification; missing analytics history stays unknown. */
	private static function customerHistory($order): array
	{
		$db = $GLOBALS['wpdb'];
		$table = $GLOBALS['wpdb']->prefix . 'wc_order_stats';
		$previous = $db->suppress_errors(true);
		try {
			$row = $db->get_row($db->prepare("SELECT returning_customer, customer_id FROM {$table} WHERE order_id = %d", $order->get_id()), ARRAY_A);
			return !$db->last_error && is_array($row) && in_array((string) $row['returning_customer'], ['0', '1'], true)
				? ['returning' => (int) $row['returning_customer'], 'cohort_id' => max(0, (int) $row['customer_id'])]
				: ['returning' => null, 'cohort_id' => 0];
		} finally {
			$db->suppress_errors($previous);
		}
	}

	/** One summary plus product/coupon rows; IDs make repeated synchronization idempotent. */
	public static function rows($order): array
	{
		if ('shop_order' !== $order->get_type() || 'trash' === $order->get_status() || !$order->get_date_created()) {
			return [];
		}
		$utc = $order->get_date_created()->getTimestamp();
		$base = [
			'order_id' => $order->get_id(), 'item_id' => 0, 'kind' => 0,
			'dt' => (new \DateTimeImmutable(wp_date('Y-m-d H:i:s', $utc, wp_timezone()), new \DateTimeZone('UTC')))->getTimestamp(),
			'currency' => substr($order->get_currency(), 0, 8), 'status' => $order->get_status(),
			'customer' => $order->get_customer_id() > 0 ? 1 : 0,
			'channel' => '', 'source' => '', 'campaign' => '',
			'net' => '0', 'refund' => '0', 'discount' => '0', 'tax' => '0', 'shipping' => '0', 'quantity' => '0',
		];
		// Expired orders need no item/refund reads, including invalid legacy metadata.
		if ($base['dt'] < Integration::retentionStart()) { return []; }
		$base += self::dimensions($order);
		$base += HistoricalRate::read($order, get_woocommerce_currency());
		$base += self::customerHistory($order);
		$type = $order->get_meta('_wc_order_attribution_source_type');
		if (in_array($type, ['utm', 'organic', 'referral', 'typein'], true)) {
			$tags = [];
			foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $key) {
				$value = (string) $order->get_meta('_wc_order_attribution_' . $key);
				if (!in_array($value, ['', '(none)', '(not set)', '(direct)'], true)) {
					$tags[$key] = $value;
				}
			}
			$referrer = (string) $order->get_meta('_wc_order_attribution_referrer');
			if ('typein' === $type || isset($tags['utm_source']) || filter_var($referrer, FILTER_VALIDATE_URL)) {
				// WooCommerce synthesizes referral UTMs; classify the actual referrer when available.
				$classifierTags = 'referral' === $type && filter_var($referrer, FILTER_VALIDATE_URL) ? [] : $tags;
				$attribution = Acquisition::classify($classifierTags, $referrer, '', 0, home_url());
				$base['channel'] = 'typein' === $type ? 'direct' : $attribution['traffic_channel'];
				$base['source'] = self::text($attribution['traffic_source'] ?? '', 191);
				$base['campaign'] = self::text($tags['utm_campaign'] ?? '', 191);
			}
		}

		$refunds = [];
		$lineRefunds = [];
		$refunded = $taxRefunded = $shippingRefunded = 0;
		foreach ($order->get_refunds() as $refund) {
			// Refund line tax/shipping totals are negative; amount is positive.
			$tax = abs(Money::units((string) $refund->get_total_tax()));
			$shipping = abs(Money::units((string) $refund->get_shipping_total()));
			$amount = Money::units((string) $refund->get_amount());
			$refunds[] = ['amount' => Money::decimal($amount), 'tax' => Money::decimal($tax), 'shipping' => Money::decimal($shipping)];
			$refunded += $amount;
			$taxRefunded += $tax;
			$shippingRefunded += $shipping;
			foreach ($refund->get_items('line_item') as $line) {
				$id = (int) $line->get_meta('_refunded_item_id');
				$lineRefunds[$id]['total'] = ($lineRefunds[$id]['total'] ?? 0) + Money::units((string) $line->get_total());
				$lineRefunds[$id]['quantity'] = ($lineRefunds[$id]['quantity'] ?? 0) + Money::units((string) $line->get_quantity());
			}
		}
		$fullyRefunded = Money::units((string) $order->get_total()) > 0 && $refunded === Money::units((string) $order->get_total());
		$base['net'] = Money::decimal(Money::net((string) $order->get_total(), (string) $order->get_total_tax(), (string) $order->get_shipping_total(), $refunds));
		$base['refund'] = Money::decimal($refunded);
		$base['discount'] = (string) $order->get_discount_total();
		$base['tax'] = Money::decimal($fullyRefunded ? 0 : Money::units((string) $order->get_total_tax()) - $taxRefunded);
		$base['shipping'] = Money::decimal($fullyRefunded ? 0 : Money::units((string) $order->get_shipping_total()) - $shippingRefunded);
		$rows = [$base];
		// Order facts live on the order row only; reports read them there.
		$base = array_intersect_key($base, array_flip(['order_id', 'item_id', 'kind', 'dt', 'currency', 'status', 'base_currency']));
		$categories = [];
		foreach ($order->get_items('line_item') as $id => $item) {
			$line = $base;
			$line['item_id'] = $id;
			$line['kind'] = 1;
			$line['product_id'] = $item->get_variation_id() ?: $item->get_product_id();
			$line['label'] = self::text($item->get_name(), 255);
			$line['net'] = Money::decimal(Money::units((string) $item->get_total()) + ($lineRefunds[$id]['total'] ?? 0));
			$line['quantity'] = Money::decimal(Money::units((string) $item->get_quantity()) + ($lineRefunds[$id]['quantity'] ?? 0));
			$line['refund'] = Money::decimal(-($lineRefunds[$id]['total'] ?? 0));
			if ($fullyRefunded) {
				$line['net'] = $line['quantity'] = '0.000000';
				$line['refund'] = Money::decimal(Money::units((string) $item->get_total()));
			}
			$line['discount'] = Money::decimal(Money::units((string) $item->get_subtotal()) - Money::units((string) $item->get_total()));
			$rows[] = $line;
			foreach (wc_get_product_term_ids($item->get_product_id(), 'product_cat') as $categoryId) {
				$term = get_term($categoryId, 'product_cat');
				if (!$term || is_wp_error($term)) { continue; }
				if (!isset($categories[$categoryId])) {
					$category = $base;
					$category['kind'] = 3;
					$category['item_id'] = $categoryId;
					$category['label'] = self::text($term->name, 255);
					$category['net'] = $category['quantity'] = $category['refund'] = $category['discount'] = '0';
					$categories[$categoryId] = $category;
				}
				foreach (['net', 'quantity', 'refund', 'discount'] as $metric) {
					$categories[$categoryId][$metric] = Money::decimal(Money::units($categories[$categoryId][$metric]) + Money::units($line[$metric]));
				}
			}
		}
		foreach ($order->get_items('coupon') as $id => $item) {
			$line = $base;
			$line['item_id'] = $id;
			$line['kind'] = 2;
			$line['label'] = self::text($item->get_code(), 255);
			$line['net'] = '0';
			$line['discount'] = (string) $item->get_discount();
			$rows[] = $line;
		}
		return array_merge($rows, array_values($categories));
	}

	/** Bounded plain text only; no order/customer identifiers in dimension labels. */
	private static function text(string $value, int $length): string
	{
		return mb_substr(trim(wp_strip_all_tags(wp_check_invalid_utf8($value))), 0, $length);
	}
}
