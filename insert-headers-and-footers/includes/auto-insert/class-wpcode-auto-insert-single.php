<?php
/**
 * Class to auto-insert snippets on single posts.
 *
 * @package wpcode
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPCode_Auto_Insert_Single.
 */
class WPCode_Auto_Insert_Single extends WPCode_Auto_Insert_Type {

	/**
	 * Pattern for the markers get_content_output() adds, as they appear in content.
	 *
	 * @var string
	 */
	const MARKER_PATTERN = '<!-- wpcode-snippet-n?\d+-\d+-[a-z_]+(?:-\d+)? -->';

	/**
	 * The type unique name (slug).
	 *
	 * @var string
	 */
	public $name = 'single';

	/**
	 * The category of this type.
	 *
	 * @var string
	 */
	public $category = 'page';

	/**
	 * Used to make sure we only output the before post code once.
	 *
	 * @var bool
	 */
	private $did_before_post_output = false;

	/**
	 * Load the available options and labels.
	 *
	 * @return void
	 */
	public function init() {
		$this->locations = array(
			'before_post'      => array(),
			'after_post'       => array(),
			'before_content'   => array(),
			'after_content'    => array(),
			'before_paragraph' => array(),
			'after_paragraph'  => array(),
		);
	}

	/**
	 * Load the label.
	 *
	 * @return void
	 */
	public function load_label() {
		$this->label = __( 'Page, Post, Custom Post Type', 'insert-headers-and-footers' );
	}

	/**
	 * Load the available locations.
	 *
	 * @return void
	 */
	public function load_locations() {
		$this->locations = array(
			'before_post'      => array(
				'label'       => esc_html__( 'Insert Before Post', 'insert-headers-and-footers' ),
				'description' => esc_html__( 'Insert snippet at the beginning of a post.', 'insert-headers-and-footers' ),
			),
			'after_post'       => array(
				'label'       => esc_html__( 'Insert After Post', 'insert-headers-and-footers' ),
				'description' => esc_html__( 'Insert snippet at the end of a post.', 'insert-headers-and-footers' ),
			),
			'before_content'   => array(
				'label'       => esc_html__( 'Insert Before Content', 'insert-headers-and-footers' ),
				'description' => esc_html__( 'Insert snippet at the beginning of the post content.', 'insert-headers-and-footers' ),
			),
			'after_content'    => array(
				'label'       => esc_html__( 'Insert After Content', 'insert-headers-and-footers' ),
				'description' => esc_html__( 'Insert snippet at the end of the post content.', 'insert-headers-and-footers' ),
			),
			'before_paragraph' => array(
				'label'       => esc_html__( 'Insert Before Paragraph', 'insert-headers-and-footers' ),
				'description' => esc_html__( 'Insert snippet before paragraph # of the post content.', 'insert-headers-and-footers' ),
			),
			'after_paragraph'  => array(
				'label'       => esc_html__( 'Insert After Paragraph', 'insert-headers-and-footers' ),
				'description' => esc_html__( 'Insert snippet after paragraph # of the post content.', 'insert-headers-and-footers' ),
			),
		);
	}

	/**
	 * Checks if we are on a singular page and we should be executing hooks.
	 *
	 * @return bool
	 */
	public function conditions() {
		return is_singular();
	}

	/**
	 * Add hooks specific to single posts.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'the_post', array( $this, 'insert_before_post' ) );
		add_filter( 'render_block_core/template-part', array( $this, 'insert_before_post_fse' ), 15, 2 );
		add_action( 'the_content', array( $this, 'insert_after_post' ) );
		add_filter( 'the_content', array( $this, 'insert_before_content' ) );
		add_filter( 'the_content', array( $this, 'insert_after_content' ) );
		add_filter( 'the_content', array( $this, 'insert_after_before_paragraph' ) );
		add_filter( 'the_content', array( $this, 'unwrap_content_markers' ), 11 );
	}

	/**
	 * Insert snippet before the post.
	 *
	 * @param WP_Post $post_object The post object being loaded.
	 *
	 * @return void
	 */
	public function insert_before_post( $post_object ) {
		if ( ! did_action( 'get_header' ) || get_the_ID() !== $post_object->ID || $this->did_before_post_output ) {
			return;
		}
		$this->output_location( 'before_post' );
		$this->did_before_post_output = true;
	}

