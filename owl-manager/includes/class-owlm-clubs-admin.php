<?php
/**
 * Owl → Föreningskonton: lista över konton som föreningar har skapat, med
 * möjlighet att ta bort kontot och dess anmälningar, till exempel efter tester.
 *
 * Administratörer och den inloggade användaren kan aldrig tas bort härifrån.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Clubs_Admin {

	const SLUG = 'owlm-accounts';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_owlm_delete_accounts', array( __CLASS__, 'handle_delete' ) );
	}

	public static function menu() {
		add_submenu_page( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE, 'Föreningskonton', 'Föreningskonton', 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'post_type' => OWLM_Competitions::POST_TYPE, 'page' => self::SLUG ), $args ), admin_url( 'edit.php' ) );
	}

	/** Får kontot tas bort härifrån? Aldrig administratörer eller den som är inloggad. */
	public static function deletable( $user ) {
		return $user instanceof WP_User
			&& (int) $user->ID !== get_current_user_id()
			&& ! user_can( $user, 'manage_options' )
			&& ! user_can( $user, OWLM_Export::capability() );
	}

	/**
	 * Konton som hör till föreningar: har en sparad förening eller minst en anmälan.
	 *
	 * @return array[] array( user, club, entries )
	 */
	public static function accounts() {
		global $wpdb;
		$t   = OWLM_Install::tables();
		$ids = $wpdb->get_col( "SELECT DISTINCT user_id FROM {$t['entries']} WHERE user_id > 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = array_merge( array_map( 'intval', $ids ), get_users( array( 'meta_key' => 'owlm_club', 'fields' => 'ID' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$out = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$user = get_userdata( $id );
			if ( ! $user ) {
				continue;
			}
			$entries = OWLM_Registrations::entries_for_user( $id );
			$club    = (string) get_user_meta( $id, 'owlm_club', true );
			if ( '' === $club && $entries ) {
				$club = (string) $entries[0]->club;
			}
			$out[] = array(
				'user'    => $user,
				'club'    => $club,
				'entries' => $entries,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $b['user']->user_registered, $a['user']->user_registered );
			}
		);
		return $out;
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		$notice = get_transient( 'owlm_accounts_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'owlm_accounts_notice_' . get_current_user_id() );
		}
		$titles = array();
		echo '<div class="wrap owlm-admin"><h1>Föreningskonton</h1>';
		if ( $notice ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
		echo '<p>Konton som föreningar har skapat för att anmäla. Tar du bort ett konto försvinner även dess anmälningar med lyftare och domare. Betalningar i WooCommerce ligger kvar. Administratörer och ditt eget konto kan inte tas bort här.</p>';
		$list = self::accounts();
		if ( ! $list ) {
			echo '<p>Inga föreningskonton än.</p></div>';
			return;
		}
		printf( '<form method="post" action="%s" data-owlm-accounts>', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'owlm_delete_accounts' );
		echo '<input type="hidden" name="action" value="owlm_delete_accounts">';
		echo '<div class="owlm-toolbar" style="margin:12px 0"><button type="submit" class="button" data-owlm-bulk disabled>Ta bort markerade konton</button></div>';
		echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" data-owlm-all aria-label="Markera alla"></td><th>Förening</th><th>Konto</th><th>E-post</th><th>Skapat</th><th>Anmälningar</th></tr></thead><tbody>';
		foreach ( $list as $row ) {
			$u     = $row['user'];
			$ok    = self::deletable( $u );
			$comps = array();
			$nl    = 0;
			foreach ( $row['entries'] as $e ) {
				$cid = (int) $e->competition_id;
				if ( ! isset( $titles[ $cid ] ) ) {
					$titles[ $cid ] = get_the_title( $cid );
				}
				$n       = count( OWLM_Registrations::get_lifters( $e->id ) );
				$nl     += $n;
				$comps[] = sprintf( '%s (%d lyftare)', $titles[ $cid ] ? $titles[ $cid ] : 'Borttagen tävling', $n );
			}
			$label = '' !== $row['club'] ? $row['club'] : $u->display_name;
			printf(
				'<tr><th scope="row" class="check-column">%s</th><td><strong>%s</strong>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				$ok ? sprintf( '<input type="checkbox" name="users[]" value="%d" data-label="%s" data-lifters="%d" aria-label="Markera %s">', (int) $u->ID, esc_attr( $label . ' (' . $u->user_email . ')' ), (int) $nl, esc_attr( $label ) ) : '',
				esc_html( $label ),
				$ok ? '' : ' <span class="description">(administratör, kan inte tas bort här)</span>',
				esc_html( $u->user_login ),
				esc_html( $u->user_email ),
				esc_html( mysql2date( 'j M Y', $u->user_registered ) ),
				$comps ? esc_html( implode( ', ', $comps ) ) : '<span class="description">Inga</span>'
			);
		}
		echo '</tbody></table></form>';
		?>
		<script>
		(function () {
			var form = document.querySelector('[data-owlm-accounts]');
			if (!form) { return; }
			var bulk = form.querySelector('[data-owlm-bulk]');
			var boxes = form.querySelectorAll('input[name="users[]"]');
			var sync = function () {
				var n = form.querySelectorAll('input[name="users[]"]:checked').length;
				bulk.disabled = !n;
				bulk.textContent = n ? 'Ta bort ' + n + (n === 1 ? ' konto' : ' konton') : 'Ta bort markerade konton';
			};
			form.querySelector('[data-owlm-all]').addEventListener('change', function (e) {
				boxes.forEach(function (b) { b.checked = e.target.checked; });
				sync();
			});
			boxes.forEach(function (b) { b.addEventListener('change', sync); });
			form.addEventListener('submit', function (e) {
				var picked = form.querySelectorAll('input[name="users[]"]:checked');
				var lifters = 0;
				var names = Array.prototype.map.call(picked, function (b) { lifters += parseInt(b.getAttribute('data-lifters'), 10) || 0; return b.getAttribute('data-label'); });
				var msg = 'Ta bort ' + picked.length + (picked.length === 1 ? ' konto' : ' konton') + ' med alla anmälningar och ' + lifters + ' lyftare?\n\n' + names.join('\n') + '\n\nDet går inte att ångra.';
				if (!window.confirm(msg)) { e.preventDefault(); }
			});
		})();
		</script>
		</div>
		<?php
	}

	public static function handle_delete() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'delete_users' ) ) {
			wp_die( 'Du har inte behörighet.', 403 );
		}
		check_admin_referer( 'owlm_delete_accounts' );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$ids     = array_filter( array_map( 'absint', (array) ( $_POST['users'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$done    = 0;
		$entries = 0;
		$lifters = 0;
		foreach ( $ids as $id ) {
			$user = get_userdata( $id );
			if ( ! self::deletable( $user ) ) {
				continue;
			}
			foreach ( OWLM_Registrations::entries_for_user( $id ) as $e ) {
				$r = OWLM_Registrations::delete_entry( $e->id );
				if ( $r ) {
					++$entries;
					$lifters += $r[0];
				}
			}
			if ( wp_delete_user( $id ) ) {
				++$done;
			}
		}
		set_transient(
			'owlm_accounts_notice_' . get_current_user_id(),
			$done ? array( 'success', sprintf( '%d %s, med %d %s och %d lyftare.', $done, 1 === $done ? 'konto borttaget' : 'konton borttagna', $entries, 1 === $entries ? 'anmälan' : 'anmälningar', $lifters ) ) : array( 'error', 'Inget konto togs bort.' ),
			60
		);
		wp_safe_redirect( self::url() );
		exit;
	}
}
