<?php
/**
 * Adminsidor: inställningar, licens- och domarregister samt lista över anmälda.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_owlm_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_owlm_delete_template', array( __CLASS__, 'handle_delete_template' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	public static function menu() {
		$parent = 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE;
		add_submenu_page( $parent, 'Anmälda', 'Anmälda', OWLM_Export::capability(), 'owlm-entries', array( 'OWLM_Entries_Admin', 'page' ) );
		add_submenu_page( $parent, 'Licenser och domare', 'Licenser och domare', OWLM_Export::capability(), 'owlm-registers', array( __CLASS__, 'registers_page' ) );
		add_submenu_page( $parent, 'Inställningar', 'Inställningar', 'manage_options', 'owlm-settings', array( __CLASS__, 'settings_page' ) );
	}

	public static function register_settings() {
		$text = array( 'sanitize_callback' => 'sanitize_textarea_field' );
		register_setting( 'owlm_settings', 'owlm_page_id', array( 'sanitize_callback' => 'absint' ) );
		register_setting( 'owlm_settings', 'owlm_kinds', $text );
		register_setting( 'owlm_settings', 'owlm_whatsapp', array( 'sanitize_callback' => 'esc_url_raw' ) );
		register_setting( 'owlm_settings', OWLM_Results::OPTION_API, array( 'sanitize_callback' => 'esc_url_raw' ) );
		$flag = array(
			'sanitize_callback' => static function ( $v ) {
				return empty( $v ) ? '0' : '1';
			},
		);
		register_setting( 'owlm_settings', 'owlm_allow_registration', $flag );
		register_setting( 'owlm_settings', 'owlm_confirm_email', $flag );
		register_setting( 'owlm_settings', 'owlm_team_types', $text );
		register_setting( 'owlm_settings', 'owlm_club_districts', $text );
		register_setting(
			'owlm_settings',
			'owlm_weight_classes',
			array(
				'sanitize_callback' => static function ( $value ) {
					$out = array();
					foreach ( array_keys( OWLM_Data::default_weight_classes() ) as $key ) {
						$nums        = array_filter( array_map( 'intval', preg_split( '/[\s,;]+/', (string) ( $value[ $key ] ?? '' ) ) ) );
						$out[ $key ] = implode( ', ', $nums );
					}
					return $out;
				},
			)
		);
	}

	public static function settings_page() {
		$wc       = get_option( 'owlm_weight_classes', array() );
		$defaults = OWLM_Data::default_weight_classes();
		$labels   = array(
			'M_senior' => 'Herrar junior/senior',
			'F_senior' => 'Damer junior/senior',
			'M_youth'  => 'Herrar ungdom',
			'F_youth'  => 'Damer ungdom',
		);
		?>
		<div class="wrap">
			<h1>Inställningar för tävlingsanmälan</h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'owlm_settings' ); ?>
				<table class="form-table">
					<tr>
						<th><label for="owlm_page_id">Sida med anmälan</label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'owlm_page_id',
									'id'                => 'owlm_page_id',
									'selected'          => (int) get_option( 'owlm_page_id' ),
									'show_option_none'  => 'Välj sida',
									'option_none_value' => 0,
								)
							);
							?>
							<p class="description">Sidan ska innehålla kortkoden <code>[owl_tavlingar]</code>.</p>
						</td>
					</tr>
					<tr>
						<th><label for="owlm_whatsapp">Länk till WhatsApp-grupp</label></th>
						<td><input type="url" class="regular-text" id="owlm_whatsapp" name="owlm_whatsapp" value="<?php echo esc_attr( get_option( 'owlm_whatsapp', '' ) ); ?>" placeholder="https://chat.whatsapp.com/...">
						<p class="description">Visas för föreningarna med en rekommendation att gå med. Kan ändras per tävling.</p></td>
					</tr>
					<tr>
						<th><label for="owlm_results_api">Resultatportal för tävlings-PB</label></th>
						<td><input type="url" class="regular-text" id="owlm_results_api" name="<?php echo esc_attr( OWLM_Results::OPTION_API ); ?>" value="<?php echo esc_attr( get_option( OWLM_Results::OPTION_API, '' ) ); ?>" placeholder="<?php echo esc_attr( OWLM_Results::DEFAULT_API ); ?>">
						<p class="description">Varifrån tävlings-PB hämtas. Lämna tomt för STF:s portal. Svaren sparas några timmar.</p></td>
					</tr>
					<tr>
						<th>Föreningskonton</th>
						<td>
							<label><input type="checkbox" name="owlm_allow_registration" value="1" <?php checked( get_option( 'owlm_allow_registration', '1' ), '1' ); ?>> Föreningar kan skapa konto direkt på anmälningssidan</label><br>
							<label><input type="checkbox" name="owlm_confirm_email" value="1" <?php checked( get_option( 'owlm_confirm_email', '1' ), '1' ); ?>> Skicka bekräftelse med länk till anmälan varje gång en förening sparar</label>
							<p class="description">Den som har anmält loggar in på anmälningssidan och kan ändra tills du stänger tävlingen för ändringar.</p>
						</td>
					</tr>
					<tr>
						<th><label for="owlm_kinds">Typer av tävling</label></th>
						<td><textarea id="owlm_kinds" name="owlm_kinds" rows="5" class="large-text code"><?php echo esc_textarea( get_option( 'owlm_kinds', OWLM_Data::default_kinds() ) ); ?></textarea>
						<p class="description">En per rad.</p></td>
					</tr>
					<tr>
						<th><label for="owlm_team_types">Lagtyper</label></th>
						<td><textarea id="owlm_team_types" name="owlm_team_types" rows="8" class="large-text code"><?php echo esc_textarea( get_option( 'owlm_team_types', OWLM_Data::default_team_types() ) ); ?></textarea>
						<p class="description">En per rad. Föreningen kryssar i vilka lag den betalat för.</p></td>
					</tr>
					<tr>
						<th>Viktklasser (övre gräns i kg)</th>
						<td>
							<?php foreach ( $labels as $key => $label ) : ?>
								<p><label><?php echo esc_html( $label ); ?><br>
								<input type="text" class="regular-text" name="owlm_weight_classes[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( ! empty( $wc[ $key ] ) ? $wc[ $key ] : $defaults[ $key ] ); ?>"></label></p>
							<?php endforeach; ?>
							<p class="description">Plusklassen över den högsta gränsen läggs till automatiskt.</p>
						</td>
					</tr>
					<tr>
						<th><label for="owlm_club_districts">Förening = distrikt</label></th>
						<td><textarea id="owlm_club_districts" name="owlm_club_districts" rows="12" class="large-text code"><?php echo esc_textarea( get_option( 'owlm_club_districts', OWLM_Data::default_club_districts() ) ); ?></textarea>
						<p class="description">En förening per rad, t.ex. <code>Karlstads AK = Västra Svealands TF</code>. Används för distriktstillhörighet och distriktsrekord.</p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php self::templates_section(); ?>
		</div>
		<?php
	}

	private static function templates_section() {
		$templates = OWLM_Competitions::templates();
		$kinds     = OWLM_Data::kinds();
		$modes     = OWLM_Data::weight_modes();
		echo '<h2>Mallar per tävlingstyp</h2>';
		echo '<p class="description">En ny tävling får pris, plats, viktklasser och körschemats inställningar från mallen för sin typ. Skapa eller ändra en mall genom att kryssa i "Spara som mall" när du sparar en tävling.</p>';
		if ( ! $templates ) {
			echo '<p>Inga mallar än.</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Typ</th><th>Pris per lyftare</th><th>Viktklasser</th><th>Plats</th><th>Grupper</th><th></th></tr></thead><tbody>';
		foreach ( $templates as $kind => $t ) {
			$sched = $t['schedule'] ?? array();
			$del   = wp_nonce_url( admin_url( 'admin-post.php?action=owlm_delete_template&kind=' . rawurlencode( $kind ) ), 'owlm_delete_template_' . $kind );
			printf(
				'<tr><td>%s</td><td>%s kr</td><td>%s</td><td>%s</td><td>%s</td><td><a class="button-link-delete" href="%s" onclick="return confirm(\'Ta bort mallen?\')">Ta bort</a></td></tr>',
				esc_html( $kinds[ $kind ] ?? $kind ),
				esc_html( OWLM_Frontend::money( $t['price'] ?? 0 ) ),
				esc_html( $modes[ $t['weight_mode'] ?? '' ] ?? '' ),
				esc_html( trim( ( $t['site'] ?? '' ) . ', ' . ( $t['city'] ?? '' ), ', ' ) ),
				esc_html( $sched ? sprintf( 'högst %d lyftare, %d min/lyftare', $sched['group_size'] ?? 0, $sched['minutes_per_lifter'] ?? 0 ) : '' ),
				esc_url( $del )
			);
		}
		echo '</tbody></table>';
	}

	public static function handle_delete_template() {
		$kind = sanitize_title( wp_unslash( $_GET['kind'] ?? '' ) );
		check_admin_referer( 'owlm_delete_template_' . $kind );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		OWLM_Competitions::delete_template( $kind );
		self::redirect_notice( admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=owlm-settings' ), 'success', 'Mallen är borttagen.' );
	}

	public static function registers_page() {
		$lic = get_option( 'owlm_licenses_imported' );
		$jud = get_option( 'owlm_judges_imported' );
		?>
		<div class="wrap">
			<h1>Licenser och domare</h1>
			<div class="card">
				<h2>STF:s licenslista</h2>
				<p>Ladda upp <strong>tävlingslicens_ÅÅÅÅ.xlsx</strong> från STF:s hemsida (Tävling → Licens). Den nya listan ersätter den gamla.</p>
				<p><?php echo $lic ? esc_html( sprintf( 'Nu inläst: %s, %d licenser, %s.', $lic['file'], $lic['count'], $lic['time'] ) ) : 'Ingen lista inläst. Utan lista kan alla anmäla, men inga licenser kontrolleras.'; ?></p>
				<?php self::upload_form( 'licenses' ); ?>
			</div>
			<div class="card">
				<h2>STF:s domarregister</h2>
				<p>Ladda upp domarregistret som Excel eller CSV. Kolumnerna Domarnr och Namn behövs.</p>
				<p><?php echo $jud ? esc_html( sprintf( 'Nu inläst: %s, %d domare, %s.', $jud['file'], $jud['count'], $jud['time'] ) ) : 'Inget register inläst.'; ?></p>
				<?php self::upload_form( 'judges' ); ?>
			</div>
		</div>
		<?php
	}

	private static function upload_form( $type ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<?php wp_nonce_field( 'owlm_import_' . $type ); ?>
			<input type="hidden" name="action" value="owlm_import">
			<input type="hidden" name="type" value="<?php echo esc_attr( $type ); ?>">
			<input type="file" name="file" accept=".xlsx,.csv" required>
			<?php submit_button( 'Läs in', 'primary', 'submit', false ); ?>
		</form>
		<?php
	}

	public static function handle_import() {
		$type = sanitize_key( $_POST['type'] ?? '' );
		check_admin_referer( 'owlm_import_' . $type );
		if ( ! current_user_can( OWLM_Export::capability() ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		$back = admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=owlm-registers' );
		$file = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::redirect_notice( $back, 'error', 'Filen kom inte fram. Försök igen.' );
		}
		try {
			if ( 'judges' === $type ) {
				$n   = OWLM_Judges::import( $file['tmp_name'], sanitize_file_name( $file['name'] ) );
				$msg = sprintf( '%d domare är inlästa.', $n );
			} else {
				$n   = OWLM_Licenses::import( $file['tmp_name'], sanitize_file_name( $file['name'] ) );
				$msg   = sprintf( '%d licenser är inlästa.', $n );
				$added = (int) ( get_option( 'owlm_licenses_imported' )['clubs_added'] ?? 0 );
				if ( $added ) {
					$msg .= sprintf( ' %d nya föreningar lades till i föreningslistan under Inställningar.', $added );
				}
			}
			self::redirect_notice( $back, 'success', $msg );
		} catch ( RuntimeException $e ) {
			self::redirect_notice( $back, 'error', $e->getMessage() );
		}
	}

	private static function redirect_notice( $url, $type, $message ) {
		set_transient( 'owlm_admin_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( $url );
		exit;
	}

	public static function notices() {
		$key    = 'owlm_admin_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( $notice ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
		$screen = get_current_screen();
		if ( $screen && OWLM_Competitions::POST_TYPE === $screen->post_type && ! get_option( 'owlm_page_id' ) ) {
			printf(
				'<div class="notice notice-warning"><p>Välj vilken sida som visar anmälan under <a href="%s">Inställningar</a>.</p></div>',
				esc_url( admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=owlm-settings' ) )
			);
		}
	}
}
