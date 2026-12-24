<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Website enquiries: the "Ask a question" forms on the home page and the course pages.
 *
 * Each submission is saved in WordPress first (post type oac_enquiry, under Enquiries in WP Admin),
 * then sent to HighLevel in the background as one record of the custom object "Enquiry". The
 * record is linked to a contact that holds only name, email and phone: the answers stay on the
 * record, never on the contact. An existing contact is reused as it is and never changed.
 *
 * The Enquiry object, its fields and its link to contacts are set up once per location. The code
 * first looks for them in HighLevel and creates only what is missing, then saves what it found in
 * the option oac_enquiry_schema. That option is the flag: while it matches the location and
 * SCHEMA_VERSION, nothing is looked up or created again. A database lock stops two requests from
 * setting up at the same time.
 */
final class Enquiries {
	public const POST_TYPE = 'oac_enquiry';
	public const ACTION = 'oac_enquiry';
	public const OBJECT_KEY = 'custom_objects.enquiry';
	public const ASSOCIATION_KEY = 'enquiry_contact';
	private const SCHEMA_OPTION = 'oac_enquiry_schema';
	// Raise when FIELDS changes, so the next send adds the new fields in HighLevel.
	private const SCHEMA_VERSION = 1;
	private const SEND_HOOK = 'oac_enquiry_send';
	private const SWEEP_HOOK = 'oac_enquiry_sweep';
	private const MAX_ATTEMPTS = 8;
	private const RATE_LIMIT = 5; // Submissions per address in RATE_WINDOW.
	private const RATE_WINDOW = 600;

	// Fields of the Enquiry object besides its primary field, name. Keys are HighLevel field keys.
	private const FIELDS = array(
		'email'        => array( 'Email', 'TEXT' ),
		'whatsapp'     => array( 'WhatsApp', 'TEXT' ),
		'country'      => array( 'Country', 'TEXT' ),
		'experience'   => array( 'Experience with Jyotisha', 'TEXT' ),
		'goal'         => array( 'Goal', 'TEXT' ),
		'course'       => array( 'Course', 'TEXT' ),
		'question'     => array( 'Question', 'LARGE_TEXT' ),
		'page'         => array( 'Sent from page', 'TEXT' ),
		'submitted_at' => array( 'Submitted at', 'TEXT' ),
		'wp_id'        => array( 'WordPress enquiry ID', 'TEXT' ),
	);

	private const CHOICES = array(
		'experience' => array(
			'none'       => 'None yet',
			'basics'     => 'I know the basics',
			'self-study' => 'I study on my own',
			'practise'   => 'I already practise',
		),
		'goal' => array(
			'personal'     => 'For myself and my family',
			'professional' => 'Professional practice',
			'unsure'       => 'Not sure yet',
		),
	);

	private const STATUS_LABELS = array(
		'pending' => 'Waiting to send',
		'sent'    => 'In HighLevel',
		'failed'  => 'Not sent yet',
		'stopped' => 'Not sent, retries stopped',
	);

