<?php
/**
 * Föreningskonton direkt på anmälningssidan: logga in, skapa konto, glömt lösenord
 * och bekräftelsemejl med länk tillbaka till anmälan.
 *
 * Fungerar utan WooCommerce. Finns WooCommerce får nya konton rollen kund,
 * så att de också kan betala och se sina ordrar under Mitt konto.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Account {

	const ERROR_ARG      = 'owlm_fel';
	const TAB_ARG        = 'owlm_flik';
	const PAY_ARG        = 'owlm_betala';
	const PAY_CRON       = 'owlm_pay_reminder_run';
	const PAY_SENT       = 'owlm_pay_reminders';
	const PAY_SINCE      = 'owlm_pay_reminders_since';
	const PAY_MAX        = 3;    // Högst så många påminnelser per anmälan.
	const LOGIN_LIMIT    = 10;   // Försök per IP och kvart.
	const REGISTER_LIMIT = 5;    // Nya konton per IP och timme.

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'handle_post' ), 5 );
		add_action( 'owlm_entry_saved', array( __CLASS__, 'send_confirmation' ), 10, 3 );
		add_action( 'template_redirect', array( __CLASS__, 'handle_pay_link' ), 6 );
		add_action( self::PAY_CRON, array( __CLASS__, 'run_pay_reminders' ) );
		add_action( 'init', array( __CLASS__, 'schedule_pay_reminders' ) );
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'mail_from_name' ) );
		add_filter( 'wp_mail_from', array( __CLASS__, 'mail_from' ) );
	}

	/** Mejl från sajten ska komma från förbundet, inte från "WordPress". */
	public static function mail_from_name( $name ) {
		if ( 'WordPress' !== $name ) {
			return $name;
		}
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		return '' !== $site ? $site : $name;
	}

	/**
	 * Byt WordPress standardavsändare (wordpress@domän) mot butikens avsändare,
	 * men bara om den ligger på samma domän, så att mejlen inte hamnar som skräp.
	 */
	public static function mail_from( $email ) {
		if ( 0 !== strpos( (string) $email, 'wordpress@' ) ) {
			return $email;
		}
		$from = sanitize_email( (string) get_option( 'woocommerce_email_from_address', '' ) );
		if ( '' === $from ) {
			$from = sanitize_email( (string) get_option( 'admin_email', '' ) );
		}
		$domain = strtolower( substr( strrchr( $email, '@' ), 1 ) );
		return ( $from && strtolower( substr( strrchr( $from, '@' ), 1 ) ) === $domain ) ? $from : $email;
	}

	/** Felkoder som kan stå i adressen. Bara koder, aldrig det användaren skrev. */
	public static function messages() {
		return array(
			'nonce'    => 'Sidan hann bli för gammal. Ladda om och försök igen.',
			'login'    => 'Fel e-post, användarnamn eller lösenord.',
			'limit'    => 'För många försök. Vänta en stund och försök igen.',
			'club'     => 'Välj vilken förening du tillhör.',
			'name'     => 'Fyll i ditt namn.',
			'email'    => 'Fyll i en giltig e-postadress.',
			'exists'   => 'Det finns redan ett konto med den e-postadressen. Logga in i stället, eller klicka på Glömt lösenord.',
			'password' => 'Lösenordet måste ha minst 8 tecken.',
			'closed'   => 'Det går inte att skapa konto här just nu. Kontakta arrangören.',
			'failed'   => 'Kontot kunde inte skapas. Försök igen eller kontakta arrangören.',
		);
	}

	public static function registration_open() {
		return (bool) apply_filters( 'owlm_allow_registration', '1' === get_option( 'owlm_allow_registration', '1' ) );
	}

	public static function confirmation_enabled() {
		return '1' === get_option( 'owlm_confirm_email', '1' );
	}

	/* ------------------------------------------------------------------ */
	/* Formulär                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Inloggning och Skapa konto i en ruta. $redirect är dit man kommer efteråt.
	 */
	public static function render_forms( $redirect, $intro = '' ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$code  = isset( $_GET[ self::ERROR_ARG ] ) ? sanitize_key( $_GET[ self::ERROR_ARG ] ) : '';
		$tab   = isset( $_GET[ self::TAB_ARG ] ) && 'nytt' === $_GET[ self::TAB_ARG ] ? 'register' : 'login';
		// phpcs:enable
		$msg   = self::messages()[ $code ] ?? '';
		$reg   = self::registration_open();
		if ( ! $reg ) {
			$tab = 'login';
		}
		$redirect = remove_query_arg( array( self::ERROR_ARG, self::TAB_ARG ), $redirect );
		$lost     = wp_lostpassword_url( $redirect );

		ob_start();
		echo '<div class="owlm-auth" data-owlm-auth>';
		if ( $intro ) {
			printf( '<p class="owlm-notice">%s</p>', esc_html( $intro ) );
		}
		if ( $msg ) {
			printf( '<div class="owlm-msg owlm-msg--error" role="alert"><ul><li>%s</li></ul></div>', esc_html( $msg ) );
		}
		if ( $reg ) {
			echo '<div class="owlm-tabs" role="tablist">';
			printf( '<button type="button" role="tab" class="owlm-tab" data-owlm-tab="login" aria-selected="%s">Logga in</button>', 'login' === $tab ? 'true' : 'false' );
			printf( '<button type="button" role="tab" class="owlm-tab" data-owlm-tab="register" aria-selected="%s">Skapa konto</button>', 'register' === $tab ? 'true' : 'false' );
			echo '</div>';
		}

		// Logga in.
		printf( '<form method="post" class="owlm-form owlm-auth-form" data-owlm-panel="login"%s>', 'login' === $tab ? '' : ' hidden' );
		wp_nonce_field( 'owlm_login', 'owlm_auth_nonce' );
		echo '<input type="hidden" name="owlm_auth" value="login">';
		printf( '<input type="hidden" name="redirect_to" value="%s">', esc_attr( $redirect ) );
		echo '<div class="owlm-auth-fields">';
		echo '<label>E-post eller användarnamn<input type="text" name="log" autocomplete="username" required autocapitalize="off" spellcheck="false"></label>';
		echo '<label>Lösenord<input type="password" name="pwd" autocomplete="current-password" required></label>';
		echo '<label class="owlm-check"><input type="checkbox" name="rememberme" value="1" checked> Kom ihåg mig</label>';
		echo '</div>';
		echo '<p class="owlm-auth-actions"><button type="submit" class="owlm-btn owlm-btn--primary">Logga in</button>';
		printf( '<a class="owlm-auth-lost" href="%s">Glömt lösenord?</a></p>', esc_url( $lost ) );
		echo '</form>';

		// Skapa konto.
		if ( $reg ) {
			printf( '<form method="post" class="owlm-form owlm-auth-form" data-owlm-panel="register"%s>', 'register' === $tab ? '' : ' hidden' );
			wp_nonce_field( 'owlm_register', 'owlm_auth_nonce' );
			echo '<input type="hidden" name="owlm_auth" value="register">';
			printf( '<input type="hidden" name="redirect_to" value="%s">', esc_attr( $redirect ) );
			echo '<p class="owlm-hint">Ett konto per förening räcker. Med kontot kan du se och ändra anmälan så länge tävlingen är öppen för ändringar.</p>';
			echo '<div class="owlm-grid owlm-grid--2">';
			echo self::club_field(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapas i club_field().
			echo '<label>Ditt namn<input type="text" name="name" autocomplete="name" required></label>';
			echo '<label>E-post<input type="email" name="email" autocomplete="email" required autocapitalize="off" spellcheck="false"></label>';
			echo '<label>Telefon<input type="tel" name="phone" autocomplete="tel"></label>';
			echo '<label>Välj lösenord<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>';
			echo '</div>';
			// Fälla för robotar. Människor ser inte fältet.
			echo '<div class="owlm-hp" aria-hidden="true"><label>Lämna tomt<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
			echo '<p class="owlm-auth-actions"><button type="submit" class="owlm-btn owlm-btn--primary">Skapa konto</button></p>';
			echo '</form>';
		}
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Rad överst på anmälningssidan: vem som är inloggad och genvägar.
	 */
	public static function render_bar() {
		if ( ! is_user_logged_in() ) {
			printf(
				'<p class="owlm-bar">Har föreningen redan anmält? <a href="%s">Logga in och ändra anmälan</a></p>',
				esc_url( OWLM_Frontend::my_url() )
			);
			return;
		}
		$user = wp_get_current_user();
		$club = (string) get_user_meta( $user->ID, 'owlm_club', true );
		printf(
			'<p class="owlm-bar">Inloggad som <strong>%s</strong>%s · <a href="%s">Mina anmälningar</a> · <a href="%s">Logga ut</a></p>',
			esc_html( $user->display_name ),
			$club ? ', ' . esc_html( $club ) : '',
			esc_url( OWLM_Frontend::my_url() ),
			esc_url( wp_logout_url( OWLM_Frontend::list_url() ) )
		);
	}

	/**
	 * Obligatoriskt val av förening ur STF:s lista, med "Annan förening" som sista utväg.
	 */
	public static function club_field( $value = '', $disabled = '' ) {
		$value  = OWLM_Data::canonical_club( $value );
		$known  = false;
		$groups = OWLM_Data::clubs_by_district();
		foreach ( $groups as $clubs ) {
			if ( in_array( $value, $clubs, true ) ) {
				$known = true;
			}
		}
		$other = '' !== $value && ! $known;

		ob_start();
		echo '<div class="owlm-club" data-owlm-club>';
		printf( '<label>Förening<select name="club_pick" required data-owlm-club-pick%s>', $disabled ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fast sträng.
		echo '<option value="">Välj förening</option>';
		foreach ( $groups as $district => $clubs ) {
			printf( '<optgroup label="%s">', esc_attr( $district ) );
			foreach ( $clubs as $club ) {
				printf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $club ), selected( $value, $club, false ) );
			}
			echo '</optgroup>';
		}
		printf( '<option value="__annan"%s>Annan förening, skriv namnet</option>', $other ? ' selected' : '' );
		echo '</select></label>';
		printf(
			'<label data-owlm-club-other%s>Föreningens namn<input type="text" name="club_other" value="%s" autocomplete="organization"%s%s></label>',
			$other ? '' : ' hidden',
			esc_attr( $other ? $value : '' ),
			$other ? ' required' : '',
			$disabled // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Föreningen från ett formulär med club_field(). Tom sträng om inget valts.
	 */
	public static function posted_club( array $raw ) {
		$pick = sanitize_text_field( $raw['club_pick'] ?? '' );
		if ( '__annan' === $pick ) {
			$pick = sanitize_text_field( $raw['club_other'] ?? '' );
		} elseif ( '' === $pick ) {
			$pick = sanitize_text_field( $raw['club'] ?? '' ); // Äldre formulär.
		}
		return OWLM_Data::canonical_club( $pick );
	}

	/* ------------------------------------------------------------------ */
	/* Hantering                                                           */
	/* ------------------------------------------------------------------ */

	public static function handle_post() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['owlm_auth'] ) ) {
			return;
		}
		$kind     = sanitize_key( $_POST['owlm_auth'] );
		$redirect = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['redirect_to'] ?? '' ) ), OWLM_Frontend::list_url() );

		if ( ! in_array( $kind, array( 'login', 'register' ), true ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['owlm_auth_nonce'] ?? '' ) ), 'owlm_' . $kind ) ) {
			self::fail( $redirect, 'nonce', $kind );
		}
		if ( 'login' === $kind ) {
			self::login( $redirect );
		} else {
			self::register( $redirect );
		}
	}

	private static function login( $redirect ) {
		if ( ! self::throttle( 'login', self::LOGIN_LIMIT, 15 * MINUTE_IN_SECONDS ) ) {
			self::fail( $redirect, 'limit', 'login' );
		}
		$user = wp_signon(
			array(
				'user_login'    => sanitize_text_field( wp_unslash( $_POST['log'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- kontrollerad i handle_post.
				'user_password' => (string) wp_unslash( $_POST['pwd'] ?? '' ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- lösenord saneras inte.
				'remember'      => ! empty( $_POST['rememberme'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			self::fail( $redirect, 'login', 'login' );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	private static function register( $redirect ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- kontrollerad i handle_post.
		if ( ! self::registration_open() ) {
			self::fail( $redirect, 'closed', 'register' );
		}
		if ( ! empty( $_POST['website'] ) ) {
			// Roboten får samma svar som en människa med fel, inget mer.
			self::fail( $redirect, 'failed', 'register' );
		}
		$club     = self::posted_club( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- saneras i posted_club().
		$name     = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		$email    = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$phone    = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
		$password = (string) wp_unslash( $_POST['password'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		// phpcs:enable

		foreach ( array( 'club' => $club, 'name' => $name ) as $code => $value ) {
			if ( '' === $value ) {
				self::fail( $redirect, $code, 'register' );
			}
		}
		if ( ! is_email( $email ) ) {
			self::fail( $redirect, 'email', 'register' );
		}
		if ( strlen( $password ) < 8 ) {
			self::fail( $redirect, 'password', 'register' );
		}
		if ( email_exists( $email ) ) {
			self::fail( $redirect, 'exists', 'login' );
		}
		if ( ! self::throttle( 'register', self::REGISTER_LIMIT, HOUR_IN_SECONDS ) ) {
			self::fail( $redirect, 'limit', 'register' );
		}

		$parts   = preg_split( '/\s+/', $name, 2 );
		$user_id = wp_insert_user(
			array(
				'user_login'   => self::unique_login( $email ),
				'user_email'   => $email,
				'user_pass'    => $password,
				'display_name' => $name,
				'first_name'   => $parts[0],
				'last_name'    => $parts[1] ?? '',
				'role'         => self::role(),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			self::fail( $redirect, 'failed', 'register' );
		}
		update_user_meta( $user_id, 'owlm_club', $club );
		if ( '' !== $phone ) {
			update_user_meta( $user_id, 'owlm_phone', $phone );
			update_user_meta( $user_id, 'billing_phone', $phone );
		}
		update_user_meta( $user_id, 'billing_company', $club );
		update_user_meta( $user_id, 'billing_email', $email );
		update_user_meta( $user_id, 'billing_first_name', $parts[0] );
		update_user_meta( $user_id, 'billing_last_name', $parts[1] ?? '' );

		do_action( 'owlm_account_created', $user_id, $club );
		self::send_welcome( $user_id, $club );

		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true, is_ssl() );
		wp_safe_redirect( $redirect );
		exit;
	}

	private static function role() {
		$role = function_exists( 'WC' ) && get_role( 'customer' ) ? 'customer' : 'subscriber';
		return (string) apply_filters( 'owlm_account_role', $role );
	}

	private static function unique_login( $email ) {
		$base = sanitize_user( strtolower( strstr( $email, '@', true ) ), true );
		$base = $base ? substr( $base, 0, 50 ) : 'forening';
		$login = $base;
		$n     = 2;
		while ( username_exists( $login ) ) {
			$login = $base . $n;
			++$n;
		}
		return $login;
	}

	/**
	 * Enkel spärr per IP. Räknar varje försök, även lyckade.
	 */
	private static function throttle( $what, $limit, $window ) {
		$ip  = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$key = 'owlm_' . $what . '_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return false;
		}
		set_transient( $key, $n + 1, $window );
		return true;
	}

	private static function fail( $redirect, $code, $tab ) {
		$args = array( self::ERROR_ARG => $code );
		if ( 'register' === $tab ) {
			$args[ self::TAB_ARG ] = 'nytt';
		}
		wp_safe_redirect( add_query_arg( $args, $redirect ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Mejl                                                                */
	/* ------------------------------------------------------------------ */

	private static function send_welcome( $user_id, $club ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$body = implode(
			"\n",
			array(
				'Hej ' . $user->display_name . '!',
				'',
				'Nu har ' . $club . ' ett konto för tävlingsanmälan hos ' . $site . '.',
				'',
				'Logga in med din e-postadress här:',
				OWLM_Frontend::my_url(),
				'',
				'Har du glömt lösenordet kan du välja ett nytt här:',
				wp_lostpassword_url(),
			)
		);
		wp_mail( $user->user_email, 'Ditt konto för tävlingsanmälan', $body );
	}

	/**
	 * Bekräftelse varje gång föreningen sparar en anmälan.
	 *
	 * @param object $entry   Anmälan.
	 * @param array  $c       Tävlingen.
	 * @param array  $lifters Lyftarna som sparades.
	 */
	public static function send_confirmation( $entry, $c, $lifters ) {
		if ( ! self::confirmation_enabled() || ! $entry ) {
			return;
		}
		$user = get_userdata( (int) $entry->user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return;
		}
		$pay     = self::payment_info( $entry, $c, count( $lifters ) );
		$message = self::confirmation_text( $entry, $c, $lifters, OWLM_Frontend::form_url( $c['id'] ), wp_lostpassword_url(), $pay );
		wp_mail( self::recipients( $entry, $user ), ( $pay['unpaid'] > 0 ? 'Anmälan sparad, inte betald än: ' : 'Anmälan sparad: ' ) . $c['title'], $message );
	}

	/** Kontot och kontaktpersonen, utan dubbletter. */
	private static function recipients( $entry, $user ) {
		$to = array( $user->user_email );
		if ( ! empty( $entry->contact_email ) && is_email( $entry->contact_email ) && strtolower( $entry->contact_email ) !== strtolower( $user->user_email ) ) {
			$to[] = $entry->contact_email;
		}
		return $to;
	}

	/** Länk som lägger de obetalda platserna i kassan direkt. */
	public static function pay_url( $entry ) {
		return add_query_arg( self::PAY_ARG, (int) $entry->id, home_url( '/' ) );
	}

	/**
	 * Vad som är obetalt på en anmälan.
	 *
	 * @return array unpaid (lyftare utan betald plats), amount (kr), pay_url, invoices (obetalda fakturor)
	 */
	public static function payment_info( $entry, array $c, $lifter_count ) {
		$unpaid   = OWLM_Registrations::unpaid_count( $entry, $lifter_count );
		$invoices = class_exists( 'OWLM_Invoice' ) ? ( OWLM_Invoice::pending_for_competition( (int) $c['id'] )[ (int) $entry->id ] ?? array() ) : array();
		return array(
			'unpaid'   => (float) $c['price'] > 0 ? $unpaid : 0,
			'amount'   => $unpaid * (float) $c['price'],
			'pay_url'  => self::pay_url( $entry ),
			'invoices' => $invoices,
		);
	}

	/** Raderna om betalning i mejlen. Publik så att den kan testas. */
	public static function payment_lines( array $pay ) {
		$lines = array();
		if ( empty( $pay['unpaid'] ) ) {
			return $lines;
		}
		$lines[] = sprintf( 'OBS: anmälan är inte betald än. %d %s saknar betald plats, %s kr.', $pay['unpaid'], 1 === (int) $pay['unpaid'] ? 'lyftare' : 'lyftare', number_format( (float) $pay['amount'], 0, ',', ' ' ) );
		$billed = 0;
		foreach ( (array) ( $pay['invoices'] ?? array() ) as $inv ) {
			$billed += (int) ( $inv['qty'] ?? 0 );
			$lines[] = sprintf( 'Faktura %s på %s kr, betala senast %s%s', $inv['number'], number_format( (float) $inv['amount'], 0, ',', ' ' ), $inv['due'], ! empty( $inv['overdue'] ) ? ' (förfallen)' : '' );
			if ( ! empty( $inv['url'] ) ) {
				$lines[] = $inv['url'];
			}
		}
		if ( $billed < (int) $pay['unpaid'] ) {
			$lines[] = 'Betala med kort, Apple Pay, Google Pay eller faktura här:';
			$lines[] = $pay['pay_url'];
		}
		$lines[] = 'Har ni redan betalat kan ni bortse från det här.';
		$lines[] = '';
		return $lines;
	}

	/** Öppnar kassan med anmälans obetalda platser. */
	public static function handle_pay_link() {
		if ( empty( $_GET[ self::PAY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$entry = OWLM_Registrations::get_entry_by_id( absint( $_GET[ self::PAY_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$c     = $entry ? OWLM_Competitions::get( $entry->competition_id ) : null;
		if ( ! $entry || ! $c ) {
			wp_safe_redirect( OWLM_Frontend::list_url() );
			exit;
		}
		$form = OWLM_Frontend::form_url( $c['id'] );
		if ( ! is_user_logged_in() || (int) $entry->user_id !== get_current_user_id() ) {
			// Logga in på anmälningssidan och tryck Spara, så kommer kassan.
			wp_safe_redirect( $form );
			exit;
		}
		$due = max( 0, OWLM_Registrations::unpaid_count( $entry ) - OWLM_Invoice::pending_slots( $entry ) );
		if ( $due > 0 && (float) $c['price'] > 0 && OWLM_WooCommerce::active() ) {
			$url = OWLM_WooCommerce::checkout_for( $entry, $c, $due );
			if ( $url ) {
				wp_safe_redirect( $url );
				exit;
			}
		}
		wp_safe_redirect( $form );
		exit;
	}

	/**
	 * Om en anmälan ska få en betalningspåminnelse i dag. Ren funktion.
	 *
	 * @param string $today Y-m-d.
	 * @param string $saved Y-m-d eller Y-m-d H:i:s då anmälan senast sparades.
	 * @param string $since Y-m-d H:i:s då påminnelserna slogs på. Äldre anmälningar påminns aldrig.
	 * @param int    $count Antal påminnelser som redan skickats.
	 * @param string $last  Y-m-d för senaste påminnelsen, eller tom.
	 */
	public static function pay_reminder_due( $today, $saved, $since, $count, $last ) {
		if ( '' === (string) $since || (string) $saved < (string) $since || (int) $count >= self::PAY_MAX ) {
			return false;
		}
		$days = static fn( $a, $b ) => (int) floor( ( strtotime( substr( (string) $a, 0, 10 ) . ' 12:00:00 UTC' ) - strtotime( substr( (string) $b, 0, 10 ) . ' 12:00:00 UTC' ) ) / 86400 );
		if ( $days( $today, $saved ) < 2 ) {
			return false;
		}
		return '' === (string) $last || $days( $today, $last ) >= 7;
	}

	public static function schedule_pay_reminders() {
		if ( ! get_option( self::PAY_SINCE ) ) {
			// Från och med i dag. Anmälningar sparade före den här versionen påminns aldrig.
			update_option( self::PAY_SINCE, current_time( 'mysql' ), false );
		}
		if ( ! wp_next_scheduled( self::PAY_CRON ) ) {
			$first = strtotime( wp_date( 'Y-m-d' ) . ' 09:00:00 ' . wp_timezone_string() );
			wp_schedule_event( $first < time() ? $first + DAY_IN_SECONDS : $first, 'daily', self::PAY_CRON );
		}
	}

	/**
	 * Påminner föreningar som har obetalda lyftare i en öppen tävling: första gången två dagar
	 * efter att anmälan sparades, sedan en gång i veckan, högst tre gånger.
	 * Inte för tävlingar som är dolda, stängda, testtävlingar eller där sista anmälningsdag passerat.
	 */
	public static function run_pay_reminders() {
		$since = (string) get_option( self::PAY_SINCE, '' );
		$sent  = get_option( self::PAY_SENT, array() );
		$sent  = is_array( $sent ) ? $sent : array();
		$today = wp_date( 'Y-m-d' );
		foreach ( OWLM_Competitions::visible() as $c ) {
			if ( ! OWLM_Competitions::is_open( $c ) || ! empty( $c['test'] ) || (float) $c['price'] <= 0 || ( '' !== $c['deadline'] && $c['deadline'] < $today ) ) {
				continue;
			}
			foreach ( OWLM_Registrations::entries_for_competition( $c['id'] ) as $entry ) {
				$user = (int) $entry->user_id ? get_userdata( (int) $entry->user_id ) : null;
				// Arrangörens egna anmälningar och testanmälningar påminns inte.
				if ( ! $user || ! is_email( $user->user_email ) || user_can( $user, OWLM_Export::capability() ) ) {
					continue;
				}
				$log = $sent[ (int) $entry->id ] ?? array( 'n' => 0, 'last' => '' );
				if ( ! self::pay_reminder_due( $today, (string) $entry->updated_at, $since, $log['n'], $log['last'] ) ) {
					continue;
				}
				$lifters = array_map( static fn( $l ) => (array) $l, OWLM_Registrations::get_lifters( $entry->id ) );
				$pay     = self::payment_info( $entry, $c, count( $lifters ) );
				if ( $pay['unpaid'] < 1 ) {
					continue;
				}
				$lines   = array( 'Hej!', '', sprintf( 'Det här är en påminnelse om anmälan från %s till %s.', $entry->club, $c['title'] ), '' );
				$lines   = array_merge( $lines, self::payment_lines( $pay ) );
				$lines[] = 'Lyftare utan betald plats kan strykas när anmälan stänger.' . ( '' !== $c['deadline'] ? ' Sista anmälningsdag är ' . $c['deadline'] . '.' : '' );
				$lines[] = '';
				$lines[] = 'Se anmälan: ' . OWLM_Frontend::form_url( $c['id'] );
				wp_mail( self::recipients( $entry, $user ), 'Påminnelse: anmälan till ' . $c['title'] . ' är inte betald', implode( "\n", $lines ) );
				$sent[ (int) $entry->id ] = array( 'n' => $log['n'] + 1, 'last' => $today );
			}
		}
		update_option( self::PAY_SENT, $sent, false );
	}

	/**
	 * Mejltexten, separat så att den går att testa.
	 */
	public static function confirmation_text( $entry, array $c, array $lifters, $edit_url, $lost_url, array $pay = array() ) {
		$lines   = array();
		$lines[] = 'Hej!';
		$lines[] = '';
		$lines[] = sprintf( 'Anmälan från %s till %s är sparad.', $entry->club, $c['title'] );
		if ( ! empty( $c['date'] ) ) {
			$date    = function_exists( 'date_i18n' ) ? date_i18n( 'j F Y', strtotime( $c['date'] ) ) : $c['date'];
			$lines[] = 'Datum: ' . $date . ( empty( $c['site'] ) ? '' : ', ' . $c['site'] );
		}
		$lines[] = '';
		$lines[] = sprintf( 'Anmälda lyftare (%d):', count( $lifters ) );
		foreach ( $lifters as $l ) {
			$row = trim( ( $l['first_name'] ?? '' ) . ' ' . ( $l['last_name'] ?? '' ) );
			if ( ! empty( $l['weight_class'] ) ) {
				$row .= ', ' . $l['weight_class'] . ' kg';
			}
			$total = (float) ( $l['snatch_decl'] ?? 0 ) + (float) ( $l['cj_decl'] ?? 0 );
			if ( $total > 0 ) {
				$row .= ', ryck ' . $l['snatch_decl'] . ' / stöt ' . $l['cj_decl'];
			}
			$lines[] = '- ' . $row;
		}
		$lines[] = '';
		$lines   = array_merge( $lines, self::payment_lines( $pay ) );
		$lines[] = 'Du kan se och ändra anmälan så länge tävlingen är öppen för ändringar:';
		$lines[] = $edit_url;
		$lines[] = '';
		$lines[] = 'Logga in med samma konto som du anmälde med. Har du glömt lösenordet väljer du ett nytt här:';
		$lines[] = $lost_url;
		return implode( "\n", $lines );
	}
}
