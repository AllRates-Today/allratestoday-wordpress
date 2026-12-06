<?php
/**
 * WooCommerce: optional "approximate price in other currencies" line under product prices.
 *
 * Display only. The cart, checkout and the amount the customer pays stay in the
 * store currency. Rates come from the AllRatesToday API on the server, with the
 * site's API key (never sent to the browser), and are cached for an hour.
 *
 * @package AllRatesToday_Currency_Converter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ARTCC_WC_CACHE_SECONDS', HOUR_IN_SECONDS );
define( 'ARTCC_WC_MAX_CURRENCIES', 5 );

/**
 * Settings for the WooCommerce line.
 */
function artcc_wc_register_settings() {
	register_setting(
		'artcc_settings',
		'artcc_wc_enabled',
		array(
			'type'              => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default'           => false,
		)
	);
	register_setting(
		'artcc_settings',
		'artcc_wc_currencies',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'artcc_wc_sanitize_currencies',
			'default'           => 'EUR,GBP',
		)
	);
	register_setting(
		'artcc_settings',
		'artcc_wc_where',
		array(
			'type'              => 'string',
			'sanitize_callback' => 'artcc_wc_sanitize_where',
			'default'           => 'product',
		)
	);
}
add_action( 'admin_init', 'artcc_wc_register_settings' );

/**
 * Comma-separated ISO codes, uppercase, deduplicated, at most ARTCC_WC_MAX_CURRENCIES.
 *
 * @param string $value Raw input.
 * @return string
 */
function artcc_wc_sanitize_currencies( $value ) {
	$codes = array();
	foreach ( preg_split( '/[\s,;]+/', strtoupper( (string) $value ) ) as $code ) {
		if ( preg_match( '/^[A-Z]{3}$/', $code ) && ! in_array( $code, $codes, true ) ) {
			$codes[] = $code;
		}
	}
	return implode( ',', array_slice( $codes, 0, ARTCC_WC_MAX_CURRENCIES ) );
}

/**
 * Where the line appears: single product pages only, or also shop and category lists.
 *
 * @param string $value Raw input.
 * @return string
 */
function artcc_wc_sanitize_where( $value ) {
	return 'everywhere' === $value ? 'everywhere' : 'product';
}

/**
 * Target currencies, excluding the store's own currency.
 *
 * @return string[]
 */
function artcc_wc_targets() {
	$store = get_woocommerce_currency();
	$list  = array_filter( explode( ',', (string) get_option( 'artcc_wc_currencies', 'EUR,GBP' ) ) );
	return array_values( array_diff( $list, array( $store ) ) );
}

/**
 * Rates from the store currency to the targets: one API call, cached for an hour.
 * Returns an empty array on any error, so prices render as normal.
 *
 * @return array<string,float> Target code => units of target per 1 store-currency unit.
 */
function artcc_wc_rates() {
	$key     = (string) get_option( 'artcc_api_key', '' );
	$targets = artcc_wc_targets();
	if ( '' === $key || empty( $targets ) ) {
		return array();
	}
	$store     = get_woocommerce_currency();
	$cache_key = 'artcc_wc_' . md5( $store . '|' . implode( ',', $targets ) );
	$cached    = get_transient( $cache_key );
	if ( is_array( $cached ) ) {
		return $cached;
	}

	$url      = add_query_arg(
		array(
			'source' => $store,
			'target' => implode( ',', $targets ),
		),
		ARTCC_API_BASE . '/api/v1/rates'
	);
	$response = wp_remote_get(
		$url,
		array(
			'timeout' => 5,
			'headers' => array( 'Authorization' => 'Bearer ' . $key ),
		)
	);
	$rates    = array();
	if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
		$rows = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( isset( $row['target'], $row['rate'] ) && is_numeric( $row['rate'] ) && (float) $row['rate'] > 0 ) {
					$rates[ strtoupper( (string) $row['target'] ) ] = (float) $row['rate'];
				}
			}
		}
	}
	// Failures are cached for a few minutes so a bad key or an outage does not
	// add a remote call to every page view.
	set_transient( $cache_key, $rates, empty( $rates ) ? 5 * MINUTE_IN_SECONDS : ARTCC_WC_CACHE_SECONDS );
	return $rates;
}

/**
 * Append "≈ €12.34 · £10.80" under the product price.
 *
 * @param string     $price_html Price markup from WooCommerce.
 * @param WC_Product $product    Product.
 * @return string
 */
