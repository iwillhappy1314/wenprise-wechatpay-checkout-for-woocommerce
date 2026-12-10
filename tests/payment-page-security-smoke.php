<?php
/**
 * 验证支付页脚本在输出订单凭据前检查订单 key 或用户归属。
 *
 * @package Wenprise_Wechatpay_Checkout_For_Woocommerce
 */

declare( strict_types=1 );

require __DIR__ . '/fixtures/payment-page-bootstrap.php';

set_error_handler(
	static function ( $severity, $message, $file, $line ): bool {
		if ( ! ( error_reporting() & $severity ) ) {
			return false;
		}
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

$payment_page_orders = [];
foreach ( [ [ 123, 0, 'wprs-wc-wechatpay' ], [ 124, 42, 'wprs-wc-wechatpay' ], [ 125, 0, 'wprs-wc-alipay' ], [ 126, 0, 'cod' ] ] as $order_data ) {
	[ $order_id, $user_id, $method ] = $order_data;
	$payment_page_orders[ $order_id ] = new WC_Order( [
		'id' => $order_id, 'user_id' => $user_id, 'method' => $method, 'key' => 'wc_order_test_secret_' . $order_id,
	] );
}

$scenarios = [
	'guest_missing_key'       => [],
	'guest_wrong_key'         => [ 'query' => [ 'key' => 'incorrect-key' ] ],
	'member_missing_key'      => [ 'order_id' => 124 ],
	'member_wrong_key'        => [ 'order_id' => 124, 'query' => [ 'key' => 'incorrect-key' ] ],
	'other_user_missing_key'  => [ 'order_id' => 124, 'user_id' => 99 ],
	'other_user_wrong_key'    => [ 'order_id' => 124, 'user_id' => 99, 'query' => [ 'key' => 'incorrect-key' ] ],
	'unknown_order'           => [ 'order_id' => 999 ],
	'alipay_with_valid_key'   => [ 'order_id' => 125, 'query' => [ 'key' => 'wc_order_test_secret_125' ] ],
	'cod_with_valid_key'      => [ 'order_id' => 126, 'query' => [ 'key' => 'wc_order_test_secret_126' ] ],
	'no_order_context'        => [ 'order_id' => 0 ],
	'not_payment_page'        => [ 'is_pay_page' => false, 'query' => [ 'key' => 'wc_order_test_secret_123' ] ],
	'pay_for_order_context'   => [ 'query' => [ 'key' => 'wc_order_test_secret_123', 'pay_for_order' => 'true' ] ],
	'array_key'               => [ 'query' => [ 'key' => [ 'wc_order_test_secret_123' ] ] ],
	'query_order_key_only'    => [ 'query' => [ 'order_key' => 'wc_order_test_secret_123' ] ],
	'guest_valid_key'         => [ 'allowed' => true, 'query' => [ 'key' => 'wc_order_test_secret_123' ] ],
	'member_valid_key'        => [ 'allowed' => true, 'order_id' => 124, 'query' => [ 'key' => 'wc_order_test_secret_124' ] ],
	'owner_without_key'       => [ 'allowed' => true, 'order_id' => 124, 'user_id' => 42 ],
	'owner_with_wrong_key'    => [ 'allowed' => true, 'order_id' => 124, 'user_id' => 42, 'query' => [ 'key' => 'incorrect-key' ] ],
	'other_user_valid_key'    => [ 'allowed' => true, 'order_id' => 124, 'user_id' => 99, 'query' => [ 'key' => 'wc_order_test_secret_124' ] ],
];
$clients = [
	'browser'  => 'Mozilla/5.0',
	'wechat'   => 'Mozilla/5.0 MicroMessenger',
	'mini_app' => 'Mozilla/5.0 MicroMessenger miniProgram',
];
$failures = [];
$case_count = 0;

foreach ( $clients as $client => $user_agent ) {
	foreach ( $scenarios as $name => $payment_page_scenario ) {
		$_GET = $payment_page_scenario['query'] ?? [];
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;
		$payment_page_state = [ 'sdk_instances' => 0, 'signature_calls' => 0, 'scripts' => [], 'styles' => [], 'localized' => [] ];
		$gateway = ( new ReflectionClass( \Wenprise\Wechatpay\PaymentGateway::class ) )->newInstanceWithoutConstructor();
		$gateway->app_id = 'test-public-app';
		$gateway->mini_app_id = 'test-mini-app';
		++$case_count;

		try {
			$gateway->enqueue_script();
			if ( empty( $payment_page_scenario['allowed'] ) ) {
				if ( [ 'sdk_instances' => 0, 'signature_calls' => 0, 'scripts' => [], 'styles' => [], 'localized' => [] ] !== $payment_page_state ) {
					throw new RuntimeException( '未授权请求生成了 SDK 签名、资源或订单脚本数据。' );
				}
				continue;
			}

			$order = $payment_page_orders[ $payment_page_scenario['order_id'] ?? 123 ];
			$handle = 'browser' === $client ? 'wprs-wc-wechatpay-scripts' : 'wprs-wc-wechatpay-mpweb';
			$expected = [
				'return_url'  => $gateway->get_return_url( $order ),
				'bridge_url'  => 'https://shop.example/?wc-api=wprs-wc-wechatpay-bridge',
				'query_url'   => 'https://shop.example/?wc-api=wprs-wc-wechatpay-query',
				'refresh_url' => 'https://shop.example/?wc-api=wprs-wc-wechatpay-refresh-qrcode',
				'nonce'       => 'test-refresh-nonce',
			];
			if ( [ 'handle' => $handle, 'data' => $expected ] !== ( $payment_page_state['localized']['WpWooWechatData'] ?? null ) ) {
				throw new RuntimeException( '合法支付页的完成页地址、接口地址、nonce 或脚本句柄发生变化。' );
			}
			$expected_sdk_calls = 'browser' === $client ? 0 : 1;
			if ( $expected_sdk_calls !== $payment_page_state['sdk_instances'] || $expected_sdk_calls !== $payment_page_state['signature_calls'] || ! in_array( $handle, $payment_page_state['scripts'], true ) ) {
				throw new RuntimeException( '合法支付页的 SDK 初始化次数或支付脚本加载不符合预期。' );
			}
			if ( 'browser' !== $client ) {
				$expected_app = 'mini_app' === $client ? 'test-mini-app' : 'test-public-app';
				if ( [ 'handle' => $handle, 'data' => [ 'appId' => $expected_app, 'signature' => 'test-sdk-signature' ] ] !== $payment_page_state['localized']['WpWooWechatPaySign'] ) {
					throw new RuntimeException( '微信或小程序签名包使用了错误的应用配置。' );
				}
				if ( [ 'handle' => $handle, 'data' => [ 'package' => 'prepay_id=test-payment-secret' ] ] !== $payment_page_state['localized']['WpWooWechatPayOrder'] ) {
					throw new RuntimeException( '合法微信支付页没有保留 JSAPI 支付数据。' );
				}
			}
		} catch ( Throwable $exception ) {
			$failures[] = "{$client}/{$name}: " . $exception->getMessage();
		}
	}
}

if ( $failures ) {
	throw new RuntimeException( count( $failures ) . " payment page scenarios failed:\n" . implode( "\n", $failures ) );
}

echo "Payment page security smoke tests passed ({$case_count} scenarios).\n";