	public static function register(): void {
		register_post_type( self::POST_TYPE, array(
			'labels' => array(
				'name'          => 'Enquiries',
				'singular_name' => 'Enquiry',
				'menu_name'     => 'Enquiries',
				'all_items'     => 'All enquiries',
				'edit_item'     => 'Enquiry',
				'search_items'  => 'Search enquiries',
				'not_found'     => 'No enquiries yet.',
			),
			'public'          => false,
			'show_ui'         => true,
			'show_in_menu'    => true,
			'show_in_rest'    => false,
			'menu_icon'       => 'dashicons-email-alt',
			'menu_position'   => 26,
			'supports'        => array( 'title' ),
			'capability_type' => 'post',
			'map_meta_cap'    => true,
			'capabilities'    => array(
				'create_posts'       => 'do_not_allow',
				'edit_posts'         => 'manage_options',
				'edit_others_posts'  => 'manage_options',
				'edit_published_posts' => 'manage_options',
				'delete_posts'       => 'manage_options',
				'delete_others_posts' => 'manage_options',
				'delete_published_posts' => 'manage_options',
				'publish_posts'      => 'manage_options',
				'read_private_posts' => 'manage_options',
			),
			'rewrite'   => false,
			'query_var' => false,
		) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'submit' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'submit' ) );
		add_action( self::SEND_HOOK, array( self::class, 'send' ) );
		add_action( self::SWEEP_HOOK, array( self::class, 'sweep' ) );
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
		}
		if ( is_admin() ) {
			add_action( 'admin_post_oac_enquiry_setup', array( self::class, 'admin_setup' ) );
			add_action( 'admin_post_oac_enquiry_retry', array( self::class, 'admin_retry' ) );
			add_action( 'add_meta_boxes_' . self::POST_TYPE, array( self::class, 'meta_box' ) );
			add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( self::class, 'columns' ) );
			add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
			add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
			add_action( 'admin_notices', array( self::class, 'notice' ) );
		}
	}

	/** Answer choices for the theme's forms: value => label. */
	public static function choices(): array {
		return self::CHOICES;
	}

	/** Where the forms post to. */
	public static function action_url(): string {
		return admin_url( 'admin-post.php' );
	}

	// ---------------------------------------------------------------- Submission

	public static function submit(): void {
		$ajax = '1' === ( $_POST['oac_ajax'] ?? '' );
		$back = self::return_url( $_POST['oac_page'] ?? '' );
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::respond( 'invalid', $back, $ajax );
		}
		// Bots fill the hidden field. Answer as if it worked and keep nothing.
		if ( '' !== trim( (string) ( $_POST['oac_website'] ?? '' ) ) ) {
			self::respond( 'sent', $back, $ajax );
		}
		$data = self::validate( wp_unslash( $_POST ) );
		if ( is_string( $data ) ) {
			self::respond( $data, $back, $ajax );
		}
		if ( self::limited() ) {
			self::respond( 'limited', $back, $ajax );
		}
		$data['page'] = $back;
		$data['submitted_at'] = gmdate( 'c' );
		$id = wp_insert_post( array(
			'post_type'   => self::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => $data['name'] . ' · ' . $data['email'],
		), true );
		if ( is_wp_error( $id ) || ! $id ) {
			self::respond( 'failed', $back, $ajax );
		}
		update_post_meta( $id, '_oac_enquiry', $data );
		update_post_meta( $id, '_oac_ghl_status', 'pending' );
		update_post_meta( $id, '_oac_ghl_attempts', 0 );
		wp_schedule_single_event( time(), self::SEND_HOOK, array( (int) $id ) );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		self::respond( 'sent', $back, $ajax );
	}

	/** @return array|string The clean data, or an error code. */
	public static function validate( array $input ) {
		$text = static function ( $key, $max ) use ( $input ) {
			$value = is_string( $input[ $key ] ?? null ) ? sanitize_text_field( $input[ $key ] ) : '';
			return mb_strlen( $value ) > $max ? null : $value;
		};
		$name = $text( 'name', 100 );
		$email = is_string( $input['email'] ?? null ) ? sanitize_email( $input['email'] ) : '';
		$whatsapp = $text( 'whatsapp', 30 );
		$country = $text( 'country', 80 );
		$course = $text( 'course', 120 );
		$question = is_string( $input['question'] ?? null ) ? sanitize_textarea_field( $input['question'] ) : '';
		$experience = $input['experience'] ?? '';
		$goal = $input['goal'] ?? '';
		if ( null === $name || '' === $name || '' === $email || ! is_email( $email ) || strlen( $email ) > 254
			|| null === $whatsapp || ( '' !== $whatsapp && ! preg_match( '/^\+?[0-9()\-.\s]{6,30}$/D', $whatsapp ) )
			|| null === $country || null === $course || mb_strlen( $question ) > 3000
			|| ! is_string( $experience ) || ! isset( self::CHOICES['experience'][ $experience ] )
			|| ! is_string( $goal ) || ! isset( self::CHOICES['goal'][ $goal ] ) ) {
			return 'invalid';
		}
		if ( empty( $input['consent'] ) ) {
			return 'consent';
		}
		return array(
			'name'       => $name,
			'email'      => $email,
			'whatsapp'   => $whatsapp,
			'country'    => $country,
			'experience' => self::CHOICES['experience'][ $experience ],
			'goal'       => self::CHOICES['goal'][ $goal ],
			'course'     => '' === $course ? 'Not sure yet' : $course,
			'question'   => $question,
		);
	}

	private static function limited(): bool {
		$address = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		$key = 'oac_enq_' . md5( $address );
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return false;
	}

	// Only a page of this site; the form sends its own address.
	private static function return_url( $page ): string {
		$fallback = home_url( '/' );
		if ( ! is_string( $page ) || '' === $page || strlen( $page ) > 500 ) {
			return $fallback;
		}
		$url = wp_validate_redirect( esc_url_raw( wp_unslash( $page ) ), '' );
		$home = wp_parse_url( home_url() );
		$parts = wp_parse_url( $url );
		if ( '' === $url || ! is_array( $parts ) || strtolower( $parts['host'] ?? '' ) !== strtolower( $home['host'] ?? '' ) ) {
			return $fallback;
		}
		return strtok( $url, '#' );
	}

	private static function respond( string $result, string $back, bool $ajax ): void {
		$messages = array(
			'sent'    => 'Thank you. Your question has reached our team.',
			'invalid' => 'Please check the highlighted fields and try again.',
			'consent' => 'Please agree to the Privacy Policy to send the form.',
			'limited' => 'You have sent several messages in a short time. Please wait a few minutes, or write to support@onlineastrologyclasses.com.',
			'failed'  => 'We could not save your message. Please try again, or write to support@onlineastrologyclasses.com.',
		);
		$result = isset( $messages[ $result ] ) ? $result : 'failed';
		if ( $ajax ) {
			$payload = array( 'result' => $result, 'message' => $messages[ $result ] );
			'sent' === $result ? wp_send_json_success( $payload ) : wp_send_json_error( $payload, 'limited' === $result ? 429 : 400 );
		}
		wp_safe_redirect( add_query_arg( 'enquiry', $result, $back ) . '#contact', 303 );
		exit;
	}

	// ---------------------------------------------------------------- HighLevel setup

	/**
	 * The saved setup (the flag), or set it up now. Returns the setup or an error code.
	 * $check looks in HighLevel again even when the flag is saved; it still creates only what is missing.
	 */
	public static function schema( bool $check = false ) {
		$location = Config::ids()['location_id'];
		if ( '' === $location ) {
			return 'invalid';
		}
		if ( ! $check && self::saved_schema( $location ) ) {
			return self::saved_schema( $location );
		}
		global $wpdb;
		$lock = 'oac_enquiry_schema_' . md5( $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,10)', $lock ) ) ) {
			return 'conflict';
		}
		try {
			wp_cache_delete( self::SCHEMA_OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			// Another request may have finished the setup while this one waited.
			if ( ! $check && self::saved_schema( $location ) ) {
				return self::saved_schema( $location );
			}
			$object = self::ensure_object( $location );
			if ( ! is_array( $object ) ) {
				return $object;
			}
			$fields = self::ensure_fields( $location );
			if ( true !== $fields ) {
				return $fields;
			}
			$association = self::ensure_association( $location );
			if ( ! is_array( $association ) ) {
				return $association;
			}
			$schema = array(
				'location'       => $location,
				'version'        => self::SCHEMA_VERSION,
				'object_id'      => $object['id'],
				'association_id' => $association['id'],
				'at'             => time(),
			);
			update_option( self::SCHEMA_OPTION, $schema, false );
			return $schema;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function saved_schema( string $location ): ?array {
		$saved = get_option( self::SCHEMA_OPTION );
		return is_array( $saved ) && $location === ( $saved['location'] ?? null )
			&& self::SCHEMA_VERSION === ( $saved['version'] ?? null )
			&& is_string( $saved['association_id'] ?? null ) && '' !== $saved['association_id'] ? $saved : null;
	}

	/** Clear the flag, so the next send checks HighLevel again. */
	public static function forget_schema(): void {
		delete_option( self::SCHEMA_OPTION );
	}

	// Each ensure_ step returns its result (an ID as array( 'id' => … ), or true) or an error code.
	private static function ensure_object( string $location ) {
		$list = GHL_API::enquiry_request( '/objects/?locationId=' . rawurlencode( $location ), 'GET' );
		if ( is_string( $list ) ) {
			return $list;
		}
		foreach ( (array) ( $list->objects ?? array() ) as $object ) {
			if ( self::OBJECT_KEY === ( $object->key ?? null ) ) {
				return self::found( $object );
			}
		}
		$created = GHL_API::enquiry_request( '/objects/', 'POST', array(
			'labels'      => array( 'singular' => 'Enquiry', 'plural' => 'Enquiries' ),
			'key'         => self::OBJECT_KEY,
			'description' => 'Questions sent from the website forms. Created by the OAC Commerce plugin.',
			'locationId'  => $location,
			'primaryDisplayPropertyDetails' => array(
				'key'      => self::OBJECT_KEY . '.name',
				'name'     => 'Name',
				'dataType' => 'TEXT',
			),
		) );
		return is_string( $created ) ? $created : self::found( $created->object ?? $created );
	}

	private static function ensure_fields( string $location ) {
		$existing = GHL_API::enquiry_request( '/custom-fields/object-key/' . rawurlencode( self::OBJECT_KEY ) . '?locationId=' . rawurlencode( $location ), 'GET' );
		if ( is_string( $existing ) ) {
			return $existing;
		}
		$have = array();
		foreach ( (array) ( $existing->fields ?? array() ) as $field ) {
			if ( is_string( $field->fieldKey ?? null ) ) {
				$have[ $field->fieldKey ] = true;
			}
		}
		$missing = array_diff_key( self::FIELDS, array_flip( array_map(
			static fn( $key ) => substr( $key, strlen( self::OBJECT_KEY ) + 1 ),
			array_keys( $have )
		) ) );
		if ( ! $missing ) {
			return true;
		}
		$folder = null;
		foreach ( (array) ( $existing->folders ?? array() ) as $item ) {
			$folder = $folder ?? self::id( $item );
		}
		if ( null === $folder ) {
			$made = GHL_API::enquiry_request( '/custom-fields/folder', 'POST', array(
				'objectKey'  => self::OBJECT_KEY,
				'name'       => 'Enquiry details',
				'locationId' => $location,
			) );
			if ( is_string( $made ) ) {
				return $made;
			}
			$folder = self::id( $made->folder ?? $made );
			if ( null === $folder ) {
				return 'malformed';
			}
		}
		foreach ( $missing as $key => [ $label, $type ] ) {
			$made = GHL_API::enquiry_request( '/custom-fields/', 'POST', array(
				'locationId'  => $location,
				'name'        => $label,
				'dataType'    => $type,
				'fieldKey'    => self::OBJECT_KEY . '.' . $key,
				'objectKey'   => self::OBJECT_KEY,
				'parentId'    => $folder,
				'showInForms' => true,
			) );
			if ( is_string( $made ) ) {
				return $made;
			}
		}
		return true;
	}

	private static function ensure_association( string $location ) {
		$list = GHL_API::enquiry_request( '/associations/?locationId=' . rawurlencode( $location ) . '&skip=0&limit=100', 'GET' );
		if ( is_string( $list ) ) {
			return $list;
		}
		foreach ( (array) ( $list->associations ?? array() ) as $association ) {
			if ( self::ASSOCIATION_KEY === ( $association->key ?? null ) ) {
				return self::found( $association );
			}
		}
		$created = GHL_API::enquiry_request( '/associations/', 'POST', array(
			'locationId'        => $location,
			'key'               => self::ASSOCIATION_KEY,
			'firstObjectLabel'  => 'Enquiry',
			'firstObjectKey'    => self::OBJECT_KEY,
			'secondObjectLabel' => 'Contact',
			'secondObjectKey'   => 'contact',
		) );
		return is_string( $created ) ? $created : self::found( $created->association ?? $created );
	}

	/** @return array|string array( 'id' => … ), or 'malformed' when HighLevel sent no ID. */
	private static function found( $item ) {
		$id = self::id( $item );
		return null === $id ? 'malformed' : array( 'id' => $id );
	}

	private static function id( $item ): ?string {
		if ( ! is_object( $item ) ) {
			return null;
		}
		$id = $item->id ?? $item->_id ?? null;
		return is_string( $id ) && '' !== $id ? $id : null;
	}

	// ---------------------------------------------------------------- Sending

	/** Send one enquiry. Each step is saved, so a retry continues where the last attempt stopped. */
	public static function send( $post_id ): string {
		$post_id = (int) $post_id;
		if ( self::POST_TYPE !== get_post_type( $post_id ) ) {
			return 'missing';
		}
		global $wpdb;
		$lock = 'oac_enquiry_' . $post_id . '_' . md5( $wpdb->options );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return 'conflict';
		}
		try {
			wp_cache_delete( $post_id, 'post_meta' );
			if ( 'sent' === get_post_meta( $post_id, '_oac_ghl_status', true ) ) {
				return 'sent';
			}
			$attempts = (int) get_post_meta( $post_id, '_oac_ghl_attempts', true ) + 1;
			update_post_meta( $post_id, '_oac_ghl_attempts', $attempts );
			$result = self::deliver( $post_id );
			if ( 'sent' === $result ) {
				update_post_meta( $post_id, '_oac_ghl_status', 'sent' );
				delete_post_meta( $post_id, '_oac_ghl_error' );
				return 'sent';
			}
			update_post_meta( $post_id, '_oac_ghl_error', $result );
			if ( $attempts >= self::MAX_ATTEMPTS || in_array( $result, array( 'blocked', 'invalid', 'credential' ), true ) ) {
				// Configuration problems are not retried on a timer; "Send again" or the next setup check retries.
				update_post_meta( $post_id, '_oac_ghl_status', $attempts >= self::MAX_ATTEMPTS ? 'stopped' : 'failed' );
			} else {
				update_post_meta( $post_id, '_oac_ghl_status', 'failed' );
				// 5, 10, 20, 40 minutes … up to 6 hours.
				wp_schedule_single_event( time() + min( 6 * HOUR_IN_SECONDS, 300 * 2 ** ( $attempts - 1 ) ), self::SEND_HOOK, array( $post_id ) );
			}
			return $result;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function deliver( int $post_id ): string {
		$data = get_post_meta( $post_id, '_oac_enquiry', true );
		if ( ! is_array( $data ) || ! is_string( $data['email'] ?? null ) ) {
			return 'invalid';
		}
		$schema = self::schema();
		if ( is_string( $schema ) ) {
			return $schema;
		}
		$location = $schema['location'];

		$contact = get_post_meta( $post_id, '_oac_ghl_contact', true );
		if ( ! is_string( $contact ) || '' === $contact ) {
			$contact = self::contact( $location, $data );
			if ( null === $contact || 0 === strpos( $contact, 'error:' ) ) {
				return null === $contact ? 'malformed' : substr( $contact, 6 );
			}
			update_post_meta( $post_id, '_oac_ghl_contact', $contact );
		}

		$record = get_post_meta( $post_id, '_oac_ghl_record', true );
		if ( ! is_string( $record ) || '' === $record ) {
			$properties = array( 'name' => $data['name'] );
			foreach ( array_keys( self::FIELDS ) as $key ) {
				$value = 'wp_id' === $key ? (string) $post_id : (string) ( $data[ $key ] ?? '' );
				if ( '' !== $value ) {
					$properties[ $key ] = $value;
				}
			}
			$made = GHL_API::enquiry_request( '/objects/' . rawurlencode( self::OBJECT_KEY ) . '/records', 'POST', array(
				'locationId' => $location,
				'properties' => $properties,
			) );
			if ( is_string( $made ) ) {
				if ( in_array( $made, array( 'http_400', 'http_404', 'http_422' ), true ) ) {
					// The object or a field may have been deleted in HighLevel: check the setup on the next try.
					self::forget_schema();
				}
				return $made;
			}
			$record = self::id( $made->record ?? $made );
			if ( null === $record ) {
				return 'malformed';
			}
			update_post_meta( $post_id, '_oac_ghl_record', $record );
		}

		if ( '1' !== get_post_meta( $post_id, '_oac_ghl_linked', true ) ) {
			$linked = GHL_API::enquiry_request( '/associations/relations', 'POST', array(
				'locationId'     => $location,
				'associationId'  => $schema['association_id'],
				'firstRecordId'  => $record,
				'secondRecordId' => $contact,
			) );
			if ( is_string( $linked ) ) {
				if ( in_array( $linked, array( 'http_400', 'http_404' ), true ) ) {
					self::forget_schema();
				}
				return $linked;
			}
			update_post_meta( $post_id, '_oac_ghl_linked', '1' );
		}
		return 'sent';
	}

	/**
	 * An existing contact with this email is used as it is. Otherwise a new contact gets only
	 * name, email and phone. Returns the contact ID, 'error:<code>' or null.
	 */
	private static function contact( string $location, array $data ): ?string {
		$found = GHL_API::enquiry_request( '/contacts/search/duplicate?locationId=' . rawurlencode( $location ) . '&email=' . rawurlencode( $data['email'] ), 'GET' );
		if ( is_string( $found ) ) {
			return 'error:' . $found;
		}
		if ( isset( $found->contact ) && is_object( $found->contact ) ) {
			return self::id( $found->contact );
		}
		$body = array( 'locationId' => $location, 'name' => $data['name'], 'email' => $data['email'] );
		$phone = preg_replace( '/[^0-9+]/', '', (string) ( $data['whatsapp'] ?? '' ) );
		if ( preg_match( '/^\+?[0-9]{8,15}$/D', $phone ) ) {
			$body['phone'] = $phone;
		}
		$made = GHL_API::enquiry_request( '/contacts/', 'POST', $body );
		if ( 'http_400' === $made && isset( $body['phone'] ) ) {
			// HighLevel refuses some numbers, or the number belongs to another contact: keep the email only.
			unset( $body['phone'] );
			$made = GHL_API::enquiry_request( '/contacts/', 'POST', $body );
		}
		if ( is_string( $made ) ) {
			return 'error:' . $made;
		}
		return self::id( $made->contact ?? $made );
	}

	/** Hourly safety net: send what is waiting and has no send scheduled. */
	public static function sweep(): void {
		$ids = get_posts( array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => 20,
			'date_query'     => array( array( 'before' => '15 minutes ago', 'after' => '30 days ago' ) ),
			'meta_query'     => array( array( 'key' => '_oac_ghl_status', 'value' => array( 'pending', 'failed' ), 'compare' => 'IN' ) ),
			'no_found_rows'  => true,
		) );
		foreach ( $ids as $id ) {
			if ( ! wp_next_scheduled( self::SEND_HOOK, array( (int) $id ) ) ) {
				self::send( $id );
			}
		}
	}

	// ---------------------------------------------------------------- WP Admin

	public static function admin_setup(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'oac_enquiry_setup' );
		$result = self::schema( true );
		set_transient( 'oac_enquiry_notice_' . get_current_user_id(), is_array( $result ) ? 'setup_ok' : 'setup_' . $result, 60 );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . self::POST_TYPE ) );
		exit;
	}

	public static function admin_retry(): void {
		$id = (int) ( $_GET['post'] ?? 0 );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Access denied.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'oac_enquiry_retry_' . $id );
		if ( self::POST_TYPE === get_post_type( $id ) && 'sent' !== get_post_meta( $id, '_oac_ghl_status', true ) ) {
			update_post_meta( $id, '_oac_ghl_attempts', 0 );
			$result = self::send( $id );
			set_transient( 'oac_enquiry_notice_' . get_current_user_id(), 'sent' === $result ? 'retry_ok' : 'retry_' . $result, 60 );
		}
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'edit.php?post_type=' . self::POST_TYPE ) );
		exit;
	}

	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::POST_TYPE !== $screen->post_type || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key = 'oac_enquiry_notice_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( is_string( $flash ) ) {
			delete_transient( $key );
			$ok = in_array( $flash, array( 'setup_ok', 'retry_ok' ), true );
			$text = array( 'setup_ok' => 'The Enquiry object is ready in HighLevel.', 'retry_ok' => 'The enquiry was sent to HighLevel.' )[ $flash ]
				?? 'HighLevel did not accept the request: ' . self::error_text( preg_replace( '/^(setup|retry)_/', '', $flash ) );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $ok ? 'success' : 'error', esc_html( $text ) );
		}
		if ( 'edit' !== $screen->base ) {
			return;
		}
		$location = Config::ids()['location_id'];
		$saved = '' === $location ? null : self::saved_schema( $location );
		$button = sprintf(
			'<a class="button" href="%s">%s</a>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=oac_enquiry_setup' ), 'oac_enquiry_setup' ) ),
			$saved ? 'Check HighLevel again' : 'Set up the Enquiry object in HighLevel'
		);
		$text = $saved
			? sprintf( 'Enquiries go to the HighLevel custom object "Enquiry" (set up %s).', esc_html( wp_date( get_option( 'date_format' ), (int) $saved['at'] ) ) )
			: 'The Enquiry object is not set up yet. It is created with the first enquiry, or now with this button. Enquiries are kept here meanwhile.';
		printf( '<div class="notice notice-%s"><p>%s %s</p></div>', $saved ? 'info' : 'warning', $text, $button ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts above.
	}

	private static function error_text( string $code ): string {
		if ( preg_match( '/^http_(\d+)$/D', $code, $match ) ) {
			return in_array( $match[1], array( '401', '403' ), true )
				? 'access denied (' . $match[1] . '). Give the private integration the Objects, Custom Fields, Associations and Contacts scopes.'
				: 'error ' . $match[1] . '.';
		}
		return array(
			'blocked'    => 'this site cannot reach HighLevel here (it needs HTTPS in a production or staging environment).',
			'invalid'    => 'save the location ID under OAC Commerce → Settings first.',
			'credential' => 'the server credential OAC_GHL_TOKEN is missing or invalid.',
			'conflict'   => 'another setup is running. Try again in a minute.',
		)[ $code ] ?? Operations::message( $code );
	}

	public static function columns( array $columns ): array {
		return array(
			'cb'           => $columns['cb'] ?? '',
			'title'        => 'From',
			'oac_course'   => 'Course',
			'oac_question' => 'Question',
			'oac_ghl'      => 'HighLevel',
			'date'         => 'Received',
		);
	}

	public static function column( string $column, int $post_id ): void {
		$data = get_post_meta( $post_id, '_oac_enquiry', true );
		$data = is_array( $data ) ? $data : array();
		if ( 'oac_course' === $column ) {
			echo esc_html( $data['course'] ?? '' );
		} elseif ( 'oac_question' === $column ) {
			echo esc_html( wp_trim_words( $data['question'] ?? '', 14 ) );
		} elseif ( 'oac_ghl' === $column ) {
			echo esc_html( self::status_text( $post_id ) );
		}
	}

	private static function status_text( int $post_id ): string {
		$status = (string) get_post_meta( $post_id, '_oac_ghl_status', true );
		$text = self::STATUS_LABELS[ $status ] ?? 'Unknown';
		$error = (string) get_post_meta( $post_id, '_oac_ghl_error', true );
		return 'sent' !== $status && '' !== $error ? $text . ': ' . self::error_text( $error ) : $text;
	}

	public static function row_actions( array $actions, $post ): array {
		if ( self::POST_TYPE !== $post->post_type ) {
			return $actions;
		}
		unset( $actions['inline hide-if-no-js'] );
		if ( 'sent' !== get_post_meta( $post->ID, '_oac_ghl_status', true ) ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=oac_enquiry_retry&post=' . $post->ID ), 'oac_enquiry_retry_' . $post->ID );
			$actions['oac_retry'] = '<a href="' . esc_url( $url ) . '">Send to HighLevel now</a>';
		}
		return $actions;
	}

	public static function meta_box(): void {
		remove_meta_box( 'submitdiv', self::POST_TYPE, 'side' );
		add_meta_box( 'oac-enquiry', 'Enquiry', array( self::class, 'render_box' ), self::POST_TYPE, 'normal', 'high' );
	}

	public static function render_box( $post ): void {
		$data = get_post_meta( $post->ID, '_oac_enquiry', true );
		$data = is_array( $data ) ? $data : array();
		$rows = array( 'name' => 'Name' ) + array_map( static fn( $field ) => $field[0], array_diff_key( self::FIELDS, array( 'wp_id' => 1, 'submitted_at' => 1 ) ) );
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $key => $label ) {
			printf( '<tr><th scope="row" style="width:12em">%s</th><td>%s</td></tr>', esc_html( $label ), nl2br( esc_html( (string) ( $data[ $key ] ?? '' ) ) ) );
		}
		printf( '<tr><th scope="row">HighLevel</th><td>%s</td></tr>', esc_html( self::status_text( $post->ID ) ) );
		echo '</tbody></table>';
	}
}
