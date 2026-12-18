<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

final class Catalogue_Admin {
	private const MESSAGES = array(
		'conflict'     => 'Concurrent change. Reload the page before retrying.',
		'invalid'      => 'Check the key, name, payment IDs, LMS UUIDs and linked course page. Enabling requires a confirmed CRM value.',
		'duplicate'    => 'A course key, payment ID, CRM value or linked post is already in use.',
		'write_failed' => 'WordPress could not save these mappings.',
		'saved'        => 'Mappings saved. Sync to load newly linked prices.',
		'blocked'      => 'Course administration requires HTTPS on the WordPress address of this site.',
		'refresh'      => 'No current snapshot. Refresh to retrieve prices.',
		'credential'   => 'Check the server credential.',
		'forbidden'    => 'Check product and price read permissions.',
		'unauthorized' => 'HighLevel authentication failed.',
		'limited'      => 'Rate limited. Please wait before refreshing.',
		'pagination'   => 'Inconsistent page data. Retry the complete refresh.',
	);

	private static function form( string $original, array $row, string $revision ): void {
		?>
		<details>
			<summary><?php echo $original ? 'Edit mapping' : 'Add a course'; ?></summary>
			<form method="post">
				<?php wp_nonce_field( 'oac_mapping_' . $revision . '_' . $original, 'oac_map_nonce_' . $original, false ); ?>
				<input type="hidden" name="original" value="<?php echo esc_attr( $original ); ?>">
				<?php foreach ( Mappings::LABELS as $field => $label ) : ?>
					<p><label><?php echo esc_html( $label ); ?><br>
						<input class="regular-text" name="mapping[<?php echo esc_attr( $field ); ?>]"
							value="<?php echo esc_attr( $row[ $field ] ?? '' ); ?>"
							<?php echo $original && 'key' === $field ? 'readonly' : ''; ?>>
					</label></p>
					<?php if ( 'tag' === $field ) : ?>
						<p><small>Effective tag: <code><?php echo esc_html( Mappings::effective_tag( $row ) ?: 'Generated from stable course key' ); ?></code></small></p>
					<?php endif; ?>
				<?php endforeach; ?>
				<p><label><input type="checkbox" name="mapping[enabled]" value="1"
					<?php echo ! empty( $row['enabled'] ) ? 'checked' : ''; ?>>
					Enable this course. I verified the CRM value and LMS identifiers.</label></p>
				<button class="button button-primary" name="oac_catalogue" value="save">Save mapping</button>
				<?php if ( $original ) : ?>
					<p><label><input type="checkbox" name="confirm_remove" value="1"> Confirm removal</label>
					<button class="button" name="oac_catalogue" value="remove">Remove mapping</button></p>
				<?php endif; ?>
			</form>
		</details>
		<?php
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		if ( ! Config::active() ) {
			echo '<p>' . esc_html( self::MESSAGES['blocked'] ) . '</p>';
			return;
		}
		$ids = Config::ids();
		if ( ! $ids['location_id'] || ! $ids['store_id'] ) {
			echo '<p>Save both location and store IDs in Settings &gt; OAC Commerce first.</p>';
			return;
		}

		$revision = hash( 'sha256', serialize( array( $ids, Mappings::all() ) ) );
		$message = '';
		$refresh = false;
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			$action = $_POST['oac_catalogue'] ?? '';
			$original = $_POST['original'] ?? '';
			if ( 'refresh' === $action ) {
				check_admin_referer( 'oac_refresh_' . $revision, 'oac_refresh_nonce' );
				$refresh = true;
			} elseif ( is_string( $original ) && in_array( $action, array( 'save', 'remove' ), true ) ) {
				check_admin_referer( 'oac_mapping_' . $revision . '_' . $original, 'oac_map_nonce_' . $original );
				$input = $_POST['mapping'] ?? null;
				$remove = 'remove' === $action;
				if ( ! is_array( $input ) || ( $remove && ( '' === $original || '1' !== ( $_POST['confirm_remove'] ?? '' ) ) ) ) {
					$message = 'invalid';
				} else {
					$message = Operations::locked( $revision, static function () use ( $original, $input, $remove ) {
						return Mappings::change( $original, wp_unslash( $input ), $remove );
					} );
				}
			}
		}

		$rows = Mappings::all();
		$revision = hash( 'sha256', serialize( array( $ids, $rows ) ) );
		$data = $refresh ? Operations::locked( $revision, static function () {
			$catalogue = Catalogue::read( true );
			Operations::record( 'refresh', $catalogue['error'] ?? 'refreshed' );
			return $catalogue;
		} ) : Catalogue::read();
		if ( is_string( $data ) ) {
			$data = array( 'error' => $data );
		}
		?>
		<div class="wrap">
			<h1>OAC Courses</h1>
			<p>Use a permanent lowercase key starting with a letter. Use letters, numbers, hyphens or underscores.
			Leave unverified CRM values blank and their courses disabled. Prices come from HighLevel.
			Set access duration to the verified offer validity and configure a unique enrolment tag.
			These mappings do not enable enrolment writes.</p>
			<?php if ( $message ) : ?>
				<div class="notice <?php echo 'saved' === $message ? 'notice-success' : 'notice-error'; ?>">
					<p><?php echo esc_html( self::MESSAGES[ $message ] ); ?></p>
				</div>
			<?php endif; ?>
			<form method="post">
				<?php wp_nonce_field( 'oac_refresh_' . $revision, 'oac_refresh_nonce', false ); ?>
				<button class="button button-primary" name="oac_catalogue" value="refresh">Refresh catalogue</button>
			</form>
			<?php if ( isset( $data['error'] ) ) : ?>
				<p role="alert"><?php echo esc_html( self::MESSAGES[ $data['error'] ] ?? 'Sync failed. Any previous successful snapshot has been retained.' ); ?></p>
			<?php else : ?>
				<p>Last refresh <?php echo esc_html( gmdate( 'Y-m-d H:i:s', $data['time'] ) ); ?> UTC. Prices synchronize daily.</p>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr><th>Course</th><th>Availability</th><th>GHL price preview</th><th>Mapping</th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $key => $row ) :
					$quote = $data['preview'][ $key ] ?? null;
					$amount = $quote['amount_minor'] ?? 0;
					$status = empty( $row['enabled'] ) ? 'Disabled' : ( isset( $data['courses'][ $key ] ) ? 'Available' : 'Unavailable' );
					?>
					<tr>
						<th scope="row"><?php echo esc_html( $row['name'] ); ?><br><code><?php echo esc_html( $key ); ?></code></th>
						<td><?php echo esc_html( $status ); ?></td>
						<td><?php echo $quote ? esc_html( sprintf( '%s %d.%02d', $quote['currency'], intdiv( $amount, 100 ), $amount % 100 ) ) : 'Unavailable'; ?></td>
						<td><?php self::form( $key, $row, $revision ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<h2>New mapping</h2>
			<?php self::form( '', array(), $revision ); ?>
		</div>
		<?php
	}
}
