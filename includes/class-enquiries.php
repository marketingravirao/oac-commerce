<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Website enquiries: the "Ask a question" forms on the home page, the course pages and the Contact page.
 *
 * Each submission is saved in WordPress first (post type oac_enquiry, shown under
 * OAC Commerce → Enquiries), then sent to HighLevel in the background as one record of the
 * custom object "Enquiry". The record is linked to a contact that holds only name, email and
 * phone: the answers stay on the record, never on the contact. An existing contact is reused
 * as it is and never changed.
 *
 * The Enquiry object, its fields and its link to contacts are set up once per location. The code
 * first looks for them in HighLevel and creates only what is missing, then saves what it found in
 * the option oac_enquiry_schema. That option is the flag: while it matches the location and
 * SCHEMA_VERSION, nothing is looked up or created again. A database lock stops two requests from
 * setting up at the same time.
 *
 * An enquiry that is not in HighLevel is sent again until it is: after 5, 10, 20 … minutes, then
 * every 6 hours, with an hourly sweep as a safety net. Each step is saved, so a retry continues
 * where the last attempt stopped.
 *
 * Each enquiry is also emailed, as it arrives, to the addresses set on the Enquiries page (by
 * default support@onlineastrologyclasses.com), with Reply-To set to the sender. An email that
 * fails is tried again by the hourly sweep, up to EMAIL_TRIES times.
 */
final class Enquiries {
	public const POST_TYPE = 'oac_enquiry';
	public const ACTION = 'oac_enquiry';
	public const OBJECT_KEY = 'custom_objects.enquiry';
	public const ASSOCIATION_KEY = 'enquiry_contact';
	private const SCHEMA_OPTION = 'oac_enquiry_schema';
	// Raise when FIELDS changes, so the next send adds the new fields in HighLevel.
	private const SCHEMA_VERSION = 2; // 2: form and topic.
	private const SEND_HOOK = 'oac_enquiry_send';
	private const SWEEP_HOOK = 'oac_enquiry_sweep';
	private const MAX_DELAY = 6 * 3600;
	private const RATE_LIMIT = 5; // Submissions per address in RATE_WINDOW.
	private const RATE_WINDOW = 600;
	private const LIST_LIMIT = 500;
	private const EMAIL_OPTION = 'oac_enquiry_email';
	private const EMAIL_DEFAULT = 'support@onlineastrologyclasses.com';
	private const EMAIL_MAX = 5; // Addresses.
	private const EMAIL_TRIES = 10;

	// Fields of the Enquiry object besides its primary field, name. Keys are HighLevel field keys.
	private const FIELDS = array(
		'email'        => array( 'Email', 'TEXT' ),
		'whatsapp'     => array( 'WhatsApp', 'TEXT' ),
		'country'      => array( 'Country', 'TEXT' ),
		'form'         => array( 'Form', 'TEXT' ),
		'topic'        => array( 'Question is about', 'TEXT' ),
		'experience'   => array( 'Experience with Jyotisha', 'TEXT' ),
		'goal'         => array( 'Goal', 'TEXT' ),
		'course'       => array( 'Course', 'TEXT' ),
		'question'     => array( 'Question', 'LARGE_TEXT' ),
		'page'         => array( 'Sent from page', 'TEXT' ),
		'submitted_at' => array( 'Submitted at', 'TEXT' ),
		'wp_id'        => array( 'WordPress enquiry ID', 'TEXT' ),
	);