	/**
	 * In FSE themes there's no "get_header" action to check for, so we hook after the core template-part header block.
	 *
	 * @param string $block_content The normal block HTML that would be sent to the screen.
	 * @param array  $block An array of data about the block, and the way the user configured it.
	 *
	 * @return string
	 */
	public function insert_before_post_fse( $block_content, $block ) {
		// If the get_header action ran we use the classic output method above.
		if ( did_action( 'get_header' ) ) {
			return $block_content;
		}
		if ( ! isset( $block['attrs']['slug'] ) || 'header' !== $block['attrs']['slug'] ) {
			return $block_content;
		}
		$before_post = '';
		$snippets    = $this->get_snippets_for_location( 'before_post' );
		foreach ( $snippets as $snippet ) {
			$before_post .= wpcode()->execute->get_snippet_output( $snippet );
		}

		return $block_content . $before_post;
	}

	/**
	 * Insert snippet output after the content.
	 *
	 * @param string $content The content of the post.
	 *
	 * @return string
	 */
	public function insert_after_content( $content ) {
		$snippets = $this->get_snippets_for_location( 'after_content' );
		foreach ( $snippets as $snippet ) {
			$content .= $this->get_content_output( $snippet, $content, 'after_content' );
		}

		return $content;
	}

	/**
	 * Insert snippet after the post
	 *
	 * @param string $content The post content.
	 *
	 * @return string
	 */
	public function insert_after_post( $content ) {
		$snippets = $this->get_snippets_for_location( 'after_post' );
		foreach ( $snippets as $snippet ) {
			$content .= $this->get_content_output( $snippet, $content, 'after_post' );
		}

		return $content;
	}

	/**
	 * Insert snippets before the content.
	 *
	 * @param string $content The post content.
	 *
	 * @return string
	 */
	public function insert_before_content( $content ) {
		$snippets        = $this->get_snippets_for_location( 'before_content' );
		$snippets_output = '';
		foreach ( $snippets as $snippet ) {
			$snippets_output .= $this->get_content_output( $snippet, $content, 'before_content' );
		}

		return $snippets_output . $content;
	}

	/**
	 * Insert content before or after paragraphs based on settings.
	 *
	 * @param string $content The post content.
	 *
	 * @return string
	 */
	public function insert_after_before_paragraph( $content ) {

		$snippets = $this->get_snippets_for_location( 'before_paragraph' );
		foreach ( $snippets as $snippet ) {
			$auto_insert_number = $snippet->get_auto_insert_number();
			$auto_insert_number = empty( $auto_insert_number ) ? 1 : absint( $auto_insert_number );
			$snippet_output     = $this->get_content_output( $snippet, $content, 'before_paragraph-' . $auto_insert_number );
			$content            = $this->insert_between_paragraphs( $snippet_output, $auto_insert_number, $content, 'before' );
		}

		$snippets = $this->get_snippets_for_location( 'after_paragraph' );
		foreach ( $snippets as $snippet ) {
			$auto_insert_number = $snippet->get_auto_insert_number();
			$auto_insert_number = empty( $auto_insert_number ) ? 1 : absint( $auto_insert_number );
			$snippet_output     = $this->get_content_output( $snippet, $content, 'after_paragraph-' . $auto_insert_number );
			$content            = $this->insert_between_paragraphs( $snippet_output, $auto_insert_number, $content, 'after' );
		}

		return $content;
	}

	/**
	 * Remove the paragraph wrapping and line breaks wpautop() adds around snippet markers.
	 *
	 * Runs at priority 11, after wpautop() in either of its priority 10 positions: block content
	 * moves it after the insert callbacks. On a repeat pass, a marker-only paragraph would add an
	 * empty line, and so would the line break wpautop() makes from output that starts with one:
	 * wpautop() drops a <br /> right after an opening <p> itself, but the marker sits between them.
	 *
	 * @param string $content The post content.
	 *
	 * @return string
	 */
	public function unwrap_content_markers( $content ) {
		if ( false === strpos( $content, '<!-- wpcode-snippet-' ) ) {
			return $content;
		}

		$markers   = '((?:\s*' . self::MARKER_PATTERN . ')+)';
		$unwrapped = preg_replace(
			array(
				'#<p>' . $markers . '\s*</p>#',
				// Also drops wpautop()'s own <br /> when the output starts with a newline and then a <br />.
				'#<p>' . $markers . '\s*(?:<br />\n(?=<br />))?<br\s*/?>\s*#',
			),
			array( '$1', '<p>$1' ),
			$content
		);

		return null === $unwrapped ? $content : $unwrapped;
	}

