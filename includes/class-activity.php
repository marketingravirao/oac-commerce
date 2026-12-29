<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Student activity: who registered, signed in or out, which details they gave, and what happened in
 * HighLevel. One row per event in {prefix}oac_student_log, shown to administrators under
 * Users → Student activity, on each user's profile screen, and as columns in the Users list.
 * Recording never stops a student: a failed write is ignored.
 */
final class Activity {
	public const PAGE = 'oac-student-activity';
	private const TABLE = 'oac_student_log';
	private const SCHEMA = '1';
	private const SCHEMA_OPTION = 'oac_student_log_schema';
	private const PER_PAGE = 50;

	public const EVENTS = array(
		'registered'       => 'Registered',
		'signed_in'        => 'Signed in',
		'signed_out'       => 'Signed out',
		'not_found'        => 'Sign-in refused: email not found',
		'details_saved'    => 'Details saved',
		'details_from_ghl' => 'Details filled from HighLevel',
		'email_changed'    => 'Email changed',
		'contact_linked'   => 'Linked to HighLevel contact',
		'contact_deleted'  => 'HighLevel contact deleted',
		'ghl_synced'       => 'Sent to HighLevel',
		'ghl_sync_failed'  => 'Sending to HighLevel failed',
	);

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_filter( 'manage_users_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_users_custom_column', array( self::class, 'column' ), 10, 3 );
		add_action( 'show_user_profile', array( self::class, 'profile_section' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile_section' ) );
		add_action( 'admin_init', array( self::class, 'install' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function install(): void {
		if ( self::SCHEMA === get_option( self::SCHEMA_OPTION ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			email varchar(254) NOT NULL DEFAULT '',
			event varchar(32) NOT NULL,
			data longtext NULL,
			ip varchar(45) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY email (email(64)),
			KEY event_time (event, created_at)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
	}

	/** Record one event. $data holds what happened (details given, old and new email, error). */
	public static function log( string $event, int $user_id, string $email, array $data = array() ): void {
		if ( ! isset( self::EVENTS[ $event ] ) ) {
			return;
		}
		try {
			global $wpdb;
			self::install();
			$ip = $_SERVER['REMOTE_ADDR'] ?? '';
			$wpdb->insert( self::table(), array(
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'user_id'    => max( 0, $user_id ),
				'email'      => substr( strtolower( trim( $email ) ), 0, 254 ),
				'event'      => $event,
				'data'       => $data ? wp_json_encode( $data ) : null,
				'ip'         => is_string( $ip ) && filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
			), array( '%s', '%d', '%s', '%s', '%s', '%s' ) );
			if ( in_array( $event, array( 'registered', 'signed_in' ), true ) && $user_id > 0 ) {
				update_user_meta( $user_id, 'oac_last_signin', time() );
			}
		} catch ( \Throwable $error ) {
			// Never let the log stop a sign-in.
		}
	}

	/** Rows, newest first. $filter: user_id, event, search (email). */
	public static function rows( array $filter, int $page = 1, int $per_page = self::PER_PAGE ): array {
		global $wpdb;
		list( $where, $args ) = self::where( $filter );
		$args[] = $per_page;
		$args[] = max( 0, $page - 1 ) * $per_page;
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . " WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", $args
		) );
		return is_array( $rows ) ? $rows : array();
	}

	public static function count( array $filter ): int {
		global $wpdb;
		list( $where, $args ) = self::where( $filter );
		$sql = 'SELECT COUNT(*) FROM ' . self::table() . " WHERE $where";
		return (int) $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql );
	}

	private static function where( array $filter ): array {
		global $wpdb;
		$where = array( '1=1' );
		$args = array();
		if ( ! empty( $filter['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$args[] = (int) $filter['user_id'];
		}
		if ( ! empty( $filter['event'] ) && isset( self::EVENTS[ $filter['event'] ] ) ) {
			$where[] = 'event = %s';
			$args[] = $filter['event'];
		}
		if ( ! empty( $filter['search'] ) ) {
			$where[] = 'email LIKE %s';
			$args[] = '%' . $wpdb->esc_like( strtolower( $filter['search'] ) ) . '%';
		}
		return array( implode( ' AND ', $where ), $args );
	}

	/** The contact's page in HighLevel. */
	public static function contact_url( string $id ): string {
		$location = Config::ids()['location_id'];
		return '' === $location || ! preg_match( '/^[A-Za-z0-9_-]{6,80}$/D', $id ) ? ''
			: 'https://app.gohighlevel.com/v2/location/' . rawurlencode( $location ) . '/contacts/detail/' . rawurlencode( $id );
	}

	// Users list.

	public static function columns( array $columns ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $columns;
		}
		$columns['oac_ghl_contact'] = 'HighLevel contact';
		$columns['oac_last_signin'] = 'Last sign-in';
		return $columns;
	}

	public static function column( $output, $column, $user_id ) {
		$user_id = (int) $user_id;
		if ( 'oac_ghl_contact' === $column ) {
			$id = (string) get_user_meta( $user_id, 'oac_ghl_contact_id', true );
			if ( '' === $id ) {
				$status = (string) get_user_meta( $user_id, 'oac_ghl_lead_status', true );
				return in_array( $status, array( 'pending', 'failed' ), true )
					? '<span title="Waiting to be sent to HighLevel">' . esc_html( 'failed' === $status ? 'Sending failed' : 'Waiting…' ) . '</span>'
					: '—';
			}
			$url = self::contact_url( $id );
			$code = '<code>' . esc_html( $id ) . '</code>';
			return '' === $url ? $code : '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . $code . '</a>';
		}
		if ( 'oac_last_signin' === $column ) {
			$time = (int) get_user_meta( $user_id, 'oac_last_signin', true );
			$text = $time ? esc_html( wp_date( 'j M Y, g:i a', $time ) ) : '—';
			$link = add_query_arg( array( 'page' => self::PAGE, 'user_id' => $user_id ), admin_url( 'users.php' ) );
			return $text . '<br><a href="' . esc_url( $link ) . '">Activity</a>';
		}
		return $output;
	}

	// Screens.

	public static function menu(): void {
		add_users_page( 'Student activity', 'Student activity', 'manage_options', self::PAGE, array( self::class, 'page' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		self::install();
		$filter = array(
			'user_id' => absint( $_GET['user_id'] ?? 0 ),
			'event'   => sanitize_key( wp_unslash( $_GET['event'] ?? '' ) ),
			'search'  => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
		);
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$total = self::count( $filter );
		echo '<div class="wrap"><h1>Student activity</h1>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		if ( $filter['user_id'] ) {
			$user = get_userdata( $filter['user_id'] );
			echo '<input type="hidden" name="user_id" value="' . esc_attr( $filter['user_id'] ) . '">';
			echo '<p>Showing one student: <strong>' . esc_html( $user ? $user->user_email : '#' . $filter['user_id'] ) . '</strong> · <a href="'
				. esc_url( admin_url( 'users.php?page=' . self::PAGE ) ) . '">Show everyone</a></p>';
		}
		echo '<p class="search-box" style="float:none;margin-bottom:8px"><select name="event"><option value="">All events</option>';
		foreach ( self::EVENTS as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $filter['event'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <input type="search" name="s" placeholder="Email" value="' . esc_attr( $filter['search'] ) . '"> ';
		echo '<button class="button">Filter</button></p></form>';
		self::table_markup( self::rows( $filter, $page ), ! $filter['user_id'] );
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . esc_html( number_format_i18n( $total ) ) . ' events · ';
			echo wp_kses_post( paginate_links( array(
				'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $page, 'total' => $pages,
			) ) );
			echo '</div></div>';
		}
		echo '</div>';
	}

	public static function profile_section( $user ): void {
		if ( ! current_user_can( 'manage_options' ) || ! Account::customer( $user ) ) {
			return;
		}
		echo '<h2>Student record</h2><table class="form-table" role="presentation"><tr><th>HighLevel contact</th><td>';
		echo wp_kses_post( self::column( '', 'oac_ghl_contact', (int) $user->ID ) );
		echo '</td></tr></table>';
		echo '<h3>Recent activity</h3>';
		self::table_markup( self::rows( array( 'user_id' => (int) $user->ID ), 1, 20 ), false );
		echo '<p><a href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'user_id' => (int) $user->ID ), admin_url( 'users.php' ) ) )
			. '">All activity for this student</a></p>';
	}

	private static function table_markup( array $rows, bool $with_student ): void {
		if ( ! $rows ) {
			echo '<p>No activity recorded yet.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>When</th>' . ( $with_student ? '<th>Student</th>' : '' )
			. '<th>Email</th><th>Event</th><th>Details</th><th>IP address</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$when = strtotime( $row->created_at . ' UTC' );
			echo '<tr><td>' . esc_html( $when ? wp_date( 'j M Y, g:i:s a', $when ) : $row->created_at ) . '</td>';
			if ( $with_student ) {
				echo '<td>' . ( $row->user_id ? '<a href="' . esc_url( get_edit_user_link( (int) $row->user_id ) ) . '">#' . esc_html( $row->user_id ) . '</a>' : '—' ) . '</td>';
			}
			echo '<td>' . esc_html( $row->email ) . '</td>';
			echo '<td>' . esc_html( self::EVENTS[ $row->event ] ?? $row->event ) . '</td>';
			echo '<td>' . self::details( (string) $row->data ) . '</td>';
			echo '<td>' . esc_html( $row->ip ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** The event's data as "Label: value" lines, escaped. */
	private static function details( string $json ): string {
		$data = '' === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return '';
		}
		$labels = array(
			'tab' => 'Tab', 'name' => 'Name', 'phone' => 'Mobile', 'country' => 'Country', 'region' => 'State',
			'terms' => 'Terms accepted', 'marketing' => 'Marketing consent', 'changed' => 'Changed', 'filled' => 'Filled',
			'from' => 'From', 'to' => 'To', 'reason' => 'Why', 'contact' => 'HighLevel contact', 'highlevel' => 'In HighLevel',
			'error' => 'Error', 'detail' => 'Detail', 'attempt' => 'Attempt',
		);
		$lines = array();
		foreach ( $data as $key => $value ) {
			if ( is_bool( $value ) ) {
				$value = $value ? 'yes' : 'no';
			} elseif ( is_array( $value ) ) {
				$value = implode( ', ', array_map( 'strval', $value ) );
			}
			$lines[] = '<strong>' . esc_html( $labels[ $key ] ?? $key ) . ':</strong> ' . esc_html( (string) $value );
		}
		return implode( '<br>', $lines );
	}
}
