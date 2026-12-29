<?php
namespace OAC\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Student details collected once after the first email sign-in and required before checkout.
 */
final class Profile {
	/** Raise this when the Terms or Privacy Policy change; students then accept again at their next checkout. */
	public const TERMS_VERSION = '2026-12-29';

	private const PHONE = 'oac_phone';
	private const COUNTRY = 'oac_country';
	private const REGION = 'oac_region';
	private const TERMS = 'oac_terms_version';
	private const TERMS_AT = 'oac_terms_accepted_at';
	private const MARKETING = 'oac_marketing_consent';
	private const MARKETING_AT = 'oac_marketing_consent_at';

	public static function get( int $user_id ): array {
		$user = get_userdata( $user_id );
		$country = (string) get_user_meta( $user_id, self::COUNTRY, true );
		return array(
			'name' => trim( (string) ( $user->first_name ?? '' ) ),
			'phone' => (string) get_user_meta( $user_id, self::PHONE, true ),
			'country' => isset( self::countries()[ $country ] ) ? $country : '',
			'region' => (string) get_user_meta( $user_id, self::REGION, true ),
			'terms' => self::TERMS_VERSION === (string) get_user_meta( $user_id, self::TERMS, true ),
			'marketing' => '1' === (string) get_user_meta( $user_id, self::MARKETING, true ),
		);
	}

	public static function complete( int $user_id ): bool {
		$profile = self::get( $user_id );
		return '' !== $profile['name'] && '' !== $profile['phone'] && '' !== $profile['country']
			&& ( 'IN' !== $profile['country'] || in_array( $profile['region'], self::regions(), true ) )
			&& $profile['terms'];
	}

	/**
	 * Validates and saves the submitted details for the given user.
	 *
	 * @return array|string The saved profile, or an error message for the student.
	 */
	public static function save( int $user_id, array $input ) {
		$name = is_string( $input['name'] ?? null ) ? trim( sanitize_text_field( $input['name'] ) ) : '';
		if ( '' === $name || preg_match_all( '/./us', $name ) > 120 ) {
			return 'Enter your full name (up to 120 characters).';
		}
		$country = is_string( $input['country'] ?? null ) ? strtoupper( trim( $input['country'] ) ) : '';
		if ( ! isset( self::countries()[ $country ] ) ) {
			return 'Choose your country.';
		}
		$region = '';
		if ( 'IN' === $country ) {
			$region = is_string( $input['region'] ?? null ) ? trim( $input['region'] ) : '';
			if ( ! in_array( $region, self::regions(), true ) ) {
				return 'Choose your state or union territory.';
			}
		}
		$phone = self::phone( $input['phone'] ?? null, $country );
		if ( null === $phone ) {
			return 'IN' === $country
				? 'Enter a valid 10-digit Indian mobile number.'
				: 'Enter your mobile number with the country code, for example +44 7700 900123.';
		}
		$current = self::get( $user_id );
		$terms = '1' === ( $input['terms'] ?? '' );
		if ( ! $current['terms'] && ! $terms ) {
			return 'Please accept the Terms and Privacy Policy to continue.';
		}
		$result = wp_update_user( array( 'ID' => $user_id, 'first_name' => $name, 'display_name' => $name ) );
		if ( is_wp_error( $result ) ) {
			return 'Your details could not be saved. Please try again.';
		}
		$now = gmdate( 'c' );
		update_user_meta( $user_id, self::PHONE, $phone );
		update_user_meta( $user_id, self::COUNTRY, $country );
		update_user_meta( $user_id, self::REGION, $region );
		if ( ! $current['terms'] ) {
			update_user_meta( $user_id, self::TERMS, self::TERMS_VERSION );
			update_user_meta( $user_id, self::TERMS_AT, $now );
		}
		$marketing = '1' === ( $input['marketing'] ?? '' );
		if ( $marketing !== $current['marketing'] || '' === (string) get_user_meta( $user_id, self::MARKETING_AT, true ) ) {
			update_user_meta( $user_id, self::MARKETING, $marketing ? '1' : '0' );
			update_user_meta( $user_id, self::MARKETING_AT, $now );
		}
		// Leads sends the student to HighLevel in the background.
		do_action( 'oac_commerce_profile_saved', $user_id );
		return self::get( $user_id );
	}

