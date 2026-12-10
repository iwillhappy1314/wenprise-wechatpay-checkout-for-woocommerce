<?php
/**
 * 支付页安全测试边界：记录脚本输出，替代数据库和微信 SDK 网络访问。
 *
 * @package Wenprise_Wechatpay_Checkout_For_Woocommerce
 */

declare( strict_types=1 );

namespace Automattic\Jetpack {
	/** 提供脚本调试开关的测试值。 */
	class Constants {
		/** 默认使用压缩版脚本。 */
		public static function is_true( $name ): bool {
			return false;
		}
	}
}

namespace Wenprise\Wechatpay {
	/** 模拟签名包生成，避免访问微信或更新缓存。 */
	class SDK {
		/** @var string 场景使用的公众号或小程序 ID。 */
		private $app_id;

		/** 记录 SDK 的创建，确保未授权请求不会触发初始化。 */
		public function __construct( $app_id, $app_secret ) {
			$this->app_id = $app_id;
			++$GLOBALS['payment_page_state']['sdk_instances'];
		}

		/** 返回合成签名包；方法名遵循现有 SDK 契约。 */
		public function getSignPackage(): array {
			++$GLOBALS['payment_page_state']['signature_calls'];
			return [ 'appId' => $this->app_id, 'signature' => 'test-sdk-signature' ];
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'WENPRISE_WECHATPAY_WOOCOMMERCE_ID', 'wprs-wc-wechatpay' );
	define( 'WENPRISE_WECHATPAY_URL', 'https://shop.example/wp-content/plugins/wechatpay' );
	define( 'WENPRISE_WECHATPAY_VERSION', 'test' );

	/** 提供订单访问校验及脚本本地化所需的合成订单。 */
	class WC_Order {
		/** @var array 合成订单字段。 */
		private $data;

		/** 保存独立于真实数据库的测试订单。 */
		public function __construct( array $data ) {
			$this->data = $data;
		}

		/** 返回订单 ID。 */
		public function get_id(): int {
			return $this->data['id'];
		}

		/** 返回用于权限检查的合成订单 key。 */
		public function get_order_key(): string {
			return $this->data['key'];
		}

		/** 返回订单支付方式。 */
		public function get_payment_method(): string {
			return $this->data['method'];
		}

		/** 返回订单所属用户；零代表游客。 */
		public function get_user_id(): int {
			return $this->data['user_id'];
		}

		/** 返回合成 JSAPI 支付数据以检测未授权输出。 */
		public function get_meta( $key ): array {
			return [ 'package' => 'prepay_id=test-payment-secret' ];
		}
	}

	/** 提供网关完成页 URL 契约，不加载真实 WooCommerce。 */
	class WC_Payment_Gateway {
		/** 生成包含合成订单 key 的 URL。 */
		public function get_return_url( $order = null ): string {
			return 'https://shop.example/checkout/order-received/' . $order->get_id() . '/?key=' . $order->get_order_key();
		}
	}

	/** 提供前端脚本需要的站点地址。 */
	class PaymentPageTestWooCommerce {
		/** 返回指定回调地址。 */
		public function api_request_url( $endpoint ): string {
			return 'https://shop.example/?wc-api=' . $endpoint;
		}

		/** 返回 WooCommerce 插件资源地址。 */
		public function plugin_url(): string {
			return 'https://shop.example/wp-content/plugins/woocommerce';
		}
	}

	/** 返回测试场景指定的支付页订单 ID。 */
	function get_query_var( $name ) {
		return $GLOBALS['payment_page_scenario']['order_id'] ?? 123;
	}

	/** 模拟 WordPress 的非负整数转换。 */
	function absint( $value ): int {
		return abs( (int) $value );
	}

	/** 从合成订单集合中查找订单。 */
	function wc_get_order( $order_id ) {
		return $GLOBALS['payment_page_orders'][ (int) $order_id ] ?? false;
	}

	/** 返回场景指定的登录用户；默认未登录。 */
	function get_current_user_id(): int {
		return $GLOBALS['payment_page_scenario']['user_id'] ?? 0;
	}

	/** 清理字符串或数组，模拟 WooCommerce 请求清理。 */
	function wc_clean( $value ) {
		return is_array( $value ) ? array_map( 'wc_clean', $value ) : trim( (string) $value );
	}

	/** 保留场景请求值，模拟 WordPress 解转义边界。 */
	function wp_unslash( $value ) {
		return $value;
	}

	/** 判断当前场景是否为订单支付页。 */
	function is_checkout_pay_page(): bool {
		return $GLOBALS['payment_page_scenario']['is_pay_page'] ?? true;
	}

	/** 记录注册的脚本。 */
	function wp_enqueue_script( $handle, $source, $dependencies = [], $version = false, $footer = false ): void {
		$GLOBALS['payment_page_state']['scripts'][] = $handle;
	}

	/** 记录注册的样式。 */
	function wp_enqueue_style( $handle, $source, $dependencies = [], $version = false, $media = 'all' ): void {
		$GLOBALS['payment_page_state']['styles'][] = $handle;
	}

	/** 记录发送到浏览器的完整脚本数据。 */
	function wp_localize_script( $handle, $object_name, $data ): bool {
		$GLOBALS['payment_page_state']['localized'][ $object_name ] = [ 'handle' => $handle, 'data' => $data ];
		return true;
	}

	/** 返回不连接数据库的 WooCommerce 运行时边界。 */
	function WC(): PaymentPageTestWooCommerce {
		return new PaymentPageTestWooCommerce();
	}

	/** 返回可检查的合成 nonce。 */
	function wp_create_nonce( $action ): string {
		return 'test-refresh-nonce';
	}

	require dirname( __DIR__, 2 ) . '/src/Helpers.php';
	require dirname( __DIR__, 2 ) . '/src/PaymentGateway.php';
}
