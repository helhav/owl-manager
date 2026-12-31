<?php
/**
 * Genvägar för arrangören: förhandsgranskning, Owl-menyn i adminfältet och en ruta på Adminpanelen.
 *
 * @package OwlManager
 */

defined( 'ABSPATH' ) || exit;

class OWLM_Shortcuts {

	public static function init() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 80 );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_setup' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'preview_post_link', array( __CLASS__, 'preview_link' ), 10, 2 );
		add_action( 'add_meta_boxes_' . OWLM_Competitions::POST_TYPE, array( __CLASS__, 'add_preview_box' ) );
	}

	private static function allowed() {
		return current_user_can( OWLM_Export::capability() );
	}

	private static function admin_page( $slug, array $args = array() ) {
		return add_query_arg( array_merge( array( 'post_type' => OWLM_Competitions::POST_TYPE, 'page' => $slug ), $args ), admin_url( 'edit.php' ) );
	}

	/**
	 * Länkarna i Owl-menyn, i ordning. Filtret owlm_shortcuts kan lägga till eller ta bort.
	 *
	 * @return array<string, array{0:string,1:string}> id => [rubrik, adress]
	 */
	public static function links() {
		$list  = array(
			'site'     => array( 'Anmälningssidan', OWLM_Frontend::list_url() ),
			'new'      => array( 'Ny tävling', admin_url( 'post-new.php?post_type=' . OWLM_Competitions::POST_TYPE ) ),
			'all'      => array( 'Alla tävlingar', admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE ) ),
			'entries'  => array( 'Anmälda', self::admin_page( 'owlm-entries' ) ),
			'schedule' => array( 'Körschema', self::admin_page( 'owlm-schedule' ) ),
			'register' => array( 'Licenser och domare', self::admin_page( 'owlm-registers' ) ),
			'settings' => array( 'Inställningar', self::admin_page( 'owlm-settings' ) ),
			'test'     => array( 'Testläge', self::admin_page( 'owlm-test' ) ),
		);
		if ( OWLM_WooCommerce::active() ) {
			$list['orders'] = array( 'Ordrar', admin_url( 'admin.php?page=wc-orders' ) );
			$product        = (int) get_option( OWLM_WooCommerce::OPTION_PRODUCT );
			if ( $product ) {
				$list['product'] = array( 'Produkten i kassan', (string) get_edit_post_link( $product, 'raw' ) );
			}
			if ( function_exists( 'wc_get_page_permalink' ) ) {
				$list['checkout'] = array( 'Kassan', wc_get_page_permalink( 'checkout' ) );
			}
		}
		return apply_filters( 'owlm_shortcuts', $list );
	}

	/* ------------------------------------------------------------------ */
	/* Adminfältet                                                         */
	/* ------------------------------------------------------------------ */

	public static function admin_bar( WP_Admin_Bar $bar ) {
		if ( ! self::allowed() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'owlm',
				'title' => '<span class="ab-icon dashicons dashicons-awards" style="top:2px"></span><span class="ab-label">Owl</span>',
				'href'  => admin_url( 'edit.php?post_type=' . OWLM_Competitions::POST_TYPE ),
				'meta'  => array( 'title' => 'Owl Manager' ),
			)
		);

		$current = self::current_competition();
		if ( $current ) {
			$bar->add_node(
				array(
					'parent' => 'owlm',
					'id'     => 'owlm-preview',
					'title'  => 'Förhandsgranska ' . esc_html( get_the_title( $current ) ),
					'href'   => OWLM_Frontend::preview_url( $current ),
				)
			);
		}
		foreach ( self::links() as $id => $link ) {
			$bar->add_node(
				array(
					'parent' => 'owlm',
					'id'     => 'owlm-' . $id,
					'title'  => esc_html( $link[0] ),
					'href'   => $link[1],
				)
			);
		}
	}

	/** Tävlingen som visas eller redigeras just nu, om någon. */
	private static function current_competition() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( is_admin() ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && OWLM_Competitions::POST_TYPE === $screen->post_type && isset( $_GET['post'] ) ) {
				return absint( $_GET['post'] );
			}
			return 0;
		}
		return isset( $_GET[ OWLM_Frontend::QUERY_ARG ] ) ? absint( $_GET[ OWLM_Frontend::QUERY_ARG ] ) : 0;
		// phpcs:enable
	}

	/* ------------------------------------------------------------------ */
	/* Förhandsgranskning                                                  */
	/* ------------------------------------------------------------------ */

	public static function row_actions( $actions, $post ) {
		if ( OWLM_Competitions::POST_TYPE !== $post->post_type || ! self::allowed() ) {
			return $actions;
		}
		$actions['owlm_preview'] = sprintf( '<a href="%s" target="_blank" rel="noopener">Förhandsgranska</a>', esc_url( OWLM_Frontend::preview_url( $post->ID ) ) );
		$actions['owlm_entries'] = sprintf( '<a href="%s">Anmälda</a>', esc_url( self::admin_page( 'owlm-entries', array( 'competition' => $post->ID ) ) ) );
		return $actions;
	}

	/** WordPress egen Förhandsgranska-knapp går också till anmälningssidan. */
	public static function preview_link( $link, $post ) {
		return $post && OWLM_Competitions::POST_TYPE === $post->post_type ? OWLM_Frontend::preview_url( $post->ID ) : $link;
	}

	public static function add_preview_box( $post ) {
		if ( 'auto-draft' === $post->post_status ) {
			return;
		}
		add_meta_box(
			'owlm_preview',
			'Så ser föreningarna den',
			static function ( $post ) {
				printf(
					'<p><a class="button button-primary" href="%s" target="_blank" rel="noopener">Förhandsgranska</a> <a class="button" href="%s">Anmälda</a></p><p class="description">Fungerar även när tävlingen är dold. Spara först om du har ändrat något.</p>',
					esc_url( OWLM_Frontend::preview_url( $post->ID ) ),
					esc_url( self::admin_page( 'owlm-entries', array( 'competition' => $post->ID ) ) )
				);
			},
			OWLM_Competitions::POST_TYPE,
			'side',
			'high'
		);
	}

	/* ------------------------------------------------------------------ */
	/* Adminpanelen                                                        */
	/* ------------------------------------------------------------------ */

	public static function dashboard_setup() {
		if ( self::allowed() ) {
			wp_add_dashboard_widget( 'owlm_dashboard', 'Tävlingsanmälan', array( __CLASS__, 'dashboard' ) );
		}
	}

	public static function dashboard() {
		$posts    = get_posts(
			array(
				'post_type'      => OWLM_Competitions::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 50,
				'meta_key'       => '_owlm_date',
				'orderby'        => 'meta_value',
				'order'          => 'ASC',
			)
		);
		$today    = current_time( 'Y-m-d' );
		$statuses = OWLM_Data::statuses();
		$short    = array(
			OWLM_Data::STATUS_HIDDEN => 'Dold',
			OWLM_Data::STATUS_OPEN   => 'Öppen',
			OWLM_Data::STATUS_LOCKED => 'Låst',
		);
		$shown    = 0;

		echo '<table class="widefat striped" style="border:0"><thead><tr><th>Tävling</th><th>Läge</th><th style="text-align:right">Lyftare</th></tr></thead><tbody>';
		foreach ( $posts as $post ) {
			$c = OWLM_Competitions::get( $post->ID );
			if ( ! $c || ( $c['date'] && ( $c['end_date'] ? $c['end_date'] : $c['date'] ) < $today ) ) {
				continue; // Tävlingar som redan är över visas inte.
			}
			++$shown;
			$state = $c['published'] ? ( $short[ $c['status'] ] ?? ( $statuses[ $c['status'] ] ?? '' ) ) : 'Utkast';
			if ( $c['published'] && OWLM_Data::STATUS_OPEN === $c['status'] && OWLM_Competitions::deadline_passed( $c, $today ) ) {
				$state = 'Stängd, sista dagen passerad';
			}
			$clubs = count( OWLM_Registrations::entries_for_competition( $c['id'] ) );
			printf(
				'<tr><td><strong>%1$s</strong><br><small>%2$s</small><div class="row-actions visible"><a href="%3$s" target="_blank" rel="noopener">Förhandsgranska</a> | <a href="%4$s">Ändra</a> | <a href="%5$s">Anmälda</a> | <a href="%6$s">Körschema</a></div></td><td>%7$s</td><td style="text-align:right">%8$d<br><small>%9$d %10$s</small></td></tr>',
				esc_html( $c['title'] ),
				esc_html( $c['date'] ? date_i18n( 'j M Y', strtotime( $c['date'] ) ) : 'Inget datum' ),
				esc_url( OWLM_Frontend::preview_url( $c['id'] ) ),
				esc_url( (string) get_edit_post_link( $c['id'] ) ),
				esc_url( self::admin_page( 'owlm-entries', array( 'competition' => $c['id'] ) ) ),
				esc_url( self::admin_page( 'owlm-schedule', array( 'competition' => $c['id'] ) ) ),
				esc_html( $state ),
				(int) OWLM_Registrations::count_lifters( $c['id'] ),
				(int) $clubs,
				1 === $clubs ? 'förening' : 'föreningar'
			);
		}
		if ( ! $shown ) {
			echo '<tr><td colspan="3">Inga kommande tävlingar.</td></tr>';
		}
		echo '</tbody></table><p>';
		$links = self::links();
		foreach ( array( 'new', 'site', 'register', 'orders' ) as $key ) {
			if ( isset( $links[ $key ] ) ) {
				printf( '<a class="button%s" href="%s">%s</a> ', 'new' === $key ? ' button-primary' : '', esc_url( $links[ $key ][1] ), esc_html( $links[ $key ][0] ) );
			}
		}
		echo '</p>';
	}
}
