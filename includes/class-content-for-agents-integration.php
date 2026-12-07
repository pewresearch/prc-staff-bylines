<?php
/**
 * Content for Agents integration.
 *
 * @package PRC\Platform\Staff_Bylines
 */

namespace PRC\Platform\Staff_Bylines;

use Content_For_Agents\Block_Markdown_Registry;
use Content_For_Agents\HTML_To_Markdown_Converter;
use PRC\Platform\Llms_Txt\Llms_Txt_Cache_Invalidator;

/**
 * Supply document authors and wrapper block Markdown, and refresh documents when bylines change.
 */
class Content_For_Agents_Integration {

	/**
	 * Wrapper blocks whose Markdown is their inner blocks' Markdown.
	 *
	 * @var string[]
	 */
	const WRAPPER_BLOCKS = array(
		'prc-block/staff-query',
		'prc-block/bylines-query',
		'prc-block/staff-context-provider',
	);

	/**
	 * Constructor.
	 *
	 * @param Loader $loader Loader instance.
	 */
	public function __construct( $loader ) {
		// Run before other frontmatter integrations so they can read the authors.
		$loader->add_filter( 'content_for_agents_frontmatter', $this, 'add_authors_to_frontmatter', 0, 2 );
		$loader->add_action( 'content_for_agents_register_block_callbacks', $this, 'register_block_callbacks' );
		$loader->add_action( 'save_post_' . Content_Type::$post_object_name, $this, 'staff_saved', 100, 2 );
		$loader->add_action( 'wp_trash_post', $this, 'staff_removed' );
		$loader->add_action( 'before_delete_post', $this, 'staff_removed' );
		$loader->add_action( 'created_term', $this, 'term_changed', 10, 3 );
		$loader->add_action( 'edited_term', $this, 'term_changed', 10, 3 );
		$loader->add_action( 'pre_delete_term', $this, 'term_being_deleted', 10, 2 );
		$loader->add_action( 'deleted_term', $this, 'term_changed', 10, 3 );
	}

	/**
	 * Register the wrapper block callbacks.
	 *
	 * @hook content_for_agents_register_block_callbacks
	 */
	public function register_block_callbacks(): void {
		foreach ( self::WRAPPER_BLOCKS as $block_name ) {
			Block_Markdown_Registry::register( $block_name, array( $this, 'children_to_markdown' ) );
		}
	}

	/**
	 * Convert only a wrapper block's inner blocks, dropping the wrapper's own HTML.
	 *
	 * The wrappers supply query results or block context to their inner blocks
	 * during their own render, so the wrapper must be rendered as a whole.
	 *
	 * @param array $block Parsed block.
	 * @return string Markdown.
	 */
	public function children_to_markdown( array $block ): string {
		$html = render_block( $block );
		return '' === $html ? '' : ( new HTML_To_Markdown_Converter() )->convert( $html );
	}

	/**
	 * Replace the default authors with PRC bylines.
	 *
	 * @hook content_for_agents_frontmatter 0
	 *
	 * @param array<string, mixed> $data Frontmatter data.
	 * @param \WP_Post             $post Post being converted.
	 * @return array<string, mixed>
	 */
	public function add_authors_to_frontmatter( array $data, \WP_Post $post ): array {
		$authors = $this->get_authors_from_bylines( $post );
		if ( ! empty( $authors ) ) {
			$data['authors'] = $authors;
		}
		return $data;
	}

	/**
	 * Return all assigned staff, former-staff, and guest bylines.
	 *
	 * @param \WP_Post $post Post being converted.
	 * @return array<int, array<string, string>>
	 */
	public function get_authors_from_bylines( \WP_Post $post ): array {
		$staff_data = ( new Bylines( $post->ID ) )->format( 'array' );
		if ( is_wp_error( $staff_data ) || ! is_array( $staff_data ) ) {
			return array();
		}

		$authors = array();
		foreach ( $staff_data as $staff ) {
			if ( ! is_array( $staff ) || empty( $staff['name'] ) ) {
				continue;
			}

			$entry = array( 'name' => (string) $staff['name'] );
			if ( ! empty( $staff['job_title'] ) ) {
				$entry['job_title'] = (string) $staff['job_title'];
			}
			if ( ! empty( $staff['link'] ) ) {
				$entry['link'] = (string) $staff['link'];
			}
			$authors[] = $entry;
		}

		return $authors;
	}

	/**
	 * Refresh documents by a saved staff member.
	 *
	 * @hook save_post_staff 100
	 *
	 * @param int      $post_id Saved post ID.
	 * @param \WP_Post $post    Saved post.
	 */
	public function staff_saved( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$this->purge_for_staff( $post->ID );
	}

	/**
	 * Refresh documents while a removed staff member's byline still exists.
	 *
	 * @hook wp_trash_post
	 * @hook before_delete_post
	 *
	 * @param int $post_id Post ID.
	 */
	public function staff_removed( int $post_id ): void {
		if ( get_post_type( $post_id ) === Content_Type::$post_object_name ) {
			$this->purge_for_staff( $post_id );
		}
	}

	/**
	 * A renamed byline changes frontmatter and the agent index.
	 *
	 * @hook created_term
	 * @hook edited_term
	 * @hook deleted_term
	 *
	 * @param int    $term_id  Changed term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function term_changed( int $term_id, int $tt_id, string $taxonomy ): void {
		unset( $tt_id );
		$this->purge_term_documents( $term_id, $taxonomy );
	}

	/**
	 * Refresh documents before the byline's relationships are removed.
	 *
	 * @hook pre_delete_term
	 *
	 * @param int    $term_id  Term being deleted.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function term_being_deleted( int $term_id, string $taxonomy ): void {
		$this->purge_term_documents( $term_id, $taxonomy );
	}

	/**
	 * Refresh documents assigned the byline linked to a staff member.
	 *
	 * @param int $staff_id Staff post ID.
	 */
	private function purge_for_staff( int $staff_id ): void {
		if ( ! function_exists( 'PRC\Primitives\TDS\get_related_term' ) ) {
			return;
		}
		$term = \PRC\Primitives\TDS\get_related_term( $staff_id );
		if ( $term instanceof \WP_Term ) {
			$this->purge_term_documents( (int) $term->term_id, $term->taxonomy );
		}
	}

	/**
	 * Refresh documents assigned a byline, and the agent index.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	private function purge_term_documents( int $term_id, string $taxonomy ): void {
		if ( $term_id <= 0 || Content_Type::$taxonomy_object_name !== $taxonomy ) {
			return;
		}

		if ( class_exists( Llms_Txt_Cache_Invalidator::class ) ) {
			Llms_Txt_Cache_Invalidator::purge_cache();
		}

		// The base plugin batches related-document purges through VIP Cron Control.
		do_action(
			'content_for_agents_purge_related_documents',
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The base plugin queries IDs in batches of 100.
				'tax_query' => array(
					array(
						'taxonomy'         => $taxonomy,
						'terms'            => array( $term_id ),
						'include_children' => false,
					),
				),
			)
		);
	}
}