	/**
	 * Fills empty details from the student's HighLevel contact. Never overwrites, never accepts
	 * the terms or marketing for them, and does not send anything back to HighLevel.
	 */
	public static function prefill( int $user_id, object $contact ): array {
		$filled = array();
		$current = self::get( $user_id );
		$text = static fn( $value ) => is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		$name = trim( $text( $contact->firstName ?? '' ) . ' ' . $text( $contact->lastName ?? '' ) );
		if ( '' === $current['name'] && '' !== $name && preg_match_all( '/./us', $name ) <= 120 ) {
			wp_update_user( array( 'ID' => $user_id, 'first_name' => $name, 'display_name' => $name ) );
			$filled[] = 'name';
		}
		$country = $current['country'];
		if ( '' === $country ) {
			$code = strtoupper( $text( $contact->country ?? '' ) );
			if ( isset( self::countries()[ $code ] ) ) {
				$country = $code;
				update_user_meta( $user_id, self::COUNTRY, $country );
				$filled[] = 'country';
			}
		}
		if ( '' === $current['phone'] && '' !== $country ) {
			$phone = self::phone( $text( $contact->phone ?? '' ), $country );
			if ( null !== $phone ) {
				update_user_meta( $user_id, self::PHONE, $phone );
				$filled[] = 'phone';
			}
		}
		if ( 'IN' === $country && '' === $current['region'] ) {
			$state = $text( $contact->state ?? '' );
			foreach ( self::regions() as $region ) {
				if ( 0 === strcasecmp( $region, $state ) ) {
					update_user_meta( $user_id, self::REGION, $region );
					$filled[] = 'region';
				}
			}
		}
		return $filled;
	}

