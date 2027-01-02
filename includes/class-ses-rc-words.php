<?php
/**
 * Words: finds gear by the names customers use, and corrects known spelling slips in text that comes from Rentman.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Words {

	/** What customers type => what our gear is called. Singular, lower case; any one of the right-hand phrases is a match. */
	const SAME_AS = array(
		'smoke machine'      => array( 'fog machine', 'haze machine' ),
		'smoke'              => array( 'fog machine', 'haze machine', 'smoke' ),
		'fogger'             => array( 'fog machine' ),
		'hazer'              => array( 'haze machine' ),
		'dry ice'            => array( 'low lying fog' ),
		'fairy light'        => array( 'festoon' ),
		'string light'       => array( 'festoon' ),
		'bistro light'       => array( 'festoon' ),
		'karaoke machine'    => array( 'pa kit', 'speaker kit', 'wireless microphone kit' ),
		'karaoke'            => array( 'pa kit', 'speaker kit', 'wireless microphone kit' ),
		'disco ball'         => array( 'mirror ball', 'mirrorball' ),
		'disco light'        => array( 'party light', 'party wash', 'mirror ball', 'mirrorball' ),
		'party light'        => array( 'party light', 'party wash', 'stage wash', 'festoon' ),
		'pa system'          => array( 'pa kit', 'speaker kit', 'column speaker' ),
		'sound system'       => array( 'pa kit', 'speaker kit', 'column speaker' ),
		'portable speaker'   => array( 'battery speaker', 'battery loudspeaker' ),
		'dj deck'            => array( 'dj deck', 'dj multi-player', 'dj mixer' ),
		'dj controller'      => array( 'dj deck', 'dj multi-player', 'dj mixer' ),
		'turntable'          => array( 'dj deck', 'dj multi-player' ),
		'mic'                => array( 'microphone', ' mic ' ),
		'clip on mic'        => array( 'lapel', 'lavalier', 'clip-on' ),
		'clip-on mic'        => array( 'lapel', 'lavalier', 'clip-on' ),
		'lapel mic'          => array( 'lapel', 'lavalier', 'clip-on' ),
		'radio mic'          => array( 'wireless microphone' ),
		'cordless'           => array( 'wireless', 'battery' ),
		'podium'             => array( 'lectern' ),
		'television'         => array( ' tv ' ),
		'tv screen'          => array( ' tv ' ),
		'projector screen'   => array( 'fast fold screen', 'projector screen' ),
		'projection screen'  => array( 'fast fold screen', 'projector screen' ),
		'up light'           => array( 'uplight' ),
		'walkie talkie'      => array( 'radio kit' ),
		'walkie-talkie'      => array( 'radio kit' ),
		'two way radio'      => array( 'radio kit' ),
		'extension lead'     => array( '| power cable', 'extension lead' ),
		'extension cord'     => array( '| power cable', 'extension lead' ),
		'powerpoint clicker' => array( 'presentation clicker' ),
		'slide clicker'      => array( 'presentation clicker' ),
	);

	/** Words that say nothing about which gear is wanted, left out of a search that has other words. */
	const SKIP = array( 'hire', 'hiring', 'rent', 'rental', 'for', 'the', 'and', 'sydney' );

	/** Known slips => correct spelling. Whole words, any case. Fixing the word in Rentman makes its line here unused. */
	const SPELLING = array(
		'alluminium'    => 'aluminium',
		'annodized'     => 'anodized',
		'antena'        => 'antenna',
		'compatibe'     => 'compatible',
		'compatibilty'  => 'compatibility',
		'continous'     => 'continuous',
		'contorller'    => 'controller',
		'convertor'     => 'converter',
		'dyanamic'      => 'dynamic',
		'enviroment'    => 'environment',
		'ethernet networ' => 'ethernet network',
		'k4 channel'    => '4 channel',
		'expeience'     => 'experience',
		'focusand'      => 'focus and',
		'fuuly'         => 'fully',
		'ighter and smaller' => 'lighter and smaller',
		'lavelier'      => 'lavalier',
		'laveliers'     => 'lavaliers',
		'mafrotto'      => 'manfrotto',
		'microconvertor' => 'micro converter',
		'noisey'        => 'noisy',
		'panansonic'    => 'panasonic',
		'piggback'      => 'piggyback',
		'reciever'      => 'receiver',
		'smoothnes'     => 'smoothness',
		'super clamp \\ mafer clamp' => 'Super Clamp / Mafer Clamp',
		'soft boxed'    => 'soft boxes',
		'speeden up'    => 'speed up',
		'high spee'     => 'high speed',
		'texurally'     => 'texturally',
		'uldx2'         => 'ulxd2',
		'utalise'       => 'utilise',
		'compliment your event' => 'complement your event',
		'macbook pro 14″ m1x'   => 'MacBook Pro 14″ M1 Pro',
		'macbook pro 14" m1x'   => 'MacBook Pro 14" M1 Pro',
		'macbook pro m1x'       => 'MacBook Pro M1 Pro',
	);

	public function register(): void {
		add_action( 'pre_get_posts', array( $this, 'outside_search' ) );
		add_filter( 'posts_search', array( $this, 'search' ), 20, 2 );
		add_filter( 'posts_search_orderby', array( $this, 'order' ), 20, 2 );
	}

	/** Correct known slips in a piece of text or HTML. Tags and their attributes are left alone. */
	public static function correct( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		static $pattern = null;
		if ( null === $pattern ) {
			$slips = array_map( static fn( $slip ) => preg_quote( (string) $slip, '/' ), array_keys( self::SPELLING ) );
			usort( $slips, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
			$pattern = '/(?<![\p{L}\p{N}])(?:' . implode( '|', $slips ) . ')(?![\p{L}\p{N}])/iu';
		}
		$parts = preg_split( '/(<[^>]*>)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $part ) {
			if ( '' === $part || '<' === $part[0] ) {
				continue;
			}
			$fixed = preg_replace_callback( $pattern, static fn( $m ) => self::match_case( $m[0], self::SPELLING[ mb_strtolower( $m[0] ) ] ), $part );
			// Feet and inches typed as opening quote marks: 10‘8“ => 10′8″.
			$fixed = null === $fixed ? null : preg_replace( array( '/(?<=\d)‘/u', '/(?<=\d)“/u' ), array( '′', '″' ), $fixed );
			$parts[ $i ] = $fixed ?? $part; // Not valid UTF-8: leave it as it came.
		}
		return implode( '', $parts );
	}

	/** Give the correction the capitals of the word it replaces. */
	private static function match_case( string $was, string $now ): string {
		if ( $now !== mb_strtolower( $now ) ) {
			return $now; // A name with its own capitals.
		}
		if ( $was === mb_strtoupper( $was ) ) {
			return mb_strtoupper( $now );
		}
		if ( preg_match( '/^\p{Lu}.*\p{Ll}\p{Lu}/u', $was ) || preg_match( '/^\p{Lu}.*\s\p{Lu}/u', $was ) ) {
			return ucwords( $now );
		}
		return preg_match( '/^\p{Lu}/u', $was ) ? ucfirst( $now ) : $now;
	}

	/**
	 * Split a search into the things asked for. Each is a list of phrases, and a product must match one phrase of every list.
	 *
	 * @return string[][]
	 */
	public static function wanted( string $search ): array {
		$search = trim( (string) preg_replace( '/[\s,"]+/u', ' ', mb_strtolower( $search ) ) );
		$words  = '' === $search ? array() : array_slice( explode( ' ', $search ), 0, 9 );
		$useful = array_values( array_filter( $words, static fn( $w ) => ! in_array( $w, self::SKIP, true ) ) );
		$words  = $useful ? $useful : $words;
		$wanted = array();
		for ( $i = 0, $n = count( $words ); $i < $n; ) {
			for ( $len = min( 3, $n - $i ); $len >= 1; $len-- ) {
				$phrase = implode( ' ', array_slice( $words, $i, $len ) );
				$same   = self::SAME_AS[ $phrase ] ?? self::SAME_AS[ self::singular( $phrase ) ] ?? null;
				if ( $same || 1 === $len ) {
					$wanted[] = $same ?? array( self::singular( $phrase ) );
					$i       += $len;
					break;
				}
			}
		}
		return $wanted;
	}

	/** "speakers" also finds "speaker". Short words and words ending in ss, us or is stay as typed. */
	private static function singular( string $word ): string {
		return strlen( $word ) > 3 && preg_match( '/[^sui]s$/', $word ) ? substr( $word, 0, -1 ) : $word;
	}

	private static function applies( $query ): bool {
		return $query instanceof WP_Query
			&& ! is_admin()
			&& '' !== trim( (string) $query->get( 's' ) )
			&& array( 'product' ) === array_values( (array) $query->get( 'post_type' ) );
	}

	/**
	 * AI shopping assistants and apps search through WooCommerce's Store API, which only looks for the exact
	 * text in a name or SKU: "PA speakers" found nothing. Send it through the same search as our search box.
	 */
	public function outside_search( $query ): void {
		$text = $query->get( 'search' );
		if ( ! is_string( $text ) || '' === trim( $text ) || '' !== (string) $query->get( 's' )
			|| array( 'product' ) !== array_values( (array) $query->get( 'post_type' ) )
			|| ! defined( 'REST_REQUEST' ) || ! REST_REQUEST || wc_get_product_id_by_sku( trim( $text ) ) ) {
			return;
		}
		$query->set( 's', $text );
		$query->set( 'search', '' );
		if ( in_array( strtok( (string) $query->get( 'orderby' ), ' ' ), array( '', 'date' ), true ) ) {
			$query->set( 'orderby', 'relevance' ); // Best match first, not newest.
		}
	}

	/** SQL that is true when a product's name, text or category has one of the phrases. */
	private static function any_of( array $phrases, bool $name_only = false ): string {
		global $wpdb;
		$or = array();
		foreach ( $phrases as $phrase ) {
			$like = '%' . $wpdb->esc_like( $phrase ) . '%';
			// The spaces let " tv " also match at the start or end of a name.
			$or[] = $wpdb->prepare( "CONCAT(' ', {$wpdb->posts}.post_title, ' ') LIKE %s", $like );
			if ( ! $name_only ) {
				$or[] = $wpdb->prepare( "{$wpdb->posts}.post_excerpt LIKE %s", $like );
				$or[] = $wpdb->prepare( "{$wpdb->posts}.post_content LIKE %s", $like );
				$or[] = $wpdb->prepare(
					"EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} ses_r
						JOIN {$wpdb->term_taxonomy} ses_x ON ses_x.term_taxonomy_id = ses_r.term_taxonomy_id AND ses_x.taxonomy = 'product_cat'
						JOIN {$wpdb->terms} ses_t ON ses_t.term_id = ses_x.term_id
						WHERE ses_r.object_id = {$wpdb->posts}.ID AND ses_t.name LIKE %s )",
					$like
				);
			}
		}
		return '( ' . implode( ' OR ', $or ) . ' )';
	}

	/** Replace WordPress's exact-word search for hire gear. */
	public function search( $sql, $query ) {
		if ( ! self::applies( $query ) ) {
			return $sql;
		}
		$wanted = self::wanted( (string) $query->get( 's' ) );
		if ( ! $wanted ) {
			return $sql;
		}
		return ' AND ' . implode( ' AND ', array_map( static fn( $phrases ) => self::any_of( $phrases ), $wanted ) ) . ' ';
	}

	/** Gear with the words in its name first, then the shop's own order. */
	public function order( $sql, $query ) {
		if ( ! self::applies( $query ) ) {
			return $sql;
		}
		global $wpdb;
		$wanted = self::wanted( (string) $query->get( 's' ) );
		if ( ! $wanted ) {
			return $sql;
		}
		$score = implode( ' + ', array_map( static fn( $phrases ) => self::any_of( $phrases, true ), $wanted ) );
		return "( $score ) DESC, {$wpdb->posts}.menu_order ASC";
	}
}
