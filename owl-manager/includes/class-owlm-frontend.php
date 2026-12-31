<?php
/**
 * Det föreningarna ser: tävlingslista, anmälningsformulär och Mina anmälningar.
 *
 * Kortkoder:
 *   [owl_tavlingar]          Lista över öppna tävlingar med anmälan.
 *   [owl_mina_anmalningar]   Föreningens anmälningar och klubbprofil (behövs bara utan WooCommerce).
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Frontend {

	const ENDPOINT   = 'anmalningar';
	const QUERY_ARG  = 'owlm_tavling';
	const MY_ARG     = 'owlm_mina';
	const PREVIEW_ARG = 'owlm_preview';
	const OVERVIEW_ARG = 'owlm_anmalda';

	/** Sant när en administratör förhandsgranskar en tävling. */
	private static $preview = false;
	const FLASH_TTL  = 600;

	/** Klockslag som skiljer förmiddag från eftermiddag för tävlingen som visas. */
	private static $midday = '12:00';

	/** Tävlingens lunchinställning, se OWLM_Data::lunch_config(). */
	private static $lunch = array( 'ask' => false, 'options' => array(), 'allergies' => array() );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_endpoint' ) );
		add_shortcode( 'owl_tavlingar', array( __CLASS__, 'shortcode_competitions' ) );
		add_shortcode( 'owl_mina_anmalningar', array( __CLASS__, 'shortcode_my_entries' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_post' ) );

		// WooCommerce Mitt konto.
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'account_menu' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'account_page' ) );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'wc_query_vars' ) );
	}

	public static function add_endpoint() {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
	}

	public static function wc_query_vars( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * Registreras vid behov, eftersom blockteman renderar kortkoder innan wp_enqueue_scripts körs.
	 */
	public static function register_assets() {
		if ( wp_script_is( 'owlm', 'registered' ) ) {
			return;
		}
		wp_register_style( 'owlm', OWLM_URL . 'assets/owlm.css', array(), OWLM_VERSION );
		wp_register_script( 'owlm', OWLM_URL . 'assets/owlm.js', array(), OWLM_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
	}

	private static function enqueue( ?array $competition = null ) {
		self::register_assets();
		wp_enqueue_style( 'owlm' );
		wp_enqueue_script( 'owlm' );
		$data = array(
			'restUrl' => esc_url_raw( rest_url( 'owlm/v1/license/' ) ),
			'searchUrl' => esc_url_raw( rest_url( 'owlm/v1/search' ) ),
			'judgeUrl'  => esc_url_raw( rest_url( 'owlm/v1/judges' ) ),
			'pbUrl'     => esc_url_raw( rest_url( 'owlm/v1/pb' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
		);
		if ( $competition ) {
			$youth          = OWLM_Data::MODE_YOUTH === $competition['weight_mode'];
			$data['price']  = $competition['price'];
			$data['mode']   = $competition['weight_mode'];
			$data['max']    = $competition['max_lifters'];
			$data['room']   = isset( $competition['room'] ) && null !== $competition['room'] ? (int) $competition['room'] : -1;
			$data['classes'] = array(
				'M' => array_map( 'strval', array_keys( OWLM_Data::weight_classes( 'M', $youth ) ) ),
				'F' => array_map( 'strval', array_keys( OWLM_Data::weight_classes( 'F', $youth ) ) ),
			);
		}
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		wp_add_inline_script( 'owlm', 'window.OWLM=' . wp_json_encode( $data ) . ';', 'before' );
	}

	/* ------------------------------------------------------------------ */
	/* Kortkoder och sidor                                                 */
	/* ------------------------------------------------------------------ */

	public static function shortcode_competitions() {
		$id = isset( $_GET[ self::QUERY_ARG ] ) ? absint( $_GET[ self::QUERY_ARG ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $id ) {
			$c = OWLM_Competitions::get( $id );
			if ( $c && isset( $_GET[ self::OVERVIEW_ARG ] ) && ( self::can_preview() || OWLM_Competitions::is_visible( $c ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return self::render_overview( $c );
			}
			if ( $c && self::can_preview() ) {
				return self::render_preview( $c );
			}
			if ( $c && OWLM_Competitions::is_visible( $c ) ) {
				return self::render_form( $c );
			}
		}
		if ( isset( $_GET[ self::MY_ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return self::shortcode_my_entries();
		}
		self::enqueue();
		$list = OWLM_Competitions::visible();
		ob_start();
		echo '<div class="owlm">';
		OWLM_Account::render_bar();
		if ( ! $list ) {
			echo '<p class="owlm-empty">Just nu finns inga tävlingar öppna för anmälan.</p>';
		} else {
			echo '<ul class="owlm-cards">';
			foreach ( $list as $c ) {
				self::render_card( $c );
			}
			echo '</ul>';
		}
		echo '</div>';
		return ob_get_clean();
	}

	public static function shortcode_my_entries() {
		if ( ! is_user_logged_in() ) {
			return self::login_prompt( self::my_url(), 'Logga in för att se och ändra föreningens anmälningar.' );
		}
		ob_start();
		self::account_page();
		return ob_get_clean();
	}

	public static function account_menu( $items ) {
		$new = array();
		foreach ( $items as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'dashboard' === $key ) {
				$new[ self::ENDPOINT ] = 'Mina anmälningar';
			}
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = 'Mina anmälningar';
		}
		return $new;
	}

	public static function account_page() {
		self::enqueue();
		$user_id = get_current_user_id();
		$entries = OWLM_Registrations::entries_for_user( $user_id );
		echo '<div class="owlm">';
		self::render_flash();
		printf( '<p class="owlm-bar"><a href="%s">← Alla tävlingar</a> · <a href="%s">Logga ut</a></p>', esc_url( self::list_url() ), esc_url( wp_logout_url( self::list_url() ) ) );
		echo '<h2>Mina anmälningar</h2>';
		self::render_whatsapp( (string) get_option( 'owlm_whatsapp', '' ) );
		if ( ! $entries ) {
			printf( '<p>Du har inga anmälningar än. <a href="%s">Se öppna tävlingar</a>.</p>', esc_url( self::list_url() ) );
		} else {
			echo '<ul class="owlm-cards">';
			foreach ( $entries as $e ) {
				$c = OWLM_Competitions::get( $e->competition_id );
				if ( ! $c ) {
					continue;
				}
				$count  = count( OWLM_Registrations::get_lifters( $e->id ) );
				$unpaid  = OWLM_Registrations::unpaid_count( $e, $count );
				$pending = OWLM_Invoice::pending_for_competition( (int) $e->competition_id )[ (int) $e->id ] ?? array();
				echo '<li class="owlm-card">';
				printf( '<h3>%s</h3>', esc_html( $c['title'] ) );
				printf( '<p class="owlm-meta">%s</p>', esc_html( self::date_place( $c ) ) );
				printf(
					'<p>%d lyftare anmälda, %d betalda platser%s</p>',
					(int) $count,
					(int) $e->paid_slots,
					$unpaid ? ' <span class="owlm-badge owlm-badge--warn">' . (int) $unpaid . ' obetalda</span>' : ''
				);
				foreach ( $pending as $p ) {
					printf(
						'<p class="owlm-invoice-due%s">Faktura %s på %s kr, betala senast %s.%s</p>',
						$p['overdue'] ? ' owlm-invoice-due--late' : '',
						esc_html( $p['number'] ),
						esc_html( number_format_i18n( $p['amount'], 0 ) ),
						esc_html( $p['due'] ),
						$p['url'] ? ' <a href="' . esc_url( $p['url'] ) . '" target="_blank" rel="noopener">Visa och betala</a>' : ''
					);
				}
				$billed = array_sum( array_column( $pending, 'qty' ) );
				if ( $unpaid > $billed && (float) $c['price'] > 0 && OWLM_WooCommerce::active() ) {
					printf( '<p><a class="owlm-btn owlm-btn--pay" href="%s">Betala %d %s</a></p>', esc_url( OWLM_Account::pay_url( $e ) ), (int) ( $unpaid - $billed ), 1 === (int) ( $unpaid - $billed ) ? 'obetald plats' : 'obetalda platser' );
				}
				self::render_schedule( $c, $e );
				printf(
					'<a class="owlm-btn" href="%s">%s</a>',
					esc_url( self::form_url( $c['id'] ) ),
					OWLM_Competitions::is_open( $c ) ? 'Visa och ändra' : 'Visa anmälan'
				);
				if ( self::can_see_overview( $c, $user_id ) ) {
					printf( ' <a class="owlm-btn" href="%s">Se alla anmälda</a>', esc_url( self::overview_url( $c['id'] ) ) );
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		self::render_club_profile( $user_id );
		echo '</div>';
	}

	/**
	 * Föreningens grupper, klovarpass och domarpass, när Helena har publicerat körschemat.
	 */
	private static function render_schedule( array $c, $entry ) {
		$settings = OWLM_Schedule::settings( $c['id'] );
		if ( empty( $settings['published'] ) ) {
			return;
		}
		$sessions = OWLM_Schedule::sessions( $c['id'] );
		if ( ! $sessions ) {
			return;
		}
		$by_id = array();
		foreach ( $sessions as $x ) {
			$by_id[ (int) $x->id ] = $x;
		}
		$sched = OWLM_Schedule::settings( $c['id'] );
		$when  = static function ( $x ) use ( $sched ) {
			$parts = array();
			if ( $x->weighin_at ) {
				$parts[] = 'invägning ' . OWLM_Schedule::time_of( $x->weighin_at );
			}
			if ( $x->start_at ) {
				$parts[] = 'defilering ca ' . OWLM_Schedule::time_of( OWLM_Schedule::parade_at( (string) $x->start_at, $sched ) );
				$parts[] = 'start ca ' . OWLM_Schedule::time_of( $x->start_at );
			}
			return implode( ', ', $parts );
		};

		echo '<details class="owlm-schedule-box" open><summary>Körschema</summary>';
		$day = '';
		foreach ( $sessions as $x ) {
			if ( $x->start_at ) {
				$day = date_i18n( 'l j F', strtotime( (string) $x->start_at ) );
				break;
			}
		}
		if ( $day ) {
			printf( '<p class="owlm-meta">%s</p>', esc_html( ucfirst( $day ) ) );
		}

		$groups = array();
		foreach ( OWLM_Registrations::get_lifters( $entry->id ) as $l ) {
			$groups[ (int) $l->session_id ][] = $l->first_name . ' ' . $l->last_name;
		}
		echo '<ul class="owlm-schedule-list">';
		foreach ( $sessions as $x ) {
			if ( empty( $groups[ (int) $x->id ] ) ) {
				continue;
			}
			printf( '<li><strong>%s</strong> (%s): %s</li>', esc_html( $x->name ), esc_html( $when( $x ) ), esc_html( implode( ', ', $groups[ (int) $x->id ] ) ) );
		}
		if ( ! empty( $groups[0] ) ) {
			printf( '<li>Ännu utan grupp: %s</li>', esc_html( implode( ', ', $groups[0] ) ) );
		}
		echo '</ul>';

		$loaders = array();
		foreach ( $sessions as $x ) {
			$n = (int) ( $x->loaders[ $entry->club ] ?? 0 );
			if ( $n ) {
				$loaders[] = sprintf( '%d i %s (start %s)', $n, $x->name, OWLM_Schedule::time_of( $x->start_at ) );
			}
		}
		if ( $loaders ) {
			printf( '<p><strong>Klovare:</strong> Ni ställer %s.</p>', esc_html( implode( ', ', $loaders ) ) );
		}

		$roles = OWLM_Schedule::roles();
		$mine  = array();
		foreach ( OWLM_Schedule::pool( $c['id'] ) as $label => $p ) {
			if ( OWLM_Data::fold( $p['club'] ) !== OWLM_Data::fold( $entry->club ) ) {
				continue;
			}
			$passes = array();
			foreach ( $sessions as $x ) {
				foreach ( $x->officials as $role => $name ) {
					if ( $name !== $label ) {
						continue;
					}
					$weighin  = in_array( $role, array( 'weighin1', 'weighin2' ), true );
					$time     = OWLM_Schedule::time_of( $weighin ? $x->weighin_at : $x->start_at );
					$passes[] = sprintf( '%s %s%s', $roles[ $role ][0] ?? $role, $x->name, $time ? ' kl ' . $time : '' );
				}
			}
			if ( $passes ) {
				$mine[] = sprintf( '%s %s: %s', $p['first_name'], $p['last_name'], implode( ', ', $passes ) );
			}
		}
		if ( $mine ) {
			echo '<p><strong>Domare:</strong></p><ul class="owlm-schedule-list">';
			foreach ( $mine as $line ) {
				printf( '<li>%s</li>', esc_html( $line ) );
			}
			echo '</ul>';
		}
		echo '</details>';
	}

	private static function render_card( array $c ) {
		$entry = is_user_logged_in() ? OWLM_Registrations::get_entry( $c['id'], get_current_user_id() ) : null;
		$open  = OWLM_Competitions::is_open( $c );
		echo '<li class="owlm-card">';
		printf( '<h3>%s</h3>', esc_html( $c['title'] ) );
		printf( '<p class="owlm-meta">%s</p>', esc_html( self::date_place( $c ) ) );
		echo '<p class="owlm-tags">';
		if ( isset( OWLM_Data::kinds()[ $c['kind'] ] ) ) {
			printf( '<span class="owlm-badge">%s</span>', esc_html( OWLM_Data::kinds()[ $c['kind'] ] ) );
		}
		printf( '<span class="owlm-badge">%s</span>', esc_html( self::mode_short( $c['weight_mode'] ) ) );
		if ( $c['price'] > 0 ) {
			printf( '<span class="owlm-badge">%s kr/lyftare</span>', esc_html( self::money( $c['price'] ) ) );
		}
		$left = OWLM_Registrations::spots_left( $c );
		$full = $open && 0 === $left;
		if ( $full ) {
			echo '<span class="owlm-badge owlm-badge--full">Fullt</span>';
		} else {
			echo $open ? '<span class="owlm-badge owlm-badge--ok">Öppen</span>' : '<span class="owlm-badge owlm-badge--muted">' . ( OWLM_Competitions::deadline_passed( $c ) ? 'Anmälan stängd' : 'Stängd för ändringar' ) . '</span>';
		}
		echo '</p>';
		if ( $open && null !== $left ) {
			printf(
				'<p class="owlm-spots%s">%s</p>',
				$full ? ' owlm-spots--full' : ( $left <= max( 5, (int) ceil( $c['capacity'] * 0.1 ) ) ? ' owlm-spots--few' : '' ),
				esc_html( $full ? sprintf( 'Alla %d platser är tagna', $c['capacity'] ) : sprintf( '%d av %d platser kvar', $left, $c['capacity'] ) )
			);
		}
		if ( $c['deadline'] ) {
			printf( '<p class="owlm-meta">Sista anmälningsdag %s</p>', esc_html( date_i18n( 'j F Y', strtotime( $c['deadline'] ) ) ) );
		}
		echo '<p class="owlm-actions">';
		if ( $entry ) {
			printf( '<a class="owlm-btn" href="%s">%s</a>', esc_url( self::form_url( $c['id'] ) ), $open ? 'Visa och ändra anmälan' : 'Visa anmälan' );
		} elseif ( $open && ! $full ) {
			printf( '<a class="owlm-btn owlm-btn--primary" href="%s">Anmäl lyftare</a>', esc_url( self::form_url( $c['id'] ) ) );
		}
		if ( self::can_see_overview( $c, get_current_user_id() ) ) {
			$n = OWLM_Registrations::count_lifters( $c['id'] );
			printf( '<a class="owlm-btn" href="%s">%s</a>', esc_url( self::overview_url( $c['id'] ) ), $n ? sprintf( 'Anmälda (%d)', (int) $n ) : 'Anmälda' );
		}
		echo '</p></li>';
	}

	private static function render_form( array $c ) {
		if ( ! is_user_logged_in() ) {
			$html = self::login_prompt( self::form_url( $c['id'] ), sprintf( 'Logga in eller skapa ett konto för att anmäla till %s. Har föreningen redan anmält loggar du in med samma konto för att ändra.', $c['title'] ) );
			if ( self::can_see_overview( $c, 0 ) ) {
				$link = '<p class="owlm-overview-link"><a class="owlm-btn" href="' . esc_url( self::overview_url( $c['id'] ) ) . '">Se vilka som är anmälda</a></p>';
				$html = preg_replace( '/(<div class="owlm-auth")/', $link . '$1', $html, 1 );
			}
			return $html;
		}
		$user_id = get_current_user_id();
		$entry   = OWLM_Registrations::get_entry( $c['id'], $user_id );
		$room    = self::is_organizer() ? null : OWLM_Registrations::spots_left( $c, $entry ? $entry->id : 0 );
		self::enqueue( $c + array( 'room' => $room ) );
		self::$midday = OWLM_Schedule::settings( $c['id'] )['midday'];
		self::$lunch  = OWLM_Data::lunch_config( $c );
		$open    = OWLM_Competitions::is_open( $c );
		$flash   = self::take_flash();

		$club     = $entry ? $entry->club : (string) get_user_meta( $user_id, 'owlm_club', true );
		$contact  = $entry ? $entry->contact_name : wp_get_current_user()->display_name;
		$phone    = $entry ? $entry->contact_phone : (string) get_user_meta( $user_id, 'owlm_phone', true );
		$email    = $entry && ! empty( $entry->contact_email ) ? $entry->contact_email : wp_get_current_user()->user_email;
		$note     = $entry ? (string) $entry->note : '';
		$teams    = $entry ? array_filter( explode( ',', (string) $entry->team_types ) ) : array();
		$paid     = $entry ? (int) $entry->paid_slots : 0;
		$invoiced = $entry ? OWLM_Invoice::pending_slots( $entry ) : 0;
		$lifters  = $entry ? array_map( 'get_object_vars', OWLM_Registrations::get_lifters( $entry->id ) ) : array();
		$posted   = false;
		$officials = $entry ? array_map( 'get_object_vars', OWLM_Registrations::get_officials( $entry->id ) ) : array();

		// Visa det användaren skrev om sparandet misslyckades.
		if ( ! empty( $flash['posted'] ) && (int) $flash['posted']['competition'] === $c['id'] ) {
			$p       = $flash['posted'];
			$club    = $p['club'];
			$contact = $p['contact_name'];
			$phone   = $p['contact_phone'];
			$email   = $p['contact_email'] ?? $email;
			$note    = $p['note'];
			$teams   = $p['team_types'];
			$lifters   = $p['lifters'];
			$officials = $p['officials'] ?? array();
			$posted    = true;
		}
		if ( ! $lifters && $open && 0 !== $room ) {
			$lifters = array( array() );
		}

		$needs_class = OWLM_Data::MODE_NONE !== $c['weight_mode'];
		$youth       = OWLM_Data::MODE_YOUTH === $c['weight_mode'];
		$disabled    = $open ? '' : ' disabled';

		ob_start();
		?>
		<div class="owlm">
			<p><a href="<?php echo esc_url( self::list_url() ); ?>" class="owlm-back">← Alla tävlingar</a></p>
			<header class="owlm-head">
				<h2><?php echo esc_html( $c['title'] ); ?></h2>
				<p class="owlm-meta"><?php echo esc_html( self::date_place( $c ) ); ?></p>
				<?php if ( $c['description'] ) : ?>
					<div class="owlm-desc"><?php echo wp_kses_post( wpautop( $c['description'] ) ); ?></div>
				<?php endif; ?>
			</header>

			<?php self::render_messages( $flash ); ?>

			<?php self::render_whatsapp( OWLM_Competitions::whatsapp_url( $c ) ); ?>

			<?php if ( self::can_see_overview( $c, $user_id ) ) : ?>
				<p class="owlm-overview-link"><a class="owlm-btn" href="<?php echo esc_url( self::overview_url( $c['id'] ) ); ?>">Se alla anmälda</a></p>
			<?php endif; ?>

			<?php if ( ! $open ) : ?>
				<p class="owlm-notice"><?php echo OWLM_Competitions::deadline_passed( $c ) ? 'Sista anmälningsdagen har passerat, så anmälan är stängd.' : 'Anmälan är stängd för ändringar.'; ?> Kontakta arrangören om något behöver rättas.</p>
				<?php
				$owed = $entry ? max( 0, count( $lifters ) - $paid - $invoiced ) : 0;
				if ( $owed > 0 && $c['price'] > 0 && OWLM_WooCommerce::active() && ! self::$preview ) :
					?>
				<p><a class="owlm-btn owlm-btn--primary owlm-btn--pay" href="<?php echo esc_url( OWLM_Account::pay_url( $entry ) ); ?>">Betala <?php echo (int) $owed; ?> <?php echo 1 === $owed ? 'obetald plats' : 'obetalda platser'; ?></a></p>
				<?php endif; ?>
			<?php endif; ?>

			<form method="post" class="owlm-form" novalidate data-paid="<?php echo (int) ( $paid + $invoiced ); ?>">
				<?php wp_nonce_field( 'owlm_save_' . $c['id'], 'owlm_nonce' ); ?>
				<input type="hidden" name="owlm_action" value="save">
				<input type="hidden" name="competition" value="<?php echo (int) $c['id']; ?>">

				<fieldset class="owlm-section">
					<legend>Förening</legend>
					<div class="owlm-grid">
						<?php echo OWLM_Account::club_field( $club, $disabled ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<label>Kontaktperson<input type="text" name="contact_name" value="<?php echo esc_attr( $contact ); ?>" required autocomplete="name"<?php echo $disabled; ?>></label>
						<label>E-post till kontaktpersonen<input type="email" name="contact_email" value="<?php echo esc_attr( $email ); ?>" required autocomplete="email" autocapitalize="off" spellcheck="false"<?php echo $disabled; ?>></label>
						<label>Telefon<input type="tel" name="contact_phone" value="<?php echo esc_attr( $phone ); ?>" autocomplete="tel"<?php echo $disabled; ?>></label>
					</div>
				</fieldset>

				<?php if ( '1' === $c['team_types'] && OWLM_Data::team_types() ) : ?>
				<fieldset class="owlm-section">
					<legend>Lag som föreningen har betalat för</legend>
					<p class="owlm-hint">Bara som information. Vilka lyftare som ingår i laget bestäms senare.</p>
					<div class="owlm-checks">
						<?php foreach ( OWLM_Data::team_types() as $key => $label ) : ?>
							<label class="owlm-check"><input type="checkbox" name="team_types[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $teams, true ) ); ?><?php echo $disabled; ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</div>
				</fieldset>
				<?php endif; ?>

				<fieldset class="owlm-section">
					<legend>Lyftare</legend>
					<p class="owlm-hint">Skriv licensnumret så fylls namn och födelsedatum i från STF:s licenslista.</p>
					<?php
					if ( $open && null !== $room ) :
						$free = max( 0, $room - count( $lifters ) );
						?>
						<p class="owlm-spots<?php echo $free ? '' : ' owlm-spots--full'; ?>" data-owlm-room-msg data-cap="<?php echo (int) $c['capacity']; ?>">
							<?php
							echo esc_html(
								$free
									? sprintf( 'Du kan lägga till %d lyftare till. Tävlingen tar emot %d lyftare.', $free, $c['capacity'] )
									: sprintf( 'Fler lyftare får inte plats. Tävlingen tar emot %d lyftare.', $c['capacity'] )
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( $open && $lifters && ! empty( $lifters[0]['id'] ) ) : ?>
						<p class="owlm-pb-all"><button type="button" class="owlm-btn" data-owlm-pb-all>Hämta PB och senaste startvikter för alla</button> <small data-owlm-pb-all-msg>Från STF:s resultat på tavling.tyngdlyftning.com. PB fylls i, startvikterna visas som förslag. Kontrollera och tryck Spara.</small></p>
					<?php endif; ?>
					<ol class="owlm-lifters" data-owlm-lifters>
						<?php
						foreach ( $lifters as $i => $l ) {
							self::render_lifter( $i, $l, $needs_class, $youth, $open, ! $posted && ! empty( $l['id'] ) );
						}
						?>
					</ol>
					<template data-owlm-template>
						<?php self::render_lifter( '__i__', array(), $needs_class, $youth, true ); ?>
					</template>
					<?php if ( $open ) : ?>
						<button type="button" class="owlm-btn" data-owlm-add>+ Lägg till lyftare</button>
					<?php endif; ?>
				</fieldset>

				<?php if ( '1' === $c['officials'] ) : ?>
				<fieldset class="owlm-section">
					<legend>Domare</legend>
					<p class="owlm-hint">Domare anmäls kostnadsfritt.<?php echo $c['judge_discount'] > 0 ? esc_html( sprintf( ' Lyftare som också dömer får %s kr rabatt, fyll i domarnumret på lyftaren.', self::money( $c['judge_discount'] ) ) ) : ''; ?></p>
					<ol class="owlm-lifters" data-owlm-officials>
						<?php
						foreach ( $officials as $i => $o ) {
							self::render_official( $i, $o, $open, ! $posted && ! empty( $o['id'] ) );
						}
						?>
					</ol>
					<template data-owlm-official-template>
						<?php self::render_official( '__i__', array(), true ); ?>
					</template>
					<?php if ( $open ) : ?>
						<button type="button" class="owlm-btn" data-owlm-add-official>+ Lägg till domare</button>
					<?php endif; ?>
				</fieldset>
				<?php endif; ?>

				<datalist id="owlm-coaches">
					<?php foreach ( array_unique( array_filter( array_column( $lifters, 'coach' ) ) ) as $coach ) : ?>
						<option value="<?php echo esc_attr( $coach ); ?>">
					<?php endforeach; ?>
				</datalist>

				<fieldset class="owlm-section">
					<legend>Övrigt</legend>
					<label>Meddelande till arrangören<textarea name="note" rows="3"<?php echo $disabled; ?>><?php echo esc_textarea( $note ); ?></textarea></label>
				</fieldset>

				<?php if ( $open ) : ?>
				<div class="owlm-summary" data-owlm-summary aria-live="polite">
					<div>
						<strong data-owlm-count>0</strong> lyftare,
						<strong><?php echo (int) $paid; ?></strong> betalda platser<?php echo $invoiced ? ', <strong>' . (int) $invoiced . '</strong> på obetald faktura' : ''; ?>.
						<span data-owlm-due></span>
					</div>
					<?php if ( self::$preview ) : ?>
					<button type="button" class="owlm-btn owlm-btn--primary" disabled>Förhandsvisning, går inte att spara</button>
					<?php else : ?>
					<button type="submit" class="owlm-btn owlm-btn--primary" data-owlm-submit>Spara anmälan</button>
					<?php endif; ?>
				</div>
				<?php endif; ?>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * En lyftare i anmälan.
	 *
	 * @param bool $compact Sparad lyftare: en kort rad med startvikter och PB, övrigt bakom Ändra.
	 */
	private static function render_lifter( $i, array $l, $needs_class, $youth, $editable, $compact = false ) {
		$v = static function ( $key ) use ( $l ) {
			return isset( $l[ $key ] ) && null !== $l[ $key ] ? (string) $l[ $key ] : '';
		};
		$name     = static function ( $field ) use ( $i ) {
			return 'lifters[' . $i . '][' . $field . ']';
		};
		$dis      = $editable ? '' : ' disabled';
		$gender   = $v( 'gender' ) ? $v( 'gender' ) : 'M';
		$status   = $v( 'license_status' );
		$ordered  = OWLM_Registrations::LICENSE_ORDERED === $status || ! empty( $l['license_ordered'] );
		$total    = ( (int) $v( 'snatch_decl' ) && (int) $v( 'cj_decl' ) ) ? (int) $v( 'snatch_decl' ) + (int) $v( 'cj_decl' ) : '';
		?>
		<li class="owlm-lifter<?php echo $compact ? ' owlm-lifter--compact' : ''; ?>" data-owlm-lifter>
			<input type="hidden" name="<?php echo esc_attr( $name( 'id' ) ); ?>" value="<?php echo esc_attr( $v( 'id' ) ); ?>">
			<div class="owlm-lifter__head">
				<span class="owlm-lifter__no" data-owlm-no></span>
				<span class="owlm-lifter__name" data-owlm-name><?php echo esc_html( trim( $v( 'first_name' ) . ' ' . $v( 'last_name' ) ) ); ?></span>
				<?php if ( $compact ) : ?>
					<?php // Licensstatus visas på raden under namnet i den kompakta listan. ?>
				<?php elseif ( OWLM_Registrations::LICENSE_ORDERED === $status ) : ?>
					<span class="owlm-badge owlm-badge--warn">Licens beställd</span>
				<?php elseif ( OWLM_Registrations::LICENSE_OK === $status ) : ?>
					<span class="owlm-badge owlm-badge--ok">Licens OK</span>
				<?php endif; ?>
				<?php if ( $editable && $compact ) : ?>
					<button type="button" class="owlm-link owlm-lifter__edit" data-owlm-more-toggle aria-expanded="false">Ändra</button>
				<?php endif; ?>
				<?php if ( $editable ) : ?>
					<button type="button" class="owlm-icon" data-owlm-remove aria-label="Ta bort lyftare">✕</button>
				<?php endif; ?>
			</div>
			<?php if ( $compact ) : ?>
				<p class="owlm-lifter__meta">
					<?php if ( OWLM_Registrations::LICENSE_ORDERED === $status ) : ?>
						<span class="owlm-lic owlm-lic--warn">Licens beställd</span> ·
					<?php elseif ( OWLM_Registrations::LICENSE_OK === $status ) : ?>
						<span class="owlm-lic owlm-lic--ok">Licens OK</span> ·
					<?php endif; ?>
					<?php echo esc_html( self::lifter_meta( $l ) ); ?>
				</p>
				<div class="owlm-grid owlm-grid--kg owlm-grid--compact">
					<label>Ryck<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'snatch_decl' ) ); ?>" value="<?php echo esc_attr( $v( 'snatch_decl' ) ); ?>" inputmode="numeric" data-owlm-sn<?php echo $dis; ?>></label>
					<label>Stöt<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'cj_decl' ) ); ?>" value="<?php echo esc_attr( $v( 'cj_decl' ) ); ?>" inputmode="numeric" data-owlm-cj<?php echo $dis; ?>></label>
					<label>Total<output data-owlm-total><?php echo esc_html( (string) $total ); ?></output></label>
					<label>PB ryck<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'pb_snatch' ) ); ?>" value="<?php echo esc_attr( $v( 'pb_snatch' ) ); ?>" inputmode="numeric"<?php echo $dis; ?>></label>
					<label>PB stöt<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'pb_cj' ) ); ?>" value="<?php echo esc_attr( $v( 'pb_cj' ) ); ?>" inputmode="numeric"<?php echo $dis; ?>></label>
					<label>PB total<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'pb_total' ) ); ?>" value="<?php echo esc_attr( $v( 'pb_total' ) ); ?>" inputmode="numeric"<?php echo $dis; ?>></label>
				</div>
				<?php if ( $editable ) : ?>
					<div class="owlm-suggest" data-owlm-suggest hidden></div>
					<?php self::render_pb_fetch(); ?>
				<?php endif; ?>
				<?php if ( '' !== $v( 'judge_nr' ) ) : ?>
					<?php self::render_judge_compact( $name, 'judge_slot', 'judge_', $v( 'judge_slot' ), $v( 'judge_lunch' ), $v( 'judge_allergies' ), $dis, 'Dömer ' . $v( 'judge_nr' ) ); ?>
				<?php endif; ?>
				<div class="owlm-more" data-owlm-more hidden>
			<?php endif; ?>
			<?php if ( $editable && '' === (string) $v( 'license' ) && '' === (string) $v( 'last_name' ) ) : ?>
				<?php self::render_search(); ?>
			<?php endif; ?>
			<div class="owlm-grid">
				<label>Licensnummer
					<input type="text" name="<?php echo esc_attr( $name( 'license' ) ); ?>" value="<?php echo esc_attr( $v( 'license' ) ); ?>" inputmode="text" autocomplete="off" data-owlm-license<?php echo $dis; ?>>
					<small class="owlm-license-msg" data-owlm-license-msg></small>
				</label>
				<label class="owlm-check owlm-check--inline"><input type="checkbox" name="<?php echo esc_attr( $name( 'license_ordered' ) ); ?>" value="1" <?php checked( $ordered ); ?><?php echo $dis; ?>> Licens beställd</label>
				<label>Förnamn<input type="text" name="<?php echo esc_attr( $name( 'first_name' ) ); ?>" value="<?php echo esc_attr( $v( 'first_name' ) ); ?>" data-owlm-first autocomplete="off"<?php echo $dis; ?>></label>
				<label>Efternamn<input type="text" name="<?php echo esc_attr( $name( 'last_name' ) ); ?>" value="<?php echo esc_attr( $v( 'last_name' ) ); ?>" data-owlm-last autocomplete="off"<?php echo $dis; ?>></label>
				<label>Födelsedatum<input type="date" name="<?php echo esc_attr( $name( 'birth_date' ) ); ?>" value="<?php echo esc_attr( $v( 'birth_date' ) ); ?>" data-owlm-birth<?php echo $dis; ?>></label>
				<label>Kön
					<select name="<?php echo esc_attr( $name( 'gender' ) ); ?>" data-owlm-gender<?php echo $dis; ?>>
						<option value="M" <?php selected( $gender, 'M' ); ?>>Man</option>
						<option value="F" <?php selected( $gender, 'F' ); ?>>Kvinna</option>
					</select>
				</label>
				<?php if ( $needs_class ) : ?>
				<label>Viktklass
					<select name="<?php echo esc_attr( $name( 'weight_class' ) ); ?>" data-owlm-class data-value="<?php echo esc_attr( $v( 'weight_class' ) ); ?>"<?php echo $dis; ?>>
						<option value="">Välj</option>
						<?php foreach ( array_keys( OWLM_Data::weight_classes( $gender, $youth ) ) as $label ) : ?>
							<option value="<?php echo esc_attr( $label ); ?>" <?php selected( $v( 'weight_class' ), (string) $label ); ?>><?php echo esc_html( $label ); ?> kg</option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php endif; ?>
				<label>Annan förening<input type="text" name="<?php echo esc_attr( $name( 'club' ) ); ?>" value="<?php echo esc_attr( $v( 'club' ) ); ?>" placeholder="Samma som ovan"<?php echo $dis; ?>></label>
			</div>
			<?php if ( ! $compact ) : ?>
			<div class="owlm-grid owlm-grid--kg">
				<label>Startvikt ryck<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'snatch_decl' ) ); ?>" value="<?php echo esc_attr( $v( 'snatch_decl' ) ); ?>" inputmode="numeric" data-owlm-sn<?php echo $dis; ?>></label>
				<label>Startvikt stöt<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'cj_decl' ) ); ?>" value="<?php echo esc_attr( $v( 'cj_decl' ) ); ?>" inputmode="numeric" data-owlm-cj<?php echo $dis; ?>></label>
				<label>Anmäld total<output data-owlm-total><?php echo esc_html( (string) $total ); ?></output></label>
			</div>
			<?php if ( $editable ) : ?>
				<div class="owlm-suggest" data-owlm-suggest hidden></div>
			<?php endif; ?>
			<details class="owlm-pb"<?php echo ( $v( 'pb_snatch' ) || $v( 'pb_cj' ) || $v( 'pb_total' ) ) ? ' open' : ''; ?>>
				<summary>Tävlingspers</summary>
				<div class="owlm-grid owlm-grid--kg">
					<label>PB ryck<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'pb_snatch' ) ); ?>" value="<?php echo esc_attr( $v( 'pb_snatch' ) ); ?>" inputmode="numeric"<?php echo $dis; ?>></label>
					<label>PB stöt<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'pb_cj' ) ); ?>" value="<?php echo esc_attr( $v( 'pb_cj' ) ); ?>" inputmode="numeric"<?php echo $dis; ?>></label>
					<label>PB total<input type="number" min="1" max="499" name="<?php echo esc_attr( $name( 'pb_total' ) ); ?>" value="<?php echo esc_attr( $v( 'pb_total' ) ); ?>" inputmode="numeric"<?php echo $dis; ?>></label>
				</div>
				<?php if ( $editable ) : ?>
					<?php self::render_pb_fetch(); ?>
				<?php endif; ?>
			</details>
			<?php endif; ?>
			<div class="owlm-grid">
				<label>Coach<input type="text" name="<?php echo esc_attr( $name( 'coach' ) ); ?>" value="<?php echo esc_attr( $v( 'coach' ) ); ?>" list="owlm-coaches" autocomplete="off"<?php echo $dis; ?>></label>
				<label>Domarnummer<input type="text" name="<?php echo esc_attr( $name( 'judge_nr' ) ); ?>" value="<?php echo esc_attr( $v( 'judge_nr' ) ); ?>" autocomplete="off" data-owlm-judge<?php echo $dis; ?>></label>
			</div>
			<div class="owlm-judgeq" data-owlm-judgeq hidden></div>
			<?php if ( ! ( $compact && '' !== $v( 'judge_nr' ) ) ) : ?>
				<?php self::render_slot( $name( 'judge_slot' ), $v( 'judge_slot' ), $dis, '' === $v( 'judge_nr' ), 'Kan döma' ); ?>
				<?php self::render_diet( $name, 'judge_', $v( 'judge_lunch' ), $v( 'judge_allergies' ), $dis, '' === $v( 'judge_nr' ) ); ?>
			<?php endif; ?>
			<label class="owlm-check"><input type="checkbox" name="<?php echo esc_attr( $name( 'out_of_competition' ) ); ?>" value="1" <?php checked( ! empty( $l['out_of_competition'] ) ); ?><?php echo $dis; ?>> Tävlar utom tävlan</label>
			<?php if ( $compact ) : ?>
				</div>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * Knapp som hämtar tävlings-PB från resultatportalen till raden.
	 */
	private static function render_pb_fetch() {
		?>
		<div class="owlm-pbfetch"><button type="button" class="owlm-link" data-owlm-pb>Hämta PB och senaste startvikter</button> <small data-owlm-pb-msg aria-live="polite"></small></div>
		<?php
	}

	/**
	 * Kort rad under namnet i den kompakta listan, t.ex. "Född 1990 · Spårvägens TLK · 81 kg · Domare".
	 */
	private static function lifter_meta( array $l ) {
		$parts = array();
		if ( ! empty( $l['birth_date'] ) ) {
			$parts[] = 'Född ' . substr( (string) $l['birth_date'], 0, 4 );
		}
		if ( ! empty( $l['club'] ) ) {
			$parts[] = (string) $l['club'];
		}
		if ( ! empty( $l['weight_class'] ) ) {
			$parts[] = $l['weight_class'] . ' kg';
		}
		if ( ! empty( $l['judge_nr'] ) ) {
			$parts[] = 'Dömer';
		}
		if ( ! empty( $l['out_of_competition'] ) ) {
			$parts[] = 'Utom tävlan';
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Sökruta i licenslistan överst på en ny lyftare. Fälten saknar name och skickas inte.
	 */
	/**
	 * Sökruta överst på en ny lyftare eller domare. Fälten saknar name och skickas inte.
	 *
	 * @param string $kind lifter eller judge.
	 */
	private static function render_search( $kind = 'lifter' ) {
		static $options = null;
		if ( null === $options ) {
			$options = '<option value="">Alla föreningar</option>';
			foreach ( OWLM_Data::clubs_by_district() as $district => $clubs ) {
				$options .= '<optgroup label="' . esc_attr( $district ) . '">';
				foreach ( $clubs as $club ) {
					$options .= '<option value="' . esc_attr( $club ) . '">' . esc_html( $club ) . '</option>';
				}
				$options .= '</optgroup>';
			}
		}
		$judge = 'judge' === $kind;
		$texts = $judge
			? array(
				'label' => 'Sök i domarregistret',
				'hint'  => 'Förnamn, efternamn eller förening',
				'none'  => 'Personen finns inte i STF:s domarregister. Bara domare med licens kan anmälas som domare.',
				'empty' => 'Domarregistret är inte inläst än. Skriv domarnumret själv.',
			)
			: array(
				'label' => 'Sök i licenslistan',
				'hint'  => 'Skriv minst tre bokstäver',
				'none'  => 'Hittar du inte lyftaren? Då behöver hen ansöka om licens hos STF. Du kan ändå anmäla lyftaren och fylla i uppgifterna själv.',
				'empty' => 'Licenslistan är inte inläst än. Fyll i uppgifterna själv.',
			);
		?>
		<div class="owlm-search" data-owlm-search="<?php echo esc_attr( $judge ? 'judge' : 'lifter' ); ?>" data-msg-none="<?php echo esc_attr( $texts['none'] ); ?>" data-msg-empty="<?php echo esc_attr( $texts['empty'] ); ?>">
			<div class="owlm-grid owlm-grid--2">
				<label><?php echo esc_html( $texts['label'] ); ?><input type="search" placeholder="<?php echo esc_attr( $texts['hint'] ); ?>" autocomplete="off" autocapitalize="words" enterkeyhint="search" data-owlm-search-q></label>
				<label>Förening<select data-owlm-search-club><?php echo $options; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- byggd med esc_ ovan. ?></select></label>
			</div>
			<ul class="owlm-hits" data-owlm-hits aria-live="polite"></ul>
			<div class="owlm-nohit" data-owlm-nohit hidden>
				<p data-owlm-nohit-msg></p>
				<button type="button" class="owlm-btn" data-owlm-manual><?php echo $judge ? 'Skriv in själv' : 'Fyll i för hand'; ?></button>
			</div>
		</div>
		<?php
	}

	private static function render_official( $i, array $o, $editable, $compact = false ) {
		$v    = static function ( $key ) use ( $o ) {
			return isset( $o[ $key ] ) && null !== $o[ $key ] ? (string) $o[ $key ] : '';
		};
		$name = static function ( $field ) use ( $i ) {
			return 'officials[' . $i . '][' . $field . ']';
		};
		$dis  = $editable ? '' : ' disabled';
		?>
		<li class="owlm-lifter owlm-official<?php echo $compact ? ' owlm-lifter--compact' : ''; ?>" data-owlm-official>
			<input type="hidden" name="<?php echo esc_attr( $name( 'id' ) ); ?>" value="<?php echo esc_attr( $v( 'id' ) ); ?>">
			<div class="owlm-lifter__head">
				<span class="owlm-lifter__name" data-owlm-name><?php echo esc_html( trim( $v( 'first_name' ) . ' ' . $v( 'last_name' ) ) ); ?></span>
				<?php if ( ! $compact ) : ?>
					<span class="owlm-badge" data-owlm-level<?php echo $v( 'level' ) ? '' : ' hidden'; ?>><?php echo esc_html( $v( 'level' ) ); ?></span>
				<?php endif; ?>
				<?php if ( $editable && $compact ) : ?>
					<button type="button" class="owlm-link owlm-lifter__edit" data-owlm-more-toggle aria-expanded="false">Ändra</button>
				<?php endif; ?>
				<?php if ( $editable ) : ?>
					<button type="button" class="owlm-icon" data-owlm-remove aria-label="Ta bort domare">✕</button>
				<?php endif; ?>
			</div>
			<?php if ( $compact ) : ?>
				<p class="owlm-lifter__meta"><?php echo esc_html( implode( ' · ', array_filter( array( $v( 'judge_nr' ), $v( 'level' ), $v( 'availability' ) ) ) ) ); ?></p>
				<?php self::render_judge_compact( $name, 'slot', '', $v( 'slot' ), $v( 'lunch' ), $v( 'allergies' ), $dis, '' ); ?>
				<div class="owlm-more" data-owlm-more hidden>
			<?php endif; ?>
			<?php if ( $editable && '' === $v( 'judge_nr' ) && '' === $v( 'last_name' ) ) : ?>
				<?php self::render_search( 'judge' ); ?>
			<?php endif; ?>
			<div class="owlm-grid">
				<label>Domarnummer<input type="text" name="<?php echo esc_attr( $name( 'judge_nr' ) ); ?>" value="<?php echo esc_attr( $v( 'judge_nr' ) ); ?>" autocomplete="off"<?php echo $dis; ?>></label>
				<label>Förnamn<input type="text" name="<?php echo esc_attr( $name( 'first_name' ) ); ?>" value="<?php echo esc_attr( $v( 'first_name' ) ); ?>" autocomplete="off"<?php echo $dis; ?>></label>
				<label>Efternamn<input type="text" name="<?php echo esc_attr( $name( 'last_name' ) ); ?>" value="<?php echo esc_attr( $v( 'last_name' ) ); ?>" autocomplete="off"<?php echo $dis; ?>></label>
				<label>E-post<input type="email" name="<?php echo esc_attr( $name( 'email' ) ); ?>" value="<?php echo esc_attr( $v( 'email' ) ); ?>" autocomplete="off"<?php echo $dis; ?>></label>
				<label>Telefon<input type="tel" name="<?php echo esc_attr( $name( 'phone' ) ); ?>" value="<?php echo esc_attr( $v( 'phone' ) ); ?>" autocomplete="off"<?php echo $dis; ?>></label>
			</div>
			<?php if ( ! $compact ) : ?>
				<?php self::render_slot( $name( 'slot' ), $v( 'slot' ), $dis, false, 'Kan döma' ); ?>
			<?php endif; ?>
			<label class="owlm-wide">Kommentar om tiden<input type="text" name="<?php echo esc_attr( $name( 'availability' ) ); ?>" value="<?php echo esc_attr( $v( 'availability' ) ); ?>" placeholder="T.ex. måste gå 15.00"<?php echo $dis; ?>></label>
			<?php if ( ! $compact ) : ?>
				<?php self::render_diet( $name, '', $v( 'lunch' ), $v( 'allergies' ), $dis, false ); ?>
			<?php else : ?>
				</div>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * Kort rad för den som dömer: tid på dagen, lunch och allergier.
	 *
	 * @param callable $name       Bygger fältnamn för raden.
	 * @param string   $slot_field Fältet för tid på dagen.
	 * @param string   $prefix     judge_ för lyftare som dömer.
	 * @param string   $title      Rubrik före raden, tom för domare.
	 */
	private static function render_judge_compact( $name, $slot_field, $prefix, $slot, $lunch, $allergies, $dis, $title ) {
		$cfg   = self::$lunch;
		$slot  = OWLM_Schedule::clean_slot( $slot );
		$short = array( 'day' => 'Hela dagen', 'am' => 'Förmiddag', 'pm' => 'Eftermiddag' );
		?>
		<div class="owlm-judgerow<?php echo $title ? ' owlm-judgerow--lifter' : ''; ?>">
			<?php if ( $title ) : ?>
				<span class="owlm-judgerow__title"><?php echo esc_html( $title ); ?></span>
			<?php endif; ?>
			<div class="owlm-grid owlm-grid--judge">
				<label>Kan döma
					<select name="<?php echo esc_attr( $name( $slot_field ) ); ?>"<?php echo $dis; ?>>
						<?php foreach ( OWLM_Schedule::slots() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $slot, $key ); ?>><?php echo esc_html( $short[ $key ] ?? $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php if ( $cfg['ask'] ) : ?>
					<?php
					$options = $cfg['options'];
					if ( '' !== $lunch && ! in_array( $lunch, $options, true ) ) {
						$options[] = $lunch;
					}
					?>
					<label>Lunch
						<select name="<?php echo esc_attr( $name( $prefix . 'lunch' ) ); ?>"<?php echo $dis; ?>>
							<option value="">Välj</option>
							<?php foreach ( $options as $opt ) : ?>
								<option value="<?php echo esc_attr( $opt ); ?>" <?php selected( $lunch, $opt ); ?>><?php echo esc_html( $opt ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label>Allergier<input type="text" name="<?php echo esc_attr( $name( $prefix . 'allergies' ) ); ?>" value="<?php echo esc_attr( $allergies ); ?>" placeholder="<?php echo esc_attr( 'T.ex. ' . mb_strtolower( (string) ( $cfg['allergies'][0] ?? 'nötter' ) ) ); ?>"<?php echo $dis; ?>></label>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Val av när en domare kan döma: hela dagen, bara förmiddag eller bara eftermiddag.
	 */
	private static function render_slot( $field, $value, $dis, $hidden, $legend ) {
		$value = OWLM_Schedule::clean_slot( $value );
		?>
		<fieldset class="owlm-slot" data-owlm-slot<?php echo $hidden ? ' hidden' : ''; ?>>
			<legend><?php echo esc_html( $legend ); ?> <small>(förmiddag = grupper som startar före <?php echo esc_html( str_replace( ':', '.', self::$midday ) ); ?>)</small></legend>
			<?php foreach ( OWLM_Schedule::slots() as $key => $label ) : ?>
				<label><input type="radio" name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( $key ); ?>" <?php checked( $value, $key ); ?><?php echo $dis; ?>> <?php echo esc_html( $label ); ?></label>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}

	/**
	 * Lunchval och allergier för en domare. Alternativen ställs in per tävling.
	 *
	 * @param callable $name   Bygger fältnamn för raden.
	 * @param string   $prefix judge_ för lyftare som dömer.
	 */
	private static function render_diet( $name, $prefix, $lunch, $allergies, $dis, $hidden ) {
		$cfg = self::$lunch;
		if ( ! $cfg['ask'] ) {
			return;
		}
		$options = $cfg['options'];
		if ( '' !== $lunch && ! in_array( $lunch, $options, true ) ) {
			$options[] = $lunch;
		}
		list( $picked, $other ) = OWLM_Data::split_allergies( $allergies, $cfg['allergies'] );
		?>
		<div class="owlm-diet" data-owlm-slot<?php echo $hidden ? ' hidden' : ''; ?>>
			<?php if ( $options ) : ?>
				<fieldset class="owlm-slot">
					<legend>Lunch <small>(vi bjuder domarna på lunch)</small></legend>
					<?php foreach ( $options as $opt ) : ?>
						<label><input type="radio" name="<?php echo esc_attr( $name( $prefix . 'lunch' ) ); ?>" value="<?php echo esc_attr( $opt ); ?>" <?php checked( $lunch, $opt ); ?><?php echo $dis; ?>> <?php echo esc_html( $opt ); ?></label>
					<?php endforeach; ?>
				</fieldset>
			<?php endif; ?>
			<fieldset class="owlm-slot">
				<legend>Allergier</legend>
				<?php foreach ( $cfg['allergies'] as $opt ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( $name( $prefix . 'allergy' ) ); ?>[]" value="<?php echo esc_attr( $opt ); ?>" <?php checked( in_array( $opt, $picked, true ) ); ?><?php echo $dis; ?>> <?php echo esc_html( $opt ); ?></label>
				<?php endforeach; ?>
				<input type="hidden" name="<?php echo esc_attr( $name( $prefix . 'allergy' ) ); ?>[]" value="">
			</fieldset>
			<label class="owlm-wide">Annan allergi<input type="text" name="<?php echo esc_attr( $name( $prefix . 'allergy_other' ) ); ?>" value="<?php echo esc_attr( $other ); ?>" placeholder="T.ex. nötter"<?php echo $dis; ?>></label>
		</div>
		<?php
	}

	private static function render_whatsapp( $url ) {
		if ( ! $url ) {
			return;
		}
		printf(
			'<div class="owlm-whatsapp"><p>Vi rekommenderar att ni går med i vår WhatsApp-grupp. Där kommer information om tävlingen och snabba besked.</p><a class="owlm-btn owlm-btn--whatsapp" href="%s" target="_blank" rel="noopener">Gå med i WhatsApp-gruppen</a></div>',
			esc_url( $url )
		);
	}

	private static function render_club_profile( $user_id ) {
		$club    = (string) get_user_meta( $user_id, 'owlm_club', true );
		$logo_id = (int) get_user_meta( $user_id, 'owlm_logo_id', true );
		?>
		<form method="post" enctype="multipart/form-data" class="owlm-form owlm-section owlm-profile">
			<h3>Föreningsprofil</h3>
			<?php wp_nonce_field( 'owlm_profile', 'owlm_nonce' ); ?>
			<input type="hidden" name="owlm_action" value="profile">
			<div class="owlm-grid">
				<?php echo OWLM_Account::club_field( $club ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<label>Telefon<input type="tel" name="phone" value="<?php echo esc_attr( (string) get_user_meta( $user_id, 'owlm_phone', true ) ); ?>" autocomplete="tel"></label>
			</div>
			<div class="owlm-logo">
				<?php if ( $logo_id ) : ?>
					<?php echo wp_get_attachment_image( $logo_id, 'thumbnail', false, array( 'alt' => 'Klubblogga' ) ); ?>
				<?php endif; ?>
				<label>Klubblogga (PNG, helst kvadratisk)<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>
			</div>
			<button type="submit" class="owlm-btn">Spara profil</button>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Formulärhantering                                                   */
	/* ------------------------------------------------------------------ */

	public static function handle_post() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['owlm_action'] ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url() );
			exit;
		}
		$action = sanitize_key( $_POST['owlm_action'] );
		if ( 'profile' === $action ) {
			self::save_profile();
		} elseif ( 'save' === $action ) {
			self::save_entry();
		}
	}

	private static function save_profile() {
		check_admin_referer( 'owlm_profile', 'owlm_nonce' );
		$user_id = get_current_user_id();
		$club    = OWLM_Account::posted_club( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- saneras i posted_club().
		if ( '' === $club ) {
			self::set_flash( array( 'error' => array( 'Välj vilken förening du tillhör.' ) ) );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : home_url() );
			exit;
		}
		update_user_meta( $user_id, 'owlm_club', $club );
		update_user_meta( $user_id, 'owlm_phone', sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ) );

		$messages = array( 'ok' => array( 'Profilen är sparad.' ) );
		if ( ! empty( $_FILES['logo']['name'] ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$id = media_handle_upload(
				'logo',
				0,
				array(),
				array(
					'test_form' => false,
					'mimes'     => array(
						'png'      => 'image/png',
						'jpg|jpeg' => 'image/jpeg',
						'webp'     => 'image/webp',
					),
				)
			);
			if ( is_wp_error( $id ) ) {
				$messages = array( 'error' => array( 'Loggan kunde inte laddas upp: ' . $id->get_error_message() ) );
			} else {
				$old = (int) get_user_meta( $user_id, 'owlm_logo_id', true );
				update_user_meta( $user_id, 'owlm_logo_id', $id );
				if ( $old && $old !== $id ) {
					wp_delete_attachment( $old, true );
				}
			}
		}
		self::set_flash( $messages );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : home_url() );
		exit;
	}

	private static function save_entry() {
		$competition_id = absint( $_POST['competition'] ?? 0 );
		check_admin_referer( 'owlm_save_' . $competition_id, 'owlm_nonce' );

		$c        = OWLM_Competitions::get( $competition_id );
		$redirect = self::form_url( $competition_id );
		if ( ! $c || ! OWLM_Competitions::is_open( $c ) ) {
			self::set_flash( array( 'error' => array( 'Anmälan till den här tävlingen är stängd.' ) ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$user_id = get_current_user_id();
		$raw     = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- saneras fält för fält nedan.
		$types   = array_intersect( (array) ( $raw['team_types'] ?? array() ), array_keys( OWLM_Data::team_types() ) );
		$entry_data = array(
			'club'          => OWLM_Account::posted_club( $raw ),
			'contact_name'  => sanitize_text_field( $raw['contact_name'] ?? '' ),
			'contact_phone' => sanitize_text_field( $raw['contact_phone'] ?? '' ),
			'contact_email' => sanitize_email( $raw['contact_email'] ?? '' ),
			'team_types'    => array_values( $types ),
			'note'          => sanitize_textarea_field( $raw['note'] ?? '' ),
		);
		$rows  = is_array( $raw['lifters'] ?? null ) ? $raw['lifters'] : array();

		list( $lifters, $row_errors ) = OWLM_Registrations::validate_lifters( $c, $rows );

		$officials      = array();
		$official_errors = array();
		if ( '1' === $c['officials'] ) {
			$orows = is_array( $raw['officials'] ?? null ) ? $raw['officials'] : array();
			list( $officials, $official_errors ) = OWLM_Registrations::validate_officials( $orows );
		}

		$errors = array();
		if ( ! self::is_organizer() ) {
			$own   = OWLM_Registrations::get_entry( $competition_id, $user_id );
			$room  = OWLM_Registrations::spots_left( $c, $own ? $own->id : 0 );
			$have  = $own ? count( OWLM_Registrations::get_lifters( $own->id ) ) : 0;
			$full  = OWLM_Registrations::capacity_error( $c, count( $lifters ), $have, $room );
			if ( $full ) {
				$errors[] = $full;
			}
			$errors = array_merge(
				$errors,
				OWLM_Registrations::duplicate_errors(
					$lifters,
					$officials,
					OWLM_Registrations::lifters_for_competition( $competition_id ),
					OWLM_Registrations::officials_for_competition( $competition_id ),
					OWLM_Registrations::entries_for_competition( $competition_id ),
					$own ? (int) $own->id : 0
				)
			);
		}
		if ( '' === $entry_data['club'] ) {
			$errors[] = 'Välj vilken förening ni anmäler för.';
		}
		if ( '' === $entry_data['contact_name'] ) {
			$errors[] = 'Fyll i kontaktperson.';
		}
		if ( ! is_email( $entry_data['contact_email'] ) ) {
			$errors[] = 'Fyll i en giltig e-postadress till kontaktpersonen.';
		}
		foreach ( $row_errors as $n => $errs ) {
			foreach ( $errs as $err ) {
				$errors[] = $n ? sprintf( 'Lyftare %d: %s', $n, $err ) : $err;
			}
		}

		foreach ( $official_errors as $n => $errs ) {
			foreach ( $errs as $err ) {
				$errors[] = sprintf( 'Domare %d: %s', $n, $err );
			}
		}

		if ( $errors ) {
			$posted                = $entry_data;
			$posted['officials']   = $officials;
			$posted['competition'] = $competition_id;
			$posted['lifters']     = array_map(
				static function ( $l ) {
					$l['license_ordered'] = OWLM_Registrations::LICENSE_ORDERED === $l['license_status'];
					return $l;
				},
				$lifters
			);
			self::set_flash( array( 'error' => $errors, 'posted' => $posted ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$entry_id = OWLM_Registrations::upsert_entry( $competition_id, $user_id, $entry_data );
		OWLM_Registrations::save_lifters( $entry_id, $competition_id, $entry_data['club'], $lifters );
		if ( '1' === $c['officials'] ) {
			OWLM_Registrations::save_officials( $entry_id, $competition_id, $officials );
		}
		foreach ( array( 'owlm_club' => 'club', 'owlm_phone' => 'contact_phone' ) as $meta => $field ) {
			if ( ! get_user_meta( $user_id, $meta, true ) && '' !== $entry_data[ $field ] ) {
				update_user_meta( $user_id, $meta, $entry_data[ $field ] );
			}
		}

		$entry = OWLM_Registrations::get_entry_by_id( $entry_id );
		// Platser som redan ligger på en obetald faktura ska inte faktureras igen.
		$due   = max( 0, OWLM_Registrations::unpaid_count( $entry, count( $lifters ) ) - OWLM_Invoice::pending_slots( $entry ) );

		do_action( 'owlm_entry_saved', $entry, $c, $lifters );

		if ( $due > 0 ) {
			if ( $c['price'] <= 0 ) {
				// Gratis tävling: platserna räknas som betalda direkt.
				OWLM_Registrations::add_paid_slots( $entry_id, $due );
			} elseif ( OWLM_WooCommerce::active() ) {
				$url = OWLM_WooCommerce::checkout_for( $entry, $c, $due );
				if ( $url ) {
					wp_safe_redirect( $url );
					exit;
				}
				self::set_flash( array( 'error' => array( 'Anmälan är sparad men betalningen kunde inte startas. Försök igen eller kontakta arrangören.' ) ) );
				wp_safe_redirect( $redirect );
				exit;
			} else {
				self::set_flash( array( 'ok' => array( sprintf( 'Anmälan är sparad. %d lyftare väntar på betalning, arrangören hör av sig.', $due ) ) ) );
				wp_safe_redirect( $redirect );
				exit;
			}
		}

		$saved = 'Anmälan är sparad.';
		if ( OWLM_Account::confirmation_enabled() ) {
			$to = array_unique( array_filter( array( strtolower( wp_get_current_user()->user_email ), strtolower( $entry_data['contact_email'] ) ) ) );
			$saved .= ' En bekräftelse med länk hit har skickats till ' . implode( ' och ', $to ) . '.';
		}
		self::set_flash( array( 'ok' => array( $saved ) ) );
		wp_safe_redirect( $redirect );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Hjälpfunktioner                                                     */
	/* ------------------------------------------------------------------ */

	public static function list_url() {
		$page = (int) get_option( 'owlm_page_id' );
		return $page ? get_permalink( $page ) : home_url( '/' );
	}

	public static function overview_url( $competition_id ) {
		return add_query_arg( self::OVERVIEW_ARG, 1, self::form_url( $competition_id ) );
	}

	/**
	 * Översikten är till för föreningar som själva har anmält. Arrangören ser den alltid.
	 */
	public static function can_see_overview( array $c, $user_id ) {
		$mode = OWLM_Competitions::visibility( $c );
		if ( 'public' === $mode ) {
			return true;
		}
		if ( ! $user_id ) {
			return false;
		}
		if ( user_can( $user_id, 'edit_others_posts' ) ) {
			return true;
		}
		return 'clubs' === $mode && (bool) OWLM_Registrations::get_entry( $c['id'], $user_id );
	}

	/**
	 * Alla anmälda: antal per förening och lyftare med startvikter och tävlings-PB.
	 */
	private static function render_overview( array $c ) {
		if ( ! is_user_logged_in() && ! self::can_see_overview( $c, 0 ) ) {
			return self::login_prompt( self::overview_url( $c['id'] ), 'Logga in med föreningens konto för att se vilka som är anmälda.' );
		}
		self::enqueue();
		$back = '<p><a href="' . esc_url( self::list_url() ) . '" class="owlm-back">← Alla tävlingar</a>' . ( OWLM_Competitions::is_open( $c ) ? ' · <a href="' . esc_url( self::form_url( $c['id'] ) ) . '">Anmäl lyftare</a>' : '' ) . '</p>';
		if ( ! self::can_see_overview( $c, get_current_user_id() ) ) {
			return '<div class="owlm">' . $back . '<p class="owlm-notice">Översikten visas för föreningar som har anmält lyftare till tävlingen.</p></div>';
		}
		$entries = array();
		foreach ( OWLM_Registrations::entries_for_competition( $c['id'] ) as $e ) {
			$entries[ (int) $e->id ] = $e;
		}
		$rows    = array();
		$clubs   = array();
		$grouped = false;
		$all     = OWLM_Registrations::lifters_for_competition( $c['id'] );
		$records = self::overview_records( $all );
		foreach ( $all as $l ) {
			$club = '' !== (string) $l->club ? $l->club : ( isset( $entries[ (int) $l->entry_id ] ) ? $entries[ (int) $l->entry_id ]->club : '' );
			$club = OWLM_Data::nice_name( OWLM_Data::canonical_club( $club ) );
			$rows[] = array(
				'name'    => trim( $l->first_name . ' ' . $l->last_name ),
				'club'    => $club,
				'gender'  => 'F' === $l->gender ? 'F' : 'M',
				'sn'      => (int) $l->snatch_decl,
				'cj'      => (int) $l->cj_decl,
				'total'   => (int) $l->snatch_decl + (int) $l->cj_decl,
				'pb'      => array( (int) $l->pb_snatch, (int) $l->pb_cj, (int) $l->pb_total ),
				'ooc'     => (bool) $l->out_of_competition,
				'session' => (int) ( $l->session_id ?? 0 ),
				'rec'     => $records[ (int) $l->id ] ?? null,
			);
			$clubs[ $club ] = ( $clubs[ $club ] ?? 0 ) + 1;
			$grouped        = $grouped || ! empty( $l->session_id );
		}
		ksort( $clubs, SORT_LOCALE_STRING );
		// Lägst anmäld total först, som en startlista.
		usort(
			$rows,
			static function ( $a, $b ) {
				return $a['total'] <=> $b['total'] ?: strcmp( $a['name'], $b['name'] );
			}
		);
		$settings = OWLM_Schedule::settings( $c['id'] );
		$sessions = $grouped && ! empty( $settings['published'] ) ? OWLM_Schedule::sessions( $c['id'] ) : array();

		ob_start();
		echo '<div class="owlm owlm-overview">';
		echo $back; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapad ovan.
		printf( '<header class="owlm-head"><h2>%s %s</h2><p class="owlm-meta">%s</p></header>', $sessions ? 'Startlista' : 'Anmälda till', esc_html( $c['title'] ), esc_html( self::date_place( $c ) ) );
		if ( ! $rows ) {
			echo '<p class="owlm-empty">Inga lyftare är anmälda än.</p></div>';
			return ob_get_clean();
		}
		printf( '<p class="owlm-overview-sum"><strong>%d</strong> lyftare från <strong>%d</strong> %s</p>', count( $rows ), count( $clubs ), 1 === count( $clubs ) ? 'förening' : 'föreningar' );
		if ( $records ) {
			$n = count( $records );
			printf(
				'<p class="owlm-rec-sum">%s <span class="owlm-rec owlm-rec--sr">SR</span> svenskt rekord <span class="owlm-rec owlm-rec--dr">DR</span> distriktsrekord<small>Enligt STF:s resultatportal, i de viktklasser som gäller nu.</small></p>',
				esc_html( sprintf( '%d av lyftarna innehar rekord.', $n ) )
			);
		}

		// Lag som varje förening har anmält, i samma ordning som i inställningarna.
		$club_teams = array();
		if ( '1' === (string) $c['team_types'] ) {
			$types = OWLM_Data::team_types();
			foreach ( $entries as $e ) {
				$key = OWLM_Data::nice_name( OWLM_Data::canonical_club( (string) $e->club ) );
				foreach ( array_filter( explode( ',', (string) $e->team_types ) ) as $t ) {
					if ( isset( $types[ $t ] ) ) {
						$club_teams[ $key ][ $t ] = true;
					}
				}
			}
			foreach ( $club_teams as $key => $set ) {
				$club_teams[ $key ] = array_values( array_intersect_key( $types, $set ) );
			}
		}

		echo '<ul class="owlm-clubcount">';
		foreach ( $clubs as $club => $n ) {
			$teams = $club_teams[ $club ] ?? array();
			printf(
				'<li><span>%s%s</span><strong>%d</strong></li>',
				esc_html( '' !== $club ? $club : 'Okänd förening' ),
				$teams ? '<small class="owlm-clubteams">Lag: ' . esc_html( implode( ', ', $teams ) ) . '</small>' : '',
				(int) $n
			);
		}
		echo '</ul>';

		if ( $sessions ) {
			// Startlista: en tabell per grupp i körschemats ordning.
			$known = array();
			foreach ( $sessions as $x ) {
				$known[ (int) $x->id ] = true;
				$list  = array_values(
					array_filter(
						$rows,
						static function ( $r ) use ( $x ) {
							return $r['session'] === (int) $x->id;
						}
					)
				);
				if ( ! $list ) {
					continue;
				}
				$when = array();
				if ( $x->weighin_at ) {
					$when[] = 'invägning ' . OWLM_Schedule::time_of( $x->weighin_at );
				}
				if ( $x->start_at ) {
					$when[] = 'defilering ca ' . OWLM_Schedule::time_of( OWLM_Schedule::parade_at( (string) $x->start_at, OWLM_Schedule::settings( (int) $x->competition_id ) ) );
					$when[] = 'start ca ' . OWLM_Schedule::time_of( $x->start_at );
				}
				printf( '<h3>Grupp %s <small>%d lyftare%s</small></h3>', esc_html( $x->name ), count( $list ), $when ? esc_html( ', ' . implode( ', ', $when ) ) : '' );
				self::overview_table( $list, 0, false );
			}
			$rest = array_values(
				array_filter(
					$rows,
					static function ( $r ) use ( $known ) {
						return ! isset( $known[ $r['session'] ] );
					}
				)
			);
			if ( $rest ) {
				printf( '<h3>Inte indelade än <small>%d</small></h3>', count( $rest ) );
				self::overview_table( $rest, 0, false );
			}
		} else {
			$band = (int) $c['band_size'];
			echo '<div class="owlm-sortbar" role="group" aria-label="Sortera"><span>Sortera:</span>';
			foreach ( array( 'total' => 'Total', 'sn' => 'Ryck', 'cj' => 'Stöt', 'club' => 'Förening', 'name' => 'Namn' ) as $key => $label ) {
				printf( '<button type="button" data-owlm-sort="%s" aria-pressed="%s">%s</button>', esc_attr( $key ), 'total' === $key ? 'true' : 'false', esc_html( $label ) );
			}
			echo '</div>';
			if ( $band ) {
				printf( '<p class="owlm-hint" data-owlm-band-hint>Färgen byts var %d:e lyftare när listan är sorterad på startvikt och visar ungefär hur grupperna kan bli. Grupperna sätts av arrangören.</p>', (int) $band );
			}
			foreach ( array( 'F' => 'Kvinnor', 'M' => 'Män' ) as $g => $label ) {
				$list = array_values(
					array_filter(
						$rows,
						static function ( $r ) use ( $g ) {
							return $r['gender'] === $g;
						}
					)
				);
				if ( ! $list ) {
					continue;
				}
				printf( '<h3>%s <small>%d</small></h3>', esc_html( $label ), count( $list ) );
				self::overview_table( $list, $band, true );
			}
		}
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Tabell med lyftare i översikten.
	 *
	 * @param int  $band     Byt färg var n:e rad, 0 = aldrig.
	 * @param bool $sortable Tabellen sorteras med knapparna ovanför.
	 */
	/**
	 * Rekord för lyftarna i översikten, per lyftar-id. Tomt om portalen inte svarar.
	 */
	private static function overview_records( array $lifters ) {
		if ( ! $lifters || ! apply_filters( 'owlm_show_records', true ) ) {
			return array();
		}
		$in = array();
		foreach ( $lifters as $l ) {
			$district = '' !== (string) ( $l->district ?? '' ) ? $l->district : OWLM_Data::district_for_club( (string) $l->club );
			$in[ (int) $l->id ] = array(
				'license'    => (string) $l->license,
				'first'      => (string) $l->first_name,
				'last'       => (string) $l->last_name,
				'birth_year' => $l->birth_date ? (int) substr( (string) $l->birth_date, 0, 4 ) : 0,
				'district'   => (string) $district,
			);
		}
		try {
			return OWLM_Records::for_lifters( $in );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	private static function record_lines( $rec ) {
		if ( ! $rec ) {
			return '';
		}
		$html = '';
		foreach ( array( 'sr' => 'SR', 'dr' => 'DR' ) as $key => $short ) {
			if ( empty( $rec[ $key ] ) ) {
				continue;
			}
			$title = 'sr' === $key ? 'Svenskt rekord' : 'Distriktsrekord' . ( $rec['district'] ? ' ' . $rec['district'] : '' );
			foreach ( $rec[ $key ] as $line ) {
				$html .= sprintf(
					'<span class="owlm-recline"><span class="owlm-rec owlm-rec--%1$s" title="%2$s">%3$s</span> %4$s</span>',
					esc_attr( $key ),
					esc_attr( $title ),
					esc_html( $short ),
					esc_html( $line )
				);
			}
		}
		return $html;
	}

	private static function overview_table( array $list, $band, $sortable ) {
		printf( '<div class="owlm-tablewrap"><table class="owlm-table"%s data-owlm-band="%d">', $sortable ? ' data-owlm-sortable' : '', (int) $band );
		echo '<thead><tr><th>Namn</th><th>Ryck</th><th>Stöt</th><th>Total</th><th>PB <small>ryck/stöt/total</small></th></tr></thead><tbody>';
		foreach ( $list as $i => $r ) {
			$pb = array_map(
				static function ( $v ) {
					return $v ? (string) $v : '–';
				},
				$r['pb']
			);
			$cls = $band && 1 === intdiv( $i, $band ) % 2 ? ' class="owlm-band"' : '';
			printf(
				'<tr%s data-name="%s" data-club="%s" data-sn="%d" data-cj="%d" data-total="%d" data-pb="%d"><td class="owlm-namecell"><strong>%s</strong>%s<br><small>%s</small>%s</td><td data-label="Ryck">%s</td><td data-label="Stöt">%s</td><td data-label="Total"><strong>%s</strong></td><td class="owlm-pbcell" data-label="PB">%s</td></tr>',
				$cls, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fast sträng.
				esc_attr( $r['name'] ),
				esc_attr( $r['club'] ),
				(int) $r['sn'],
				(int) $r['cj'],
				$r['sn'] && $r['cj'] ? (int) $r['total'] : 0,
				(int) $r['pb'][2],
				esc_html( $r['name'] ),
				$r['ooc'] ? ' <span class="owlm-badge">Utom tävlan</span>' : '',
				esc_html( $r['club'] ),
				self::record_lines( $r['rec'] ?? null ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapad i record_lines.
				$r['sn'] ? (int) $r['sn'] : '–',
				$r['cj'] ? (int) $r['cj'] : '–',
				$r['sn'] && $r['cj'] ? (int) $r['total'] : '–',
				array_filter( $r['pb'] ) ? esc_html( implode( ' / ', $pb ) ) : '–'
			);
		}
		echo '</tbody></table></div>';
	}

	public static function form_url( $competition_id ) {
		if ( self::$preview ) {
			return self::preview_url( $competition_id );
		}
		return add_query_arg( self::QUERY_ARG, (int) $competition_id, self::list_url() );
	}

	/** Förhandsvisning för administratörer, fungerar även för dolda tävlingar och utkast. */
	public static function preview_url( $competition_id ) {
		return add_query_arg(
			array(
				self::QUERY_ARG   => (int) $competition_id,
				self::PREVIEW_ARG => 1,
			),
			self::list_url()
		);
	}

	/** Arrangören (den som får exportera) påverkas inte av gränsen för antal lyftare. */
	private static function is_organizer() {
		return current_user_can( OWLM_Export::capability() );
	}

	private static function can_preview() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET[ self::PREVIEW_ARG ] ) && current_user_can( OWLM_Export::capability() );
	}

	/**
	 * Visar tävlingen som föreningarna ser den när den är öppen: kortet i listan och formuläret.
	 */
	private static function render_preview( array $c ) {
		self::$preview = true;
		$statuses      = OWLM_Data::statuses();
		$now           = $c['published'] ? ( $statuses[ $c['status'] ] ?? '' ) : 'Utkast, inte publicerad';
		$edit          = get_edit_post_link( $c['id'] );

		$sim              = $c;
		$sim['published'] = true;
		$sim['status']    = OWLM_Data::STATUS_OPEN;
		$sim['deadline']  = '';

		self::enqueue( $sim );
		ob_start();
		echo '<div class="owlm">';
		printf(
			'<div class="owlm-preview" role="note"><strong>Förhandsvisning.</strong> Så här ser tävlingen ut för föreningarna när den är öppen. Bara du ser den här sidan. Läge just nu: %s.%s</div>',
			esc_html( $now ),
			$edit ? ' <a href="' . esc_url( $edit ) . '">Ändra tävlingen</a>' : ''
		);
		echo '<h3 class="owlm-preview__label">Kortet i tävlingslistan</h3><ul class="owlm-cards">';
		self::render_card( $sim );
		echo '</ul><h3 class="owlm-preview__label">Anmälningsformuläret</h3>';
		echo '</div>';
		$html = ob_get_clean();
		return $html . self::render_form( $sim );
	}

	/** Mina anmälningar direkt på anmälningssidan, oberoende av WooCommerce. */
	public static function my_url() {
		return add_query_arg( self::MY_ARG, 1, self::list_url() );
	}

	private static function login_prompt( $redirect = '', $intro = '' ) {
		self::enqueue();
		$redirect = $redirect ? $redirect : self::list_url();
		$intro    = $intro ? $intro : 'Logga in för att anmäla lyftare och se din anmälan.';
		return sprintf(
			'<div class="owlm"><p class="owlm-bar"><a href="%s">← Alla tävlingar</a></p>%s</div>',
			esc_url( self::list_url() ),
			OWLM_Account::render_forms( $redirect, $intro )
		);
	}

	private static function date_place( array $c ) {
		$parts = array();
		if ( $c['date'] ) {
			$d = date_i18n( 'j F Y', strtotime( $c['date'] ) );
			if ( $c['end_date'] && $c['end_date'] !== $c['date'] ) {
				$d = date_i18n( 'j M', strtotime( $c['date'] ) ) . '–' . date_i18n( 'j M Y', strtotime( $c['end_date'] ) );
			}
			$parts[] = $d;
		}
		foreach ( array( 'site', 'city' ) as $k ) {
			if ( $c[ $k ] ) {
				$parts[] = $c[ $k ];
			}
		}
		return implode( ' · ', $parts );
	}

	private static function mode_short( $mode ) {
		$map = array(
			OWLM_Data::MODE_CLASSES => 'Viktklasser',
			OWLM_Data::MODE_NONE    => 'Ingen viktklass',
			OWLM_Data::MODE_YOUTH   => 'Ungdom',
			OWLM_Data::MODE_OPEN    => 'Fri invägning',
		);
		return $map[ $mode ] ?? '';
	}

	public static function money( $amount ) {
		return number_format_i18n( (float) $amount, floor( $amount ) == $amount ? 0 : 2 ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	}

	private static function flash_key() {
		return 'owlm_flash_' . get_current_user_id();
	}

	private static function set_flash( array $data ) {
		set_transient( self::flash_key(), $data, self::FLASH_TTL );
	}

	private static function take_flash() {
		$data = get_transient( self::flash_key() );
		if ( false !== $data ) {
			delete_transient( self::flash_key() );
		}
		return is_array( $data ) ? $data : array();
	}

	private static function render_flash() {
		self::render_messages( self::take_flash() );
	}

	private static function render_messages( array $flash ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['owlm_betald'] ) ) {
			$flash['ok'][] = 'Tack! Betalningen är registrerad.';
		}
		foreach ( array( 'error' => 'owlm-msg--error', 'ok' => 'owlm-msg--ok' ) as $type => $class ) {
			if ( empty( $flash[ $type ] ) ) {
				continue;
			}
			printf( '<div class="owlm-msg %s" role="%s"><ul>', esc_attr( $class ), 'error' === $type ? 'alert' : 'status' );
			foreach ( (array) $flash[ $type ] as $msg ) {
				printf( '<li>%s</li>', esc_html( $msg ) );
			}
			echo '</ul></div>';
		}
	}
}