	private const CHOICES = array(
		// The form each enquiry came from (the theme's hidden field oac_form).
		'form' => array(
			'home'    => 'Home page',
			'course'  => 'Course page',
			'contact' => 'Contact page',
		),
		'topic' => array(
			'course'       => 'Choosing a course',
			'certificate'  => 'Certificate or diploma',
			'organisation' => 'Learning for an organisation',
			'purchase'     => 'A course I have bought',
			'other'        => 'Something else',
		),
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

	// The step each attempt reached, for the error shown in WP Admin.
	private const STEPS = array(
		'setup'   => 'Setting up the Enquiry object',
		'contact' => 'Finding or creating the contact',
		'record'  => 'Creating the Enquiry record',
		'link'    => 'Linking the record to the contact',
	);

	public static function register(): void {
		register_post_type( self::POST_TYPE, array(
			'labels'       => array( 'name' => 'Enquiries', 'singular_name' => 'Enquiry' ),
			'public'       => false,
			'show_ui'      => false, // Shown by the OAC Commerce → Enquiries page.
			'show_in_rest' => false,
			'rewrite'      => false,
			'query_var'    => false,
		) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'submit' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'submit' ) );
		add_action( self::SEND_HOOK, array( self::class, 'send' ) );
		add_action( self::SWEEP_HOOK, array( self::class, 'sweep' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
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
		self::notify( (int) $id );
		self::queue( (int) $id, 0 );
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
		// Which form sent it. Pages cached from before the field existed send none.
		$form = $input['oac_form'] ?? null;
		// Only the Contact form asks for the topic, and there the question is required.
		$topic = $input['topic'] ?? null;
		if ( null === $name || '' === $name || '' === $email || ! is_email( $email ) || strlen( $email ) > 254
			|| null === $whatsapp || ( '' !== $whatsapp && ! preg_match( '/^\+?[0-9()\-.\s]{6,30}$/D', $whatsapp ) )
			|| null === $country || null === $course || mb_strlen( $question ) > 3000
			|| ! is_string( $experience ) || ! isset( self::CHOICES['experience'][ $experience ] )
			|| ! is_string( $goal ) || ! isset( self::CHOICES['goal'][ $goal ] )
			|| ( null !== $form && ( ! is_string( $form ) || ! isset( self::CHOICES['form'][ $form ] ) ) )
			|| ( null !== $topic && ( ! is_string( $topic ) || ! isset( self::CHOICES['topic'][ $topic ] ) ) )
			|| ( ( 'contact' === $form || null !== $topic ) && '' === trim( $question ) ) ) {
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
			'form'       => null === $form ? '' : self::CHOICES['form'][ $form ],
			'topic'      => null === $topic ? '' : self::CHOICES['topic'][ $topic ],
			'experience' => self::CHOICES['experience'][ $experience ],
			'goal'       => self::CHOICES['goal'][ $goal ],
			'course'     => '' === $course ? 'Other' : $course,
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
				$have[ substr( $field->fieldKey, strlen( self::OBJECT_KEY ) + 1 ) ] = true;
			}
		}
		$missing = array_diff_key( self::FIELDS, $have );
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

	/** Schedule a send in $delay seconds, unless one is already waiting. */
	private static function queue( int $post_id, int $delay ): void {
		if ( ! wp_next_scheduled( self::SEND_HOOK, array( $post_id ) ) ) {
			wp_schedule_single_event( time() + $delay, self::SEND_HOOK, array( $post_id ) );
		}
		if ( 0 === $delay && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/** Send one enquiry. Anything short of success is tried again later. */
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
			update_post_meta( $post_id, '_oac_ghl_tried_at', time() );
			$step = 'setup';
			$result = self::deliver( $post_id, $step );
			if ( 'sent' === $result ) {
				update_post_meta( $post_id, '_oac_ghl_status', 'sent' );
				foreach ( array( '_oac_ghl_error', '_oac_ghl_error_detail', '_oac_ghl_error_step' ) as $key ) {
					delete_post_meta( $post_id, $key );
				}
				return 'sent';
			}
			update_post_meta( $post_id, '_oac_ghl_status', 'failed' );
			update_post_meta( $post_id, '_oac_ghl_error', $result );
			update_post_meta( $post_id, '_oac_ghl_error_step', $step );
			update_post_meta( $post_id, '_oac_ghl_error_detail', GHL_API::$enquiry_error );
			// 5, 10, 20, 40 minutes … then every 6 hours, until it is in HighLevel.
			self::queue( $post_id, (int) min( self::MAX_DELAY, 300 * 2 ** min( 10, $attempts - 1 ) ) );
			return $result;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function deliver( int $post_id, string &$step ): string {
		$data = get_post_meta( $post_id, '_oac_enquiry', true );
		if ( ! is_array( $data ) || ! is_string( $data['email'] ?? null ) ) {
			return 'invalid';
		}
		GHL_API::$enquiry_error = '';
		$schema = self::schema();
		if ( is_string( $schema ) ) {
			return $schema;
		}
		$location = $schema['location'];

		$step = 'contact';
		$contact = get_post_meta( $post_id, '_oac_ghl_contact', true );
		if ( ! is_string( $contact ) || '' === $contact ) {
			$contact = self::contact( $location, $data );
			if ( null === $contact || 0 === strpos( $contact, 'error:' ) ) {
				return null === $contact ? 'malformed' : substr( $contact, 6 );
			}
			update_post_meta( $post_id, '_oac_ghl_contact', $contact );
		}

		$step = 'record';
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

		$step = 'link';
		if ( '1' !== get_post_meta( $post_id, '_oac_ghl_linked', true ) ) {
			// HighLevel may keep the association with the contact as its first side. The order that
			// works is saved with the setup, so only the first link ever needs the second try.
			$contact_first = ! empty( $schema['contact_first'] );
			$link = static function ( bool $contact_first ) use ( $location, $schema, $record, $contact ) {
				return GHL_API::enquiry_request( '/associations/relations', 'POST', array(
					'locationId'     => $location,
					'associationId'  => $schema['association_id'],
					'firstRecordId'  => $contact_first ? $contact : $record,
					'secondRecordId' => $contact_first ? $record : $contact,
				) );
			};
			$linked = $link( $contact_first );
			if ( 'http_422' === $linked && preg_match( '/invalid record id/i', GHL_API::$enquiry_error ) ) {
				$first_error = GHL_API::$enquiry_error;
				$linked = $link( ! $contact_first );
				if ( ! is_string( $linked ) ) {
					$schema['contact_first'] = ! $contact_first;
					update_option( self::SCHEMA_OPTION, $schema, false );
				} elseif ( '' === GHL_API::$enquiry_error ) {
					GHL_API::$enquiry_error = $first_error;
				}
			}
			// The link may exist from an earlier attempt whose answer was lost.
			$exists = is_string( $linked ) && in_array( $linked, array( 'http_400', 'http_409', 'http_422' ), true )
				&& preg_match( '/already\s+(exists|associated|linked)|duplicate/i', GHL_API::$enquiry_error );
			if ( is_string( $linked ) && ! $exists ) {
				if ( 'http_404' === $linked ) {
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

	/** IDs of enquiries not in HighLevel yet, newest first. */
	private static function unsent( int $limit, bool $older = false ): array {
		$query = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => $limit,
			'meta_query'     => array( array( 'key' => '_oac_ghl_status', 'value' => 'sent', 'compare' => '!=' ) ),
			'no_found_rows'  => true,
		);
		if ( $older ) {
			$query['date_query'] = array( array( 'before' => '15 minutes ago' ) );
		}
		return array_map( 'intval', get_posts( $query ) );
	}

	/** Hourly safety net: anything not in HighLevel and with no send waiting is sent now; failed emails are sent again. */
	public static function sweep(): void {
		foreach ( self::unsent( 20, true ) as $id ) {
			if ( ! wp_next_scheduled( self::SEND_HOOK, array( $id ) ) ) {
				self::send( $id );
			}
		}
		$failed = get_posts( array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => 20,
			'meta_query'     => array( array( 'key' => '_oac_email_sent', 'value' => '0' ) ),
			'no_found_rows'  => true,
		) );
		foreach ( $failed as $id ) {
			if ( (int) get_post_meta( (int) $id, '_oac_email_tries', true ) < self::EMAIL_TRIES ) {
				self::notify( (int) $id );
			}
		}
	}

	// ---------------------------------------------------------------- Email

	/** Where enquiries are emailed: the saved addresses, or support@ until any are saved. */
	public static function recipients(): array {
		$saved = get_option( self::EMAIL_OPTION, null );
		$list = is_string( $saved ) ? self::parse_recipients( $saved ) : null;
		return $list ?: array( self::EMAIL_DEFAULT );
	}

	/** @return array|null The addresses in "a@x.com, b@y.com", or null if any is invalid or there are none or too many. */
	public static function parse_recipients( string $value ): ?array {
		$list = array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/[,;\s]+/', $value ) ) ) ) );
		if ( ! $list || count( $list ) > self::EMAIL_MAX ) {
			return null;
		}
		foreach ( $list as $address ) {
			if ( ! is_email( $address ) || sanitize_email( $address ) !== $address ) {
				return null;
			}
		}
		return $list;
	}

	public static function save_recipients( string $value ): bool {
		$list = self::parse_recipients( $value );
		if ( null === $list ) {
			return false;
		}
		update_option( self::EMAIL_OPTION, implode( ', ', $list ), false );
		return true;
	}

	/**
	 * The email for one enquiry: array( subject, HTML body, headers, plain-text body ), or null.
	 * The HTML uses tables and inline styles only, so it holds together in Gmail and Outlook.
	 */
	public static function message( int $post_id ): ?array {
		$data = get_post_meta( $post_id, '_oac_enquiry', true );
		if ( ! is_array( $data ) || ! is_string( $data['email'] ?? null ) || ! is_email( $data['email'] ) ) {
			return null;
		}
		$name = (string) ( $data['name'] ?? '' );
		$email = $data['email'];
		$form = (string) ( $data['form'] ?? '' );
		$question = trim( (string) ( $data['question'] ?? '' ) );
		$admin = admin_url( 'admin.php?page=oac-enquiries' );
		// The team works in India time; the site clock is UTC.
		$time = strtotime( (string) ( $data['submitted_at'] ?? '' ) );
		$received = $time ? ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( new \DateTimeZone( 'Asia/Kolkata' ) )->format( 'j F Y, g:i A' ) . ' IST' : '';
		$phone = preg_replace( '/\D/', '', (string) ( $data['whatsapp'] ?? '' ) );

		// Rows of the details table: label => array( text, link or '' ).
		$rows = array( 'Email' => array( $email, 'mailto:' . $email ) );
		foreach ( self::FIELDS as $key => [ $label ] ) {
			$value = (string) ( $data[ $key ] ?? '' );
			if ( '' === $value || in_array( $key, array( 'email', 'form', 'question', 'submitted_at', 'wp_id' ), true ) ) {
				continue;
			}
			$link = 'whatsapp' === $key && '' !== $phone ? 'https://wa.me/' . $phone : ( 'page' === $key ? $value : '' );
			$rows[ $label ] = array( $value, $link );
		}
		if ( '' !== $received ) {
			$rows['Received'] = array( $received, '' );
		}

		$text = "A new enquiry from the website.\n\nName: " . $name . ( '' === $form ? '' : "\nForm: " . $form );
		foreach ( $rows as $label => [ $value ] ) {
			$text .= "\n" . $label . ': ' . $value;
		}
		$text .= "\n\nQuestion:\n" . ( '' === $question ? '(none)' : $question )
			. "\n\nReply to this email to answer " . $name . ' at ' . $email . '.'
			. "\nAll enquiries: " . $admin . "\n";

		$font = "font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;";
		$serif = 'font-family:Georgia,\'Times New Roman\',serif;';
		$link_style = 'color:#111833;text-decoration:underline;text-decoration-color:#B08A45;';
		$cells = '';
		foreach ( $rows as $label => [ $value, $link ] ) {
			$shown = '' === $link ? esc_html( $value ) : '<a href="' . esc_url( $link ) . '" style="' . $link_style . '">' . esc_html( $value ) . '</a>';
			$cells .= '<tr>'
				. '<td style="' . $font . 'padding:11px 16px;border-bottom:1px solid #EAE4D8;width:38%;vertical-align:top;font-size:13px;color:#6B6E80;">' . esc_html( $label ) . '</td>'
				. '<td style="' . $font . 'padding:11px 16px;border-bottom:1px solid #EAE4D8;vertical-align:top;font-size:15px;color:#111833;word-break:break-word;">' . $shown . '</td>'
				. '</tr>';
		}
		$button = static function ( $href, $label, $dark ) use ( $font ) {
			// Inline blocks, so the buttons wrap onto a new line on a narrow phone.
			return '<a href="' . esc_url( $href ) . '" style="' . $font . 'display:inline-block;margin:0 8px 10px 0;padding:12px 20px;border:1px solid #B08A45;border-radius:2px;font-size:14px;font-weight:600;white-space:nowrap;text-decoration:none;'
				. ( $dark ? 'background:#111833;color:#ECE8E1;' : 'background:#FFFFFF;color:#111833;' ) . '">' . esc_html( $label ) . '</a> ';
		};
		$subject = 'Website enquiry' . ( '' === $form ? '' : ' (' . $form . ')' ) . ': ' . $name;
		$html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width"><title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#ECE8E1;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ECE8E1;"><tr><td align="center" style="padding:24px 8px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:620px;background:#FFFFFF;border:1px solid #B08A45;">'
			// Header: night blue with the sender and the form.
			. '<tr><td style="background:#111833;padding:24px 22px 20px;">'
			. '<div style="' . $font . 'font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#D7B46C;">Website enquiry' . ( '' === $form ? '' : ' &middot; ' . esc_html( $form ) ) . '</div>'
			. '<div style="' . $serif . 'font-size:28px;line-height:1.2;color:#ECE8E1;padding-top:8px;">' . esc_html( $name ) . '</div>'
			. ( '' === $received ? '' : '<div style="' . $font . 'font-size:13px;color:#C9C6CF;padding-top:6px;">' . esc_html( $received ) . '</div>' )
			. '</td></tr>'
			. '<tr><td style="height:4px;line-height:4px;font-size:0;background:#B08A45;">&nbsp;</td></tr>'
			// The question first: it is what the team answers.
			. '<tr><td style="padding:24px 22px 6px;">'
			. '<div style="' . $font . 'font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#7A5A26;padding-bottom:10px;">Question</div>'
			. '<div style="' . $font . 'background:#F6F2EA;border-left:3px solid #B08A45;padding:16px 18px;font-size:15px;line-height:1.6;color:#111833;">'
			. ( '' === $question ? '<span style="color:#6B6E80;">No question written.</span>' : nl2br( esc_html( $question ) ) ) . '</div>'
			. '</td></tr>'
			// Details.
			. '<tr><td style="padding:20px 22px 6px;">'
			. '<div style="' . $font . 'font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#7A5A26;padding-bottom:10px;">Details</div>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #EAE4D8;border-bottom:0;">' . $cells . '</table>'
			. '</td></tr>'
			// Actions.
			. '<tr><td style="padding:20px 22px 6px;">'
			. $button( 'mailto:' . $email . '?subject=' . rawurlencode( 'Re: Your enquiry to Online Astrology Classes' ), 'Reply by email', true )
			. ( '' === $phone ? '' : $button( 'https://wa.me/' . $phone, 'Open WhatsApp', false ) )
			. $button( $admin, 'All enquiries', false )
			. '</td></tr>'
			. '<tr><td style="' . $font . 'padding:8px 22px 24px;font-size:12.5px;line-height:1.6;color:#6B6E80;">Pressing Reply answers ' . esc_html( $name ) . ' at ' . esc_html( $email ) . '. This enquiry is also saved in WordPress and in HighLevel.</td></tr>'
			. '</table>'
			. '<div style="' . $font . 'font-size:12px;color:#6B6E80;padding-top:14px;">Online Astrology Classes</div>'
			. '</td></tr></table></body></html>';

		return array(
			$subject,
			$html,
			array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . $email ),
			$text,
		);
	}

	/** Email one enquiry to the recipients, once. A failure is marked for the hourly sweep. */
	public static function notify( int $post_id ): bool {
		if ( '1' === get_post_meta( $post_id, '_oac_email_sent', true ) ) {
			return true;
		}
		$message = self::message( $post_id );
		if ( null === $message ) {
			return false;
		}
		update_post_meta( $post_id, '_oac_email_tries', (int) get_post_meta( $post_id, '_oac_email_tries', true ) + 1 );
		[ $subject, $html, $headers, $text ] = $message;
		// The plain-text version goes along for mail apps that do not show HTML.
		$alt = static function ( $mailer ) use ( $text ) {
			$mailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		};
		add_action( 'phpmailer_init', $alt );
		try {
			$sent = (bool) wp_mail( self::recipients(), $subject, $html, $headers );
		} finally {
			remove_action( 'phpmailer_init', $alt );
		}
		update_post_meta( $post_id, '_oac_email_sent', $sent ? '1' : '0' );
		return $sent;
	}

	// ---------------------------------------------------------------- WP Admin (REST for the React page)

	public static function routes(): void {
		$routes = array(
			'enquiries'       => array( 'GET', 'list' ),
			'enquiries/retry' => array( 'POST', 'retry' ),
			'enquiries/setup' => array( 'POST', 'setup' ),
			'enquiries/email' => array( 'POST', 'email' ),
			'enquiries/delete' => array( 'POST', 'delete' ),
		);
		foreach ( $routes as $path => [ $method, $callback ] ) {
			register_rest_route( Rest::NS, '/' . $path, array(
				'methods'             => $method,
				'permission_callback' => array( Rest::class, 'permission' ),
				'callback'            => array( self::class, 'rest_' . $callback ),
			) );
		}
	}

	private static function rest_error( string $code, string $message, int $status ) {
		return new \WP_Error( 'oac_' . $code, $message, array( 'status' => $status ) );
	}

	public static function rest_list(): array {
		$location = Config::ids()['location_id'];
		$saved = '' === $location ? null : self::saved_schema( $location );
		$posts = get_posts( array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'any',
			'posts_per_page' => self::LIST_LIMIT,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		) );
		$rows = array_map( array( self::class, 'row' ), $posts );
		return array(
			'revision' => Operations::revision(),
			'status'   => Operations::diagnostics( Catalogue::read() ),
			'setup'    => array(
				'ready'    => null !== $saved,
				'at'       => $saved['at'] ?? null,
				'location' => '' !== $location,
				'object'   => self::OBJECT_KEY,
			),
			'email'    => implode( ', ', self::recipients() ),
			'rows'     => $rows,
			'limited'  => count( $rows ) >= self::LIST_LIMIT,
		);
	}

	private static function row( $post ): array {
		$id = (int) $post->ID;
		$data = get_post_meta( $id, '_oac_enquiry', true );
		$data = is_array( $data ) ? $data : array();
		$status = (string) get_post_meta( $id, '_oac_ghl_status', true );
		$sent = 'sent' === $status;
		$error = $sent ? '' : (string) get_post_meta( $id, '_oac_ghl_error', true );
		$step = (string) get_post_meta( $id, '_oac_ghl_error_step', true );
		$next = $sent ? false : wp_next_scheduled( self::SEND_HOOK, array( $id ) );
		return array(
			'id'       => $id,
			'received' => (int) get_post_time( 'U', true, $post ),
			'fields'   => array_intersect_key( $data, array( 'name' => 1 ) + self::FIELDS ),
			'sent'     => $sent,
			'state'    => $sent ? 'sent' : ( '' === $error ? 'waiting' : 'failed' ),
			'attempts' => (int) get_post_meta( $id, '_oac_ghl_attempts', true ),
			'triedAt'  => (int) get_post_meta( $id, '_oac_ghl_tried_at', true ) ?: null,
			'nextAt'   => $next ?: null,
			'error'    => '' === $error ? null : array(
				'step'    => self::STEPS[ $step ] ?? '',
				'message' => self::error_text( $error ),
				'detail'  => (string) get_post_meta( $id, '_oac_ghl_error_detail', true ),
			),
			'record'   => (string) get_post_meta( $id, '_oac_ghl_record', true ) ?: null,
			'contact'  => (string) get_post_meta( $id, '_oac_ghl_contact', true ) ?: null,
			// '1' sent, '0' failed (tried again hourly), '' from before emails were sent.
			'emailed'  => (string) get_post_meta( $id, '_oac_email_sent', true ),
		);
	}

	/** Send one enquiry now (body id), or queue every enquiry not in HighLevel yet. */
	public static function rest_retry( $request ) {
		$body = $request->get_json_params();
		$id = is_array( $body ) ? ( $body['id'] ?? null ) : null;
		if ( null === $id ) {
			$ids = self::unsent( 100 );
			foreach ( $ids as $one ) {
				wp_clear_scheduled_hook( self::SEND_HOOK, array( $one ) );
				self::queue( $one, 0 );
			}
			return array( 'result' => 'queued', 'count' => count( $ids ) );
		}
		if ( ! is_int( $id ) || self::POST_TYPE !== get_post_type( $id ) ) {
			return self::rest_error( 'invalid', 'This enquiry no longer exists.', 404 );
		}
		wp_clear_scheduled_hook( self::SEND_HOOK, array( $id ) );
		$result = self::send( $id );
		if ( 'sent' === $result ) {
			return array( 'result' => 'sent' );
		}
		$detail = GHL_API::$enquiry_error;
		return self::rest_error( 'not_sent', 'Not sent: ' . self::error_text( $result ) . ( '' === $detail ? '' : ' HighLevel says: ' . $detail ) . ' It will be tried again automatically.', 502 );
	}

	/**
	 * Delete enquiries from WordPress for good (body ids: [1, 2, …]). A send to HighLevel still
	 * waiting is cancelled; records already in HighLevel are not touched.
	 */
	public static function rest_delete( $request ) {
		$body = $request->get_json_params();
		$ids = is_array( $body ) && is_array( $body['ids'] ?? null ) ? $body['ids'] : array();
		$ids = array_values( array_unique( array_filter( $ids, static fn( $id ) => is_int( $id ) && $id > 0 ) ) );
		if ( ! $ids || count( $ids ) > self::LIST_LIMIT ) {
			return self::rest_error( 'invalid', 'Choose the enquiries to delete.', 400 );
		}
		$deleted = 0;
		foreach ( $ids as $id ) {
			if ( self::POST_TYPE !== get_post_type( $id ) ) {
				continue;
			}
			wp_clear_scheduled_hook( self::SEND_HOOK, array( $id ) );
			if ( wp_delete_post( $id, true ) ) {
				++$deleted;
			}
		}
		return array( 'result' => 'deleted', 'count' => $deleted );
	}

	/** Save where enquiries are emailed (body to: "a@x.com, b@y.com"). */
	public static function rest_email( $request ) {
		$body = $request->get_json_params();
		$to = is_array( $body ) && is_string( $body['to'] ?? null ) ? $body['to'] : '';
		if ( ! self::save_recipients( $to ) ) {
			return self::rest_error( 'invalid', 'Enter one to ' . self::EMAIL_MAX . ' valid email addresses, separated by commas.', 400 );
		}
		return array( 'result' => 'saved' );
	}

	public static function rest_setup() {
		$result = self::schema( true );
		if ( is_array( $result ) ) {
			return array( 'result' => 'ready' );
		}
		$detail = GHL_API::$enquiry_error;
		return self::rest_error( 'setup', 'Setup failed: ' . self::error_text( $result ) . ( '' === $detail ? '' : ' HighLevel says: ' . $detail ), 502 );
	}

	private static function error_text( string $code ): string {
		if ( preg_match( '/^http_(\d+)$/D', $code, $match ) ) {
			$texts = array(
				'400' => 'HighLevel refused the request as invalid (400).',
				'401' => 'HighLevel refused the token (401). Check OAC_GHL_TOKEN.',
				'403' => 'Access denied (403). Give the private integration the Objects, Custom Fields, Associations and Contacts scopes.',
				'404' => 'HighLevel could not find something it needs (404). The setup is checked again on the next try.',
				'422' => 'HighLevel could not accept the data (422).',
				'429' => 'HighLevel rate limit reached (429).',
			);
			return $texts[ $match[1] ] ?? ( (int) $match[1] >= 500 ? 'HighLevel is temporarily unavailable (' . $match[1] . ').' : 'HighLevel error ' . $match[1] . '.' );
		}
		return array(
			'blocked'    => 'This site cannot reach HighLevel here (it needs HTTPS in a production or staging environment).',
			'invalid'    => 'Save the location ID under OAC Commerce → Settings.',
			'credential' => 'The server credential OAC_GHL_TOKEN is missing or invalid.',
			'conflict'   => 'Another send or setup was running. It is tried again shortly.',
		)[ $code ] ?? Operations::message( $code );
	}
}