	/** Normalises a mobile number to +<country code><number>, or returns null when it is not valid. */
	public static function phone( $value, string $country ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$phone = preg_replace( '/[\s().\-]/', '', $value );
		if ( str_starts_with( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		}
		if ( 'IN' === $country && preg_match( '/^0?([6-9]\d{9})$/D', $phone, $local ) ) {
			$phone = '+91' . $local[1];
		}
		if ( ! preg_match( '/^\+[1-9]\d{7,14}$/D', $phone ) ) {
			return null;
		}
		if ( str_starts_with( $phone, '+91' ) && ! preg_match( '/^\+91[6-9]\d{9}$/D', $phone ) ) {
			return null;
		}
		return $phone;
	}

	/** Indian states and union territories: the GST place of supply. */
	public static function regions(): array {
		return array(
			'Andaman and Nicobar Islands', 'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chandigarh',
			'Chhattisgarh', 'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Goa', 'Gujarat', 'Haryana',
			'Himachal Pradesh', 'Jammu and Kashmir', 'Jharkhand', 'Karnataka', 'Kerala', 'Ladakh', 'Lakshadweep',
			'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Puducherry',
			'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand',
			'West Bengal',
		);
	}

	/** ISO 3166-1 alpha-2 codes and English short names. */
	public static function countries(): array {
		static $list = null;
		if ( null !== $list ) {
			return $list;
		}
		$list = array();
		foreach ( explode( '|', 'IN:India|AF:Afghanistan|AX:Åland Islands|AL:Albania|DZ:Algeria|AS:American Samoa|AD:Andorra|AO:Angola|AI:Anguilla|AQ:Antarctica|AG:Antigua and Barbuda|AR:Argentina|AM:Armenia|AW:Aruba|AU:Australia|AT:Austria|AZ:Azerbaijan|BS:Bahamas|BH:Bahrain|BD:Bangladesh|BB:Barbados|BY:Belarus|BE:Belgium|BZ:Belize|BJ:Benin|BM:Bermuda|BT:Bhutan|BO:Bolivia|BQ:Bonaire, Sint Eustatius and Saba|BA:Bosnia and Herzegovina|BW:Botswana|BV:Bouvet Island|BR:Brazil|IO:British Indian Ocean Territory|BN:Brunei|BG:Bulgaria|BF:Burkina Faso|BI:Burundi|CV:Cabo Verde|KH:Cambodia|CM:Cameroon|CA:Canada|KY:Cayman Islands|CF:Central African Republic|TD:Chad|CL:Chile|CN:China|CX:Christmas Island|CC:Cocos (Keeling) Islands|CO:Colombia|KM:Comoros|CG:Congo|CD:Congo (Democratic Republic)|CK:Cook Islands|CR:Costa Rica|CI:Côte d’Ivoire|HR:Croatia|CU:Cuba|CW:Curaçao|CY:Cyprus|CZ:Czechia|DK:Denmark|DJ:Djibouti|DM:Dominica|DO:Dominican Republic|EC:Ecuador|EG:Egypt|SV:El Salvador|GQ:Equatorial Guinea|ER:Eritrea|EE:Estonia|SZ:Eswatini|ET:Ethiopia|FK:Falkland Islands|FO:Faroe Islands|FJ:Fiji|FI:Finland|FR:France|GF:French Guiana|PF:French Polynesia|TF:French Southern Territories|GA:Gabon|GM:Gambia|GE:Georgia|DE:Germany|GH:Ghana|GI:Gibraltar|GR:Greece|GL:Greenland|GD:Grenada|GP:Guadeloupe|GU:Guam|GT:Guatemala|GG:Guernsey|GN:Guinea|GW:Guinea-Bissau|GY:Guyana|HT:Haiti|HM:Heard Island and McDonald Islands|VA:Holy See|HN:Honduras|HK:Hong Kong|HU:Hungary|IS:Iceland|ID:Indonesia|IR:Iran|IQ:Iraq|IE:Ireland|IM:Isle of Man|IL:Israel|IT:Italy|JM:Jamaica|JP:Japan|JE:Jersey|JO:Jordan|KZ:Kazakhstan|KE:Kenya|KI:Kiribati|KP:Korea (North)|KR:Korea (South)|KW:Kuwait|KG:Kyrgyzstan|LA:Laos|LV:Latvia|LB:Lebanon|LS:Lesotho|LR:Liberia|LY:Libya|LI:Liechtenstein|LT:Lithuania|LU:Luxembourg|MO:Macao|MG:Madagascar|MW:Malawi|MY:Malaysia|MV:Maldives|ML:Mali|MT:Malta|MH:Marshall Islands|MQ:Martinique|MR:Mauritania|MU:Mauritius|YT:Mayotte|MX:Mexico|FM:Micronesia|MD:Moldova|MC:Monaco|MN:Mongolia|ME:Montenegro|MS:Montserrat|MA:Morocco|MZ:Mozambique|MM:Myanmar|NA:Namibia|NR:Nauru|NP:Nepal|NL:Netherlands|NC:New Caledonia|NZ:New Zealand|NI:Nicaragua|NE:Niger|NG:Nigeria|NU:Niue|NF:Norfolk Island|MK:North Macedonia|MP:Northern Mariana Islands|NO:Norway|OM:Oman|PK:Pakistan|PW:Palau|PS:Palestine|PA:Panama|PG:Papua New Guinea|PY:Paraguay|PE:Peru|PH:Philippines|PN:Pitcairn|PL:Poland|PT:Portugal|PR:Puerto Rico|QA:Qatar|RE:Réunion|RO:Romania|RU:Russia|RW:Rwanda|BL:Saint Barthélemy|SH:Saint Helena, Ascension and Tristan da Cunha|KN:Saint Kitts and Nevis|LC:Saint Lucia|MF:Saint Martin (French part)|PM:Saint Pierre and Miquelon|VC:Saint Vincent and the Grenadines|WS:Samoa|SM:San Marino|ST:Sao Tome and Principe|SA:Saudi Arabia|SN:Senegal|RS:Serbia|SC:Seychelles|SL:Sierra Leone|SG:Singapore|SX:Sint Maarten (Dutch part)|SK:Slovakia|SI:Slovenia|SB:Solomon Islands|SO:Somalia|ZA:South Africa|GS:South Georgia and the South Sandwich Islands|SS:South Sudan|ES:Spain|LK:Sri Lanka|SD:Sudan|SR:Suriname|SJ:Svalbard and Jan Mayen|SE:Sweden|CH:Switzerland|SY:Syria|TW:Taiwan|TJ:Tajikistan|TZ:Tanzania|TH:Thailand|TL:Timor-Leste|TG:Togo|TK:Tokelau|TO:Tonga|TT:Trinidad and Tobago|TN:Tunisia|TR:Türkiye|TM:Turkmenistan|TC:Turks and Caicos Islands|TV:Tuvalu|UG:Uganda|UA:Ukraine|AE:United Arab Emirates|GB:United Kingdom|US:United States|UM:United States Minor Outlying Islands|UY:Uruguay|UZ:Uzbekistan|VU:Vanuatu|VE:Venezuela|VN:Vietnam|VG:Virgin Islands (British)|VI:Virgin Islands (U.S.)|WF:Wallis and Futuna|EH:Western Sahara|YE:Yemen|ZM:Zambia|ZW:Zimbabwe' ) as $entry ) {
			$list[ substr( $entry, 0, 2 ) ] = substr( $entry, 3 );
		}
		return $list;
	}
}
