<?php
/**
 * Code that the customer keeps in a snippet plugin.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the active snippets of WPCode, Code Snippets, Woody Code Snippets,
 * FluentSnippets and Gravity Forms Code Chest, and WordPress's Additional CSS.
 *
 * It reads where each plugin stores them and does not call the plugins, so
 * nothing of a snippet runs. A plugin that is not active runs no snippets,
 * and is skipped.
 */
final class Snippets {

	/**
	 * Names of the plugins that run snippets from the database, by folder.
	 */
	const PLUGINS = array(
		'code-snippets'              => 'Code Snippets',
		'code-snippets-pro'          => 'Code Snippets',
		'insert-headers-and-footers' => 'WPCode',
		'wpcode-premium'             => 'WPCode',
		'insert-php'                 => 'Woody Code Snippets',
	);

	/**
	 * Snippets read from each plugin, the newest first.
	 */
	const LIMIT = 200;

	/**
	 * Bytes of a snippet. A longer one is left out.
	 */
	const MAX_BYTES = 200000;

	/**
	 * All active snippets of this site.
	 *
	 * @return array<int, array{key: string, from: string, title: string, language: string, runs: string, code: string}>
	 */
	public static function active(): array {
		return array_merge(
			self::code_snippets(),
			self::wpcode(),
			self::woody(),
			self::fluent_snippets(),
			self::code_chest(),
			self::additional_css()
		);
	}

	/**
	 * One snippet.
	 *
	 * @param string $from     Plugin.
	 * @param string $id       Its ID there.
	 * @param string $title    Title.
	 * @param string $language Language, as the plugin names it.
	 * @param string $runs     Where it runs, as the plugin names it.
	 * @param string $code     Code.
	 *
	 * @return array
	 */
	private static function snippet( string $from, string $id, string $title, string $language, string $runs, string $code ): array {
		$language = strtolower( $language );

		return array(
			'key'      => $from . ' ' . $id,
			'from'     => $from,
			'title'    => $title,
			'language' => in_array( $language, array( 'css', 'js', 'html' ), true ) ? $language : 'php',
			'runs'     => $runs,
			'code'     => $code,
		);
	}

	/**
	 * Rows of a query. A table that a plugin has not made yet gives none.
	 *
	 * @param string $sql  SQL with placeholders.
	 * @param array  $args Values for them.
	 *
	 * @return object[]
	 */
	private static function rows( string $sql, array $args ): array {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors();
		$rows       = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB -- The callers write the SQL. Nothing may be stored during an operation.

		$wpdb->suppress_errors( $suppressed );

		return (array) $rows;
	}

	/**
	 * Snippets that a plugin stores as posts.
	 *
	 * @param string $type Post type.
	 *
	 * @return object[]
	 */
	private static function posts( string $type ): array {
		global $wpdb;

		return self::rows(
			"SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND LENGTH(post_content) <= %d ORDER BY ID DESC LIMIT %d",
			array( $type, self::MAX_BYTES, self::LIMIT )
		);
	}

	/**
	 * Code Snippets. Snippets of a whole network are left to the network's administrators.
	 *
	 * @return array[]
	 */
	private static function code_snippets(): array {
		global $wpdb;

		if ( ! defined( 'CODE_SNIPPETS_VERSION' ) ) {
			return array();
		}

		$found = array();
		$rows  = self::rows(
			"SELECT id, name, code, scope FROM {$wpdb->prefix}snippets WHERE active = 1 AND LENGTH(code) <= %d ORDER BY id DESC LIMIT %d",
			array( self::MAX_BYTES, self::LIMIT )
		);

		foreach ( $rows as $row ) {
			$scope = (string) $row->scope;

			// A condition is a rule for other snippets.
			if ( 'condition' === $scope ) {
				continue;
			}

			$language = preg_match( '/-(css|js)$/D', $scope, $m ) ? $m[1] : ( preg_match( '/content$/D', $scope ) ? 'html' : 'php' );
			$found[]  = self::snippet( 'Code Snippets', (string) $row->id, (string) $row->name, $language, $scope, (string) $row->code );
		}

		return $found;
	}

	/**
	 * WPCode.
	 *
	 * @return array[]
	 */
	private static function wpcode(): array {
		if ( ! defined( 'WPCODE_VERSION' ) ) {
			return array();
		}

		$found = array();

		foreach ( self::posts( 'wpcode' ) as $post ) {
			$found[] = self::snippet( 'WPCode', (string) $post->ID, $post->post_title, self::term( (int) $post->ID, 'wpcode_type' ), self::term( (int) $post->ID, 'wpcode_location' ), $post->post_content );
		}

		return $found;
	}

