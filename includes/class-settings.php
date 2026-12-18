<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Settings {
	private const MESSAGES = array(
		'conflict'     => 'Another administrator is making changes. Reload and retry.',
		'blocked'      => 'OAC Commerce requires HTTPS on the WordPress address of this site in a production or staging environment.',
		'invalid'      => 'Save a location ID first. IDs must contain 1 to 64 letters or digits. Store ID is optional.',
		'saved'        => 'Identifiers saved.',
		'save_failed'  => 'WordPress could not save the identifiers.',
		'credential'   => 'The server credential is missing or invalid. Check OAC_GHL_TOKEN on the server.',
		'transport'    => 'The connection failed or timed out. Check network access and TLS.',
		'unauthorized' => 'Authentication failed (401). Check the server credential.',
		'forbidden'    => 'Access denied (403). Check location access and locations.readonly.',
		'missing'      => 'Location not found (404). Check the saved location ID.',
		'limited'      => 'Rate limit reached (429). Try again later.',
		'unavailable'  => 'HighLevel is temporarily unavailable. Try again later.',
		'unexpected'   => 'Unexpected HTTP status. Check API compatibility.',
		'malformed'    => 'HighLevel returned an invalid location response.',
		'mismatch'     => 'The returned location does not match the saved ID.',
		'connected'    => 'Connection verified. The returned location matches the saved ID.',
	);

	public static function register(): void {
		add_options_page( 'OAC Commerce', 'OAC Commerce', 'manage_options', 'oac-commerce', array( self::class, 'render' ) );
		add_options_page( 'OAC Courses', 'OAC Courses', 'manage_options', 'oac-courses', array( Catalogue_Admin::class, 'render' ) );
	}

	private static function handle(): string {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return '';
		}
		$action = $_POST['oac_action'] ?? '';
		if ( ! in_array( $action, array( 'save', 'checkout', 'test' ), true ) ) {
			return 'blocked';
		}
		check_admin_referer( 'oac_commerce_' . $action, 'oac_nonce' );
		return Operations::locked( Operations::revision(), static function () use ( $action ) {
			if ( 'test' === $action ) {
				$result = GHL_API::test_location();
				Operations::record( 'connection', $result );
				return $result;
			}
			if ( 'checkout' === $action ) {
				return Config::save_checkout_url( is_string( $_POST['oac_checkout_url'] ?? null ) ? wp_unslash( $_POST['oac_checkout_url'] ) : '' );
			}
			$ids = $_POST['oac_ids'] ?? null;
			return is_array( $ids ) ? Config::save( wp_unslash( $ids ) ) : 'invalid';
		} );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>OAC Commerce</h1>';
		if ( ! Config::active() ) {
			echo '<p>' . esc_html( self::MESSAGES['blocked'] ) . '</p></div>';
			return;
		}

		$result = self::handle();
		if ( isset( self::MESSAGES[ $result ] ) ) {
			$type = in_array( $result, array( 'saved', 'connected' ), true ) ? 'success' : 'error';
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( self::MESSAGES[ $result ] ) );
		}
		$ids = Config::ids();
		?>
		<h2>HighLevel identifiers</h2>
		<p>Enter only public identifiers. Configure the private token on the server.</p>
		<form method="post">
			<?php wp_nonce_field( 'oac_commerce_save', 'oac_nonce', false ); ?>
			<input type="hidden" name="oac_action" value="save">
			<p><label for="oac-location">Location ID</label><br>
				<input class="regular-text" id="oac-location" name="oac_ids[location_id]" required maxlength="64"
					pattern="[A-Za-z0-9]+" value="<?php echo esc_attr( $ids['location_id'] ); ?>"></p>
			<p><label for="oac-store">Store ID (optional, unused by this test)</label><br>
				<input class="regular-text" id="oac-store" name="oac_ids[store_id]" maxlength="64"
					pattern="[A-Za-z0-9]+" value="<?php echo esc_attr( $ids['store_id'] ); ?>"></p>
			<?php submit_button( 'Save identifiers' ); ?>
		</form>
		<h2>Location connection</h2>
		<p>This sends one read-only request using the saved location ID. Save changes before testing.</p>
		<form method="post">
			<?php wp_nonce_field( 'oac_commerce_test', 'oac_nonce', false ); ?>
			<input type="hidden" name="oac_action" value="test">
			<?php submit_button( 'Test saved location', 'secondary' ); ?>
		</form>
		<h2>GHL checkout bridge</h2>
		<p>Configure only the approved HTTPS GHL checkout page origin. Do not use this field for payment initiation.</p>
		<form method="post">
			<?php wp_nonce_field( 'oac_commerce_checkout', 'oac_nonce', false ); ?>
			<input type="hidden" name="oac_action" value="checkout">
			<p><label for="oac-checkout">Checkout URL</label><br>
				<input class="regular-text" id="oac-checkout" name="oac_checkout_url" type="url"
					maxlength="500" pattern="https://(app|store)\.onlineastrologyclasses\.com/[^?#]+" value="<?php echo esc_attr( Config::checkout_url() ); ?>"></p>
			<?php submit_button( 'Save checkout URL', 'secondary' ); ?>
		</form>
		</div>
		<?php
	}
}
