<?php
/**
 * Per-article hashtag suggestions: a metabox in the post editor that
 * suggests hashtags (from tags, categories, and keywords extracted from
 * the content) which the author can tick per article. Suggestions include
 * compound phrases (e.g. "low taper fade" -> #LowTaperFade) and are
 * inherited from linked translations.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OCSM_Hashtag_Suggestions {

	const META_KEY = '_ocsm_hashtags';

	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'inherit_from_translations' ), 5, 2 );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
	}

	public static function add_meta_box() {
		add_meta_box(
			'ocsm_hashtags',
			__( 'Social media hashtags', 'one-click-blog-to-social-media' ),
			array( __CLASS__, 'render' ),
			'post',
			'side'
		);
	}

	/**
	 * Split text into lowercase-safe words.
	 */
	private static function words( $text ) {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		return $words ? $words : array();
	}

	private static function is_stopword( $word, $stopwords ) {
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $word ) : strtolower( $word );
		return in_array( $lower, $stopwords, true );
	}

	private static function is_valid_word( $word, $stopwords ) {
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $word ) : strlen( $word );
		if ( $len < 4 ) {
			return false;
		}
		return ! self::is_stopword( $word, $stopwords );
	}

	private static function lower( $word ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $word ) : strtolower( $word );
	}

	/**
	 * Suggested hashtags for an article: its tags, its categories, single
	 * keywords from the content, and compound phrases (word pairs) from the
	 * title and content. Title phrases score highest; frequent body phrases
	 * next; frequent single words last.
	 */
	public static function suggestions( $post_id ) {
		$items = array();

		foreach ( wp_get_post_tags( $post_id, array( 'fields' => 'names' ) ) as $name ) {
			$items[] = $name;
		}
		foreach ( wp_get_post_categories( $post_id, array( 'fields' => 'names' ) ) as $name ) {
			$items[] = $name;
		}

		$stopwords = array(
			'the', 'and', 'for', 'you', 'your', 'with', 'that', 'this', 'from', 'have',
			'are', 'was', 'were', 'not', 'but', 'can', 'will', 'our', 'their', 'when',
			'what', 'which', 'them', 'they', 'has', 'had', 'how', 'why', 'who', 'all',
			'out', 'about', 'into', 'over', 'after', 'before', 'more', 'most', 'some',
			'such', 'only', 'also', 'than', 'then', 'been', 'being', 'its', 'just',
			'one', 'two', 'get', 'got', 'her', 'his', 'she', 'him', 'make', 'made',
			'want', 'need', 'like', 'very', 'much', 'here', 'there', 'where', 'while',
			'because', 'could', 'should', 'would', 'these', 'those', 'other', 'again',
			'still', 'even', 'ever', 'never', 'always', 'between', 'both', 'under',
			'above', 'below', 'each', 'same', 'too', 'own', 'look', 'looks', 'well',
			'time', 'when', 'then', 'them', 'they', 'this', 'that', 'best', 'good',
			'great', 'know', 'more', 'most', 'every', 'everything', 'something',
			'het', 'deze', 'een', 'van', 'met', 'voor', 'niet', 'zijn', 'dat', 'ook',
			'maar', 'bij', 'om', 'er', 'te', 'je', 'wij', 'ons', 'hij', 'zij', 'dan',
			'als', 'naar', 'hoe', 'wat', 'wie', 'waar', 'goed', 'beste', 'elke',
			'per', 'uit', 'dat', 'die', 'door', 'nog', 'veel', 'omdat', 'worden',
		);

		$post = get_post( $post_id );
		if ( ! $post ) {
			return self::clean( $items );
		}

		$title_words   = self::words( $post->post_title );
		$content_words = self::words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) );

		// Frequency of valid single words and word pairs in the body.
		$freq    = array();
		$bigrams = array();
		$count   = count( $content_words );
		for ( $i = 0; $i < $count; $i++ ) {
			$word = $content_words[ $i ];
			if ( self::is_valid_word( $word, $stopwords ) ) {
				$lower = self::lower( $word );
				$freq[ $lower ] = isset( $freq[ $lower ] ) ? $freq[ $lower ] + 1 : 1;
			}
			if ( $i + 1 < $count && self::is_valid_word( $word, $stopwords ) && self::is_valid_word( $content_words[ $i + 1 ], $stopwords ) ) {
				$key = self::lower( $word ) . ' ' . self::lower( $content_words[ $i + 1 ] );
				$bigrams[ $key ] = isset( $bigrams[ $key ] ) ? $bigrams[ $key ] + 1 : 1;
			}
		}

		// Score candidate hashtags. Compound phrases (consecutive words)
		// match how people actually search; title phrases weigh highest.
		$scores = array();

		$title_count = count( $title_words );
		for ( $i = 0; $i < $title_count; $i++ ) {
			$word = $title_words[ $i ];
			if ( ! self::is_valid_word( $word, $stopwords ) ) {
				continue;
			}
			$scores[ $word ] = isset( $scores[ $word ] ) ? $scores[ $word ] + 15 : 15;
			if ( $i + 1 < $title_count && self::is_valid_word( $title_words[ $i + 1 ], $stopwords ) ) {
				$compound = $word . $title_words[ $i + 1 ];
				$scores[ $compound ] = isset( $scores[ $compound ] ) ? $scores[ $compound ] + 40 : 40;
			}
		}

		foreach ( $bigrams as $pair => $n ) {
			$compound = str_replace( ' ', '', $pair );
			$score = $n >= 2 ? 20 + $n * 2 : 4; // repeated phrases beat one-offs
			$scores[ $compound ] = isset( $scores[ $compound ] ) ? $scores[ $compound ] + $score : $score;
		}

		foreach ( $freq as $word => $n ) {
			$scores[ $word ] = isset( $scores[ $word ] ) ? $scores[ $word ] + $n : $n;
		}

		arsort( $scores );
		$keywords = array_slice( array_keys( $scores ), 0, 8 );
		foreach ( $keywords as $keyword ) {
			$items[] = $keyword;
		}

		return self::clean( $items );
	}

	/**
	 * Normalise and de-duplicate, preserving the first casing of each tag.
	 */
	private static function clean( $items ) {
		$clean = array();
		foreach ( $items as $name ) {
			$tag = preg_replace( '/[^\p{L}\p{N}_]+/u', '', str_replace( ' ', '', (string) $name ) );
			if ( '' !== $tag && ! isset( $clean[ self::lower( $tag ) ] ) ) {
				$clean[ self::lower( $tag ) ] = $tag;
			}
		}
		return array_values( $clean );
	}

	public static function render( $post ) {
		wp_nonce_field( 'ocsm_hashtags_save', 'ocsm_hashtags_nonce' );
		$saved = get_post_meta( $post->ID, self::META_KEY, true );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		$suggestions = self::suggestions( $post->ID );
		?>
		<p><?php esc_html_e( 'Tick the hashtags to add to this article\'s Facebook and Instagram posts:', 'one-click-blog-to-social-media' ); ?></p>
		<?php if ( empty( $suggestions ) ) : ?>
			<p><em><?php esc_html_e( 'No suggestions yet — add tags or write some content first.', 'one-click-blog-to-social-media' ); ?></em></p>
		<?php else : ?>
			<?php foreach ( $suggestions as $tag ) : ?>
				<label style="display:block;">
					<input type="checkbox" name="ocsm_hashtag_suggestions[]" value="<?php echo esc_attr( $tag ); ?>" <?php checked( in_array( $tag, $saved, true ) ); ?> />
					#<?php echo esc_html( $tag ); ?>
				</label>
			<?php endforeach; ?>
		<?php endif; ?>
		<p>
			<label for="ocsm_hashtag_custom"><?php esc_html_e( 'Custom hashtags:', 'one-click-blog-to-social-media' ); ?></label>
			<input type="text" class="widefat" id="ocsm_hashtag_custom" name="ocsm_hashtag_custom"
				value="<?php echo esc_attr( implode( ' ', array_diff( $saved, $suggestions ) ) ); ?>"
				placeholder="#amsterdam #haircut" />
		</p>
		<p class="description"><?php esc_html_e( 'Added on top of the automatic hashtags configured in the plugin settings. Hashtag choices are inherited from linked translations.', 'one-click-blog-to-social-media' ); ?></p>
		<?php
	}

	/**
	 * When a translation is created (or saved without using the metabox)
	 * and it has no hashtag choices yet, inherit them from a linked
	 * translation that does.
	 */
	public static function inherit_from_translations( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! $post || 'post' !== $post->post_type ) {
			return;
		}
		if ( isset( $_POST['ocsm_hashtag_suggestions'] ) ) {
			return; // The metabox save handler manages the value.
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$existing = get_post_meta( $post_id, self::META_KEY, true );
		if ( is_array( $existing ) && ! empty( $existing ) ) {
			return;
		}

		if ( ! function_exists( 'pll_get_post_translations' ) ) {
			return;
		}

		foreach ( pll_get_post_translations( $post_id ) as $translation_id ) {
			if ( (int) $translation_id === (int) $post_id ) {
				continue;
			}
			$hashtags = get_post_meta( $translation_id, self::META_KEY, true );
			if ( is_array( $hashtags ) && ! empty( $hashtags ) ) {
				update_post_meta( $post_id, self::META_KEY, $hashtags );
				return;
			}
		}
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['ocsm_hashtags_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['ocsm_hashtags_nonce'] ) ), 'ocsm_hashtags_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || 'post' !== $post->post_type ) {
			return;
		}

		$checked = isset( $_POST['ocsm_hashtag_suggestions'] )
			? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['ocsm_hashtag_suggestions'] ) )
			: array();
		$custom = isset( $_POST['ocsm_hashtag_custom'] )
			? sanitize_text_field( wp_unslash( $_POST['ocsm_hashtag_custom'] ) )
			: '';

		$all = $checked;
		foreach ( preg_split( '/[\s,]+/', trim( $custom ) ) as $word ) {
			$word = ltrim( trim( $word ), '#' );
			if ( '' !== $word ) {
				$all[] = $word;
			}
		}

		$all = array_values( array_unique( array_filter( $all ) ) );
		if ( empty( $all ) ) {
			delete_post_meta( $post_id, self::META_KEY );
		} else {
			update_post_meta( $post_id, self::META_KEY, $all );
		}
	}
}