	/**
	 * The first term of a post.
	 *
	 * @param int    $post_id  Post.
	 * @param string $taxonomy Taxonomy.
	 *
	 * @return string
	 */
	private static function term( int $post_id, string $taxonomy ): string {
		$terms = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'slugs' ) );

		return is_array( $terms ) && $terms ? (string) $terms[0] : '';
	}

	/**
	 * Woody Code Snippets.
	 *
	 * @return array[]
	 */
	private static function woody(): array {
		if ( ! defined( 'WINP_PLUGIN_VERSION' ) ) {
			return array();
		}

		$found = array();

		foreach ( self::posts( 'wbcr-snippets' ) as $post ) {
			$meta = static function ( $name ) use ( $post ) {
				return (string) get_post_meta( $post->ID, 'wbcr_inp_snippet_' . $name, true );
			};

			if ( ! $meta( 'activate' ) ) {
				continue;
			}

			// Older versions keep the code in the post's meta.
			$code    = '' === $post->post_content ? $meta( 'code' ) : $post->post_content;
			$type    = $meta( 'type' );
			$found[] = self::snippet( 'Woody Code Snippets', (string) $post->ID, $post->post_title, in_array( $type, array( 'text', 'advert' ), true ) ? 'html' : $type, trim( $meta( 'scope' ) . ' ' . $meta( 'location' ) ), strlen( $code ) > self::MAX_BYTES ? '' : $code );
		}

		return $found;
	}

	/**
	 * FluentSnippets, which keeps each snippet in a file.
	 *
	 * @return array[]
	 */
	private static function fluent_snippets(): array {
		// It keeps those of all sites of a network in one folder.
		if ( is_multisite() ) {
			return array();
		}

		// Its must-use file runs the snippets also without the plugin.
		if ( ! defined( 'FLUENT_SNIPPETS_PLUGIN_VERSION' ) && ! defined( 'FLUENT_SNIPPETS_RUNNING_MU' ) ) {
			return array();
		}

		$files = glob( self::folders()['FluentSnippets'] . '/*.php' );
		$found = array();

		foreach ( array_slice( $files ? $files : array(), 0, self::LIMIT ) as $file ) {
			$text = filesize( $file ) <= self::MAX_BYTES ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of this site.

			if ( ! preg_match( '~// <Internal Doc Start>\s*+/\*(.*?)\*/.*?// <Internal Doc End> \?>\n?~s', $text, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}

			$meta = static function ( $name ) use ( $m ) {
				return preg_match( '/^[ \t*]*+@' . $name . ':[ \t]*+(.*+)$/m', $m[1][0], $value ) ? trim( $value[1] ) : '';
			};

			if ( 'published' === $meta( 'status' ) ) {
				$type    = strtolower( $meta( 'type' ) );
				$found[] = self::snippet( 'FluentSnippets', basename( $file ), $meta( 'name' ), 'php_content' === $type ? 'html' : $type, $meta( 'run_at' ), substr( $text, $m[0][1] + strlen( $m[0][0] ) ) );
			}
		}

		return $found;
	}

	/**
	 * Folders of the plugins that run snippets from files, by plugin. Code
	 * Snippets does that only when it is set to.
	 *
	 * @return array<string, string>
	 */
	public static function folders(): array {
		$fluent = defined( 'FLUENT_SNIPPETS_STORAGE_DIR' ) ? (string) constant( 'FLUENT_SNIPPETS_STORAGE_DIR' ) : '';

		return array(
			'FluentSnippets' => untrailingslashit( '' === $fluent ? WP_CONTENT_DIR . '/fluent-snippet-storage' : $fluent ),
			'Code Snippets'  => WP_CONTENT_DIR . '/code-snippets',
		);
	}

	/**
	 * Gravity Forms Code Chest, which keeps JavaScript and CSS for each form.
	 *
	 * @return array[]
	 */
	private static function code_chest(): array {
		global $wpdb;

		if ( ! class_exists( 'GWiz_GF_Code_Chest', false ) ) {
			return array();
		}

		$found = array();
		$rows  = self::rows(
			"SELECT f.id, f.form_id, f.meta, g.title FROM {$wpdb->prefix}gf_addon_feed f LEFT JOIN {$wpdb->prefix}gf_form g ON g.id = f.form_id WHERE f.addon_slug = %s AND LENGTH(f.meta) <= %d ORDER BY f.id DESC LIMIT %d",
			array( 'gf-code-chest', self::MAX_BYTES, self::LIMIT )
		);

		foreach ( $rows as $row ) {
			$meta = json_decode( (string) $row->meta, true );

			foreach ( array( 'js', 'css' ) as $language ) {
				$code = is_array( $meta ) ? ( $meta[ 'code_chest_' . $language ] ?? '' ) : '';

				if ( is_string( $code ) && '' !== $code ) {
					$found[] = self::snippet( 'Gravity Forms Code Chest', $row->id . ' ' . $language, (string) $row->title, $language, 'form ' . $row->form_id, html_entity_decode( $code, ENT_QUOTES ) );
				}
			}
		}

		return $found;
	}

	/**
	 * WordPress's Additional CSS for the active theme. wp_get_custom_css()
	 * stores where it found it, and an operation may not write.
	 *
	 * @return array[]
	 */
	private static function additional_css(): array {
		global $wpdb;

		$rows = self::rows(
			"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type = 'custom_css' AND post_status = 'publish' AND post_name = %s AND LENGTH(post_content) <= %d ORDER BY ID DESC LIMIT 1",
			array( sanitize_title( get_stylesheet() ), self::MAX_BYTES )
		);

		return $rows ? array( self::snippet( 'WordPress', (string) $rows[0]->ID, 'Additional CSS', 'css', 'everywhere', $rows[0]->post_content ) ) : array();
	}
}