	/**
	 * Replace snippet markers with spaces of the same length.
	 *
	 * For code that counts words in the content, like the Pro word count locations: the counts and
	 * offsets match the content without markers, and stay valid for the content with them.
	 *
	 * @param string $content The post content.
	 *
	 * @return string
	 */
	public static function mask_content_markers( $content ) {
		if ( false === strpos( $content, '<!-- wpcode-snippet-' ) ) {
			return $content;
		}

		$masked = preg_replace_callback(
			'#' . self::MARKER_PATTERN . '#',
			function ( $marker ) {
				return str_repeat( ' ', strlen( $marker[0] ) );
			},
			$content
		);

		return null === $masked ? $content : $masked;
	}

	/**
	 * Get a snippet's output to insert in the post content, with a marker for the snippet, post and slot.
	 *
	 * Some plugins run the_content again on content that already went through it, LearnDash
	 * lesson pages for example. Content that already has the marker gets an empty string, so the
	 * snippet is shown once and not executed again for it. The slot keeps a snippet the post adds in
	 * a second place, like the metabox does for another paragraph number, from being taken for a repeat.
	 *
	 * @param WPCode_Snippet $snippet The snippet to insert.
	 * @param string         $content The content the output will be added to.
	 * @param string         $slot    The location, with the paragraph number for paragraph locations.
	 *
	 * @return string
	 */
	private function get_content_output( $snippet, $content, $slot ) {
		// The marker must not start with "wp:", which the block parser reads as a block.
		// Network snippet IDs come from the main site, so they get a prefix to not match a site snippet's ID.
		$id     = ( 'wpcode_mu_snippet' === $snippet->post_type ? 'n' : '' ) . $snippet->get_id();
		$marker = '<!-- wpcode-snippet-' . $id . '-' . (int) get_the_ID() . '-' . $slot . ' -->';
		if ( false !== strpos( $content, $marker ) ) {
			return '';
		}

		$output = (string) wpcode()->execute->get_snippet_output( $snippet );

		return '' === $output ? '' : $marker . $output;
	}

	/**
	 * Insert snippet code before or after paragraphs in a post.
	 *
	 * @param string $content_to_insert The content to insert (snippet code output).
	 * @param int    $p_number The paragraph number.
	 * @param string $content_to_add_to The content in which the content should be added.
	 * @param string $before_or_after Add it before or after the paragraph.
	 *
	 * @return string
	 */
	public function insert_between_paragraphs( $content_to_insert, $p_number, $content_to_add_to, $before_or_after = 'after' ) {
		if ( 'before' === $before_or_after ) {
			preg_match_all( '/<p(.*?)>/', $content_to_add_to, $matches );
		} else {
			preg_match_all( '/<\/p>/', $content_to_add_to, $matches );
		}
		$paragraphs = $matches[0];

		// We don't have enough paragraphs to add the snippet.
		if ( count( $paragraphs ) < $p_number ) {
			return $content_to_add_to;
		}

		$p_number = -- $p_number;
		$offset   = 0;
		foreach ( $paragraphs as $p_index => $p ) {
			$position = strpos( $content_to_add_to, $p, $offset );
			if ( $p_index === $p_number ) {
				if ( 'before' === $before_or_after ) {
					$content_to_add_to = substr( $content_to_add_to, 0, $position ) . $content_to_insert . substr( $content_to_add_to, $position );
				} else {
					$content_to_add_to = substr( $content_to_add_to, 0, $position + 4 ) . $content_to_insert . substr( $content_to_add_to, $position + 4 );
				}
				break;
			} else {
				$offset = $position + 1;
			}
		}

		return $content_to_add_to;
	}
}

new WPCode_Auto_Insert_Single();
