<?php
/**
 * Testläge: inga mejl lämnar sajten, de sparas i en logg. Här skapas och tas
 * testtävlingar bort.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Testmode {

	const OPTION   = 'owlm_test_mode';
	const LOG      = 'owlm_mail_log';
	const LOG_SIZE = 100;
	const SLUG     = 'owlm-test';

	public static function init() {
		add_filter( 'pre_wp_mail', array( __CLASS__, 'catch_mail' ), 5, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_owlm_test', array( __CLASS__, 'handle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 81 );
		add_action( 'before_delete_post', array( 'OWLM_Import', 'on_delete_post' ) );
	}

	public static function on() {
		return '1' === (string) get_option( self::OPTION, '0' );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=' . self::SLUG ) );
	}

	/**
	 * Stoppar alla mejl från sajten i testläget och sparar dem i loggen.
	 *
	 * @param null|bool $result Tidigare filters svar.
	 * @param array     $atts   to, subject, message, headers, attachments.
	 */
	public static function catch_mail( $result, $atts ) {
		if ( null !== $result || ! self::on() ) {
			return $result;
		}
		$headers = $atts['headers'] ?? '';
		$headers = is_array( $headers ) ? implode( "\n", $headers ) : (string) $headers;
		$to      = $atts['to'] ?? '';
		$entry   = array(
			'time'    => current_time( 'mysql' ),
			'to'      => is_array( $to ) ? implode( ', ', $to ) : (string) $to,
			'subject' => (string) ( $atts['subject'] ?? '' ),
			'message' => mb_substr( (string) ( $atts['message'] ?? '' ), 0, 60000 ),
			'html'    => false !== stripos( $headers, 'text/html' ) || (bool) preg_match( '/<(html|body|p|table|div)\b/i', (string) ( $atts['message'] ?? '' ) ),
		);
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );
		update_option( self::LOG, array_slice( $log, 0, self::LOG_SIZE ), false );
		return true;
	}

	public static function log() {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE, 'Testläge', 'Testläge', 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function notice() {
		if ( ! self::on() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && str_ends_with( (string) $screen->id, self::SLUG ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>Testläget är på.</strong> Inga mejl skickas från sajten, de sparas under <a href="%s">Owl → Testläge</a>.</p></div>',
			esc_url( self::url() )
		);
	}

	public static function admin_bar( WP_Admin_Bar $bar ) {
		if ( ! self::on() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'owlm-testmode',
				'title' => '<span style="background:#dba617;color:#1d2327;padding:2px 8px;border-radius:3px;font-weight:600">Testläge, inga mejl skickas</span>',
				'href'  => self::url(),
			)
		);
	}

	public static function page() {
		$on    = self::on();
		$log   = self::log();
		$tests = OWLM_Import::test_competitions();
		?>
		<div class="wrap owlm-test">
			<h1>Testläge</h1>

			<div class="card">
				<h2><?php echo $on ? 'Testläget är på' : 'Testläget är av'; ?></h2>
				<p>När testläget är på skickas inga mejl alls från sajten, varken bekräftelser, välkomstmejl eller WooCommerce-mejl. De sparas i loggen här nedanför så att du ser exakt vad som hade gått iväg. Allt annat fungerar som vanligt.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'owlm_test' ); ?>
					<input type="hidden" name="action" value="owlm_test">
					<input type="hidden" name="do" value="<?php echo $on ? 'off' : 'on'; ?>">
					<?php submit_button( $on ? 'Stäng av testläget' : 'Slå på testläget', $on ? 'secondary' : 'primary', 'submit', false ); ?>
				</form>
			</div>

			<div class="card">
				<h2>Skapa testtävling från körschema</h2>
				<p>Ladda upp körschemat som Excel. I Google Sheets väljer du Arkiv → Ladda ned → Microsoft Excel (.xlsx). Lyftare, domare, grupper med tider och funktionärer och klovare läses in. Varje förening blir en egen anmälan och alla lyftare räknas som betalda.</p>
				<p>Vill du ha riktiga kontaktpersoner lägger du till ett blad med kolumnerna Förening, Kontaktperson, E-post och Telefon. Annars får varje förening en låtsasadress som slutar på @example.test.</p>
				<p>Testtävlingen syns bara för dig och andra administratörer. Föreningarna ser den inte.</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<?php wp_nonce_field( 'owlm_test' ); ?>
					<input type="hidden" name="action" value="owlm_test">
					<input type="hidden" name="do" value="import">
					<p><label>Namn på testtävlingen<br><input type="text" name="title" class="regular-text" placeholder="Tas från filnamnet om du lämnar tomt"></label></p>
					<p><input type="file" name="file" accept=".xlsx" required></p>
					<?php submit_button( 'Skapa testtävling', 'primary', 'submit', false ); ?>
				</form>
			</div>

			<?php if ( $tests ) : ?>
			<h2>Testtävlingar</h2>
			<table class="widefat striped" style="max-width:900px">
				<thead><tr><th>Tävling</th><th>Anmälningar</th><th>Lyftare</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $tests as $p ) : ?>
					<?php
					$entries = OWLM_Registrations::entries_for_competition( $p->ID );
					$lifters = OWLM_Registrations::count_lifters( $p->ID );
					$links   = array(
						'Anmälda'          => admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=owlm-entries&competition=' . $p->ID ),
						'Körschema'        => admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE . '&page=' . OWLM_Schedule_Admin::PAGE . '&competition=' . $p->ID ),
						'Förhandsgranska'  => OWLM_Frontend::preview_url( $p->ID ),
						'Inställningar'    => get_edit_post_link( $p->ID ),
					);
					?>
					<tr>
						<td><strong><?php echo esc_html( $p->post_title ); ?></strong><div>
							<?php
							$parts = array();
							foreach ( $links as $label => $href ) {
								$parts[] = sprintf( '<a href="%s">%s</a>', esc_url( $href ), esc_html( $label ) );
							}
							echo implode( ' | ', $parts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							?>
						</div></td>
						<td><?php echo (int) count( $entries ); ?></td>
						<td><?php echo (int) $lifters; ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Ta bort testtävlingen med alla anmälningar, lyftare, domare och grupper?');">
								<?php wp_nonce_field( 'owlm_test' ); ?>
								<input type="hidden" name="action" value="owlm_test">
								<input type="hidden" name="do" value="delete">
								<input type="hidden" name="competition" value="<?php echo (int) $p->ID; ?>">
								<button class="button button-link-delete">Ta bort testdata</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>

			<h2>Mejl som hade skickats (<?php echo (int) count( $log ); ?>)</h2>
			<?php if ( ! $log ) : ?>
				<p>Inga mejl än.</p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:1em">
					<?php wp_nonce_field( 'owlm_test' ); ?>
					<input type="hidden" name="action" value="owlm_test">
					<input type="hidden" name="do" value="clear">
					<button class="button">Töm loggen</button>
				</form>
				<?php foreach ( $log as $m ) : ?>
					<details class="owlm-mail">
						<summary><span><?php echo esc_html( mysql2date( 'j M H:i', $m['time'] ) ); ?></span> <strong><?php echo esc_html( $m['subject'] ); ?></strong> <span>till <?php echo esc_html( $m['to'] ); ?></span></summary>
						<?php if ( ! empty( $m['html'] ) ) : ?>
							<iframe sandbox="" srcdoc="<?php echo esc_attr( $m['message'] ); ?>"></iframe>
						<?php else : ?>
							<pre><?php echo esc_html( $m['message'] ); ?></pre>
						<?php endif; ?>
					</details>
				<?php endforeach; ?>
			<?php endif; ?>
			<p class="description">Loggen sparar de <?php echo (int) self::LOG_SIZE; ?> senaste mejlen.</p>
		</div>
		<style>
			.owlm-test .card { max-width: 900px; }
			.owlm-mail { background: #fff; border: 1px solid #dcdcde; margin: 0 0 .4em; max-width: 900px; }
			.owlm-mail summary { cursor: pointer; padding: .6em .8em; }
			.owlm-mail summary span { color: #646970; }
			.owlm-mail pre { white-space: pre-wrap; margin: 0; padding: .8em; border-top: 1px solid #dcdcde; font-size: 13px; }
			.owlm-mail iframe { width: 100%; height: 420px; border: 0; border-top: 1px solid #dcdcde; background: #fff; }
		</style>
		<?php
	}

	public static function handle() {
		check_admin_referer( 'owlm_test' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		$do = sanitize_key( $_POST['do'] ?? '' );
		switch ( $do ) {
			case 'on':
			case 'off':
				update_option( self::OPTION, 'on' === $do ? '1' : '0' );
				self::back( 'success', 'on' === $do ? 'Testläget är på. Inga mejl skickas.' : 'Testläget är av. Mejlen skickas som vanligt igen.' );
				break;
			case 'clear':
				update_option( self::LOG, array(), false );
				self::back( 'success', 'Loggen är tömd.' );
				break;
			case 'delete':
				$cid = absint( $_POST['competition'] ?? 0 );
				if ( ! $cid || ! OWLM_Import::is_test( $cid ) ) {
					self::back( 'error', 'Det där är ingen testtävling.' );
				}
				$title = get_the_title( $cid );
				OWLM_Import::delete_competition_data( $cid );
				wp_delete_post( $cid, true );
				self::back( 'success', sprintf( '%s är borttagen med allt testdata.', $title ) );
				break;
			case 'import':
				self::import();
				break;
		}
		self::back( 'error', 'Okänt val.' );
	}

	private static function import() {
		$file = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! $file || UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::back( 'error', 'Filen kom inte fram. Försök igen.' );
		}
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $title ) {
			$title = trim( preg_replace( '/[_\s]+/', ' ', pathinfo( sanitize_file_name( $file['name'] ), PATHINFO_FILENAME ) ) );
		}
		try {
			$r = OWLM_Import::create_test_competition( $file['tmp_name'], $title );
		} catch ( RuntimeException $e ) {
			self::back( 'error', $e->getMessage() );
		}
		$msg = sprintf(
			'Testtävlingen är skapad: %d föreningar, %d lyftare, %d domare och %d grupper.',
			$r['clubs'],
			$r['lifters'],
			$r['officials'] + $r['judging'],
			$r['sessions']
		);
		if ( $r['judging'] ) {
			$msg .= sprintf( ' %d av domarna tävlar också och ligger som lyftare med domarnummer.', $r['judging'] );
		}
		if ( ! $r['contacts'] ) {
			$msg .= ' Filen hade inga kontaktpersoner, så föreningarna har låtsasadresser.';
		}
		self::back( 'success', $msg );
	}

	private static function back( $type, $message ) {
		set_transient( 'owlm_admin_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( self::url() );
		exit;
	}
}