function artcc_wc_price_html( $price_html, $product ) {
	if ( ! get_option( 'artcc_wc_enabled', false ) || is_admin() || '' === $price_html || ! $product instanceof WC_Product ) {
		return $price_html;
	}
	if ( 'everywhere' !== get_option( 'artcc_wc_where', 'product' ) && ! is_product() ) {
		return $price_html;
	}
	$amount = (float) wc_get_price_to_display( $product );
	if ( $amount <= 0 ) {
		return $price_html;
	}
	$rates = artcc_wc_rates();
	if ( empty( $rates ) ) {
		return $price_html;
	}
	$parts = array();
	foreach ( artcc_wc_targets() as $code ) {
		if ( isset( $rates[ $code ] ) ) {
			$parts[] = wp_strip_all_tags( wc_price( $amount * $rates[ $code ], array( 'currency' => $code ) ) );
		}
	}
	if ( empty( $parts ) ) {
		return $price_html;
	}
	$prefix = $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) ? __( 'from approx.', 'allratestoday-currency-converter' ) : '≈';
	return $price_html . sprintf(
		'<br /><small class="artcc-wc-approx" title="%s">%s %s</small>',
		esc_attr__( 'Approximate, at the current mid-market rate. You pay in the store currency.', 'allratestoday-currency-converter' ),
		esc_html( $prefix ),
		esc_html( implode( ' · ', $parts ) )
	);
}
add_filter( 'woocommerce_get_price_html', 'artcc_wc_price_html', 20, 2 );

/**
 * Settings rows on the AllRatesToday settings page.
 */
function artcc_wc_settings_rows() {
	$has_key = '' !== (string) get_option( 'artcc_api_key', '' );
	?>
	<tr>
		<th scope="row"><?php esc_html_e( 'WooCommerce prices', 'allratestoday-currency-converter' ); ?></th>
		<td>
			<label>
				<input type="checkbox" name="artcc_wc_enabled" value="1" <?php checked( (bool) get_option( 'artcc_wc_enabled', false ) ); ?> />
				<?php esc_html_e( 'Show the approximate price in other currencies under each product price.', 'allratestoday-currency-converter' ); ?>
			</label>
			<p class="description">
				<?php esc_html_e( 'Display only: the cart, checkout and the amount charged stay in your store currency. Rates are fetched on your server with your API key and cached for an hour.', 'allratestoday-currency-converter' ); ?>
				<?php if ( ! $has_key ) : ?>
					<strong><?php esc_html_e( 'Needs an API key (field above).', 'allratestoday-currency-converter' ); ?></strong>
				<?php endif; ?>
			</p>
		</td>
	</tr>
	<tr>
		<th scope="row"><label for="artcc_wc_currencies"><?php esc_html_e( 'Currencies to show', 'allratestoday-currency-converter' ); ?></label></th>
		<td>
			<input type="text" class="regular-text" id="artcc_wc_currencies" name="artcc_wc_currencies" value="<?php echo esc_attr( get_option( 'artcc_wc_currencies', 'EUR,GBP' ) ); ?>" />
			<p class="description"><?php esc_html_e( 'Up to 5 ISO codes, comma-separated, for example EUR,GBP,INR.', 'allratestoday-currency-converter' ); ?></p>
		</td>
	</tr>
	<tr>
		<th scope="row"><?php esc_html_e( 'Show on', 'allratestoday-currency-converter' ); ?></th>
		<td>
			<select name="artcc_wc_where">
				<option value="product" <?php selected( get_option( 'artcc_wc_where', 'product' ), 'product' ); ?>><?php esc_html_e( 'Single product pages', 'allratestoday-currency-converter' ); ?></option>
				<option value="everywhere" <?php selected( get_option( 'artcc_wc_where', 'product' ), 'everywhere' ); ?>><?php esc_html_e( 'Product pages, shop and category lists', 'allratestoday-currency-converter' ); ?></option>
			</select>
		</td>
	</tr>
	<?php
}
add_action( 'artcc_settings_rows', 'artcc_wc_settings_rows' );

/**
 * A changed currency list or key takes effect at once instead of after the cache hour.
 */
function artcc_wc_flush_cache() {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_artcc\\_wc\\_%' OR option_name LIKE '\\_transient\\_timeout\\_artcc\\_wc\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
add_action( 'update_option_artcc_wc_currencies', 'artcc_wc_flush_cache' );
add_action( 'update_option_artcc_api_key', 'artcc_wc_flush_cache' );
