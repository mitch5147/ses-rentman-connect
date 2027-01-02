<?php
/**
 * Product sync: Rentman equipment with "In webshop" = Yes  ->  WooCommerce products.
 *
 * Reads from Rentman only. Writes to WooCommerce on this site.
 * Runs in batches through Action Scheduler (bundled with WooCommerce), every 6 hours
 * and on the "Sync now" button.
 *
 * Matching order for an equipment item:
 *   1. product meta _ses_rentman_id
 *   2. SKU equal to the Rentman code
 *   3. exact product name, among products not yet linked to Rentman
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SES_RC_Sync {

	const HOOK_START     = 'ses_rc_sync_start';
	const HOOK_BATCH     = 'ses_rc_sync_batch';
	const GROUP          = 'ses-rentman-connect';
	const BATCH_SIZE     = 20;               // Kept for reference; batches are now limited by time.
	const TIME_BUDGET    = 15;               // Seconds of work per batch, well inside PHP and Action Scheduler limits.
	const IMAGE_TIMEOUT  = 15;               // Seconds to wait for one photo download before skipping it.
	const STALL_AFTER    = 2 * MINUTE_IN_SECONDS; // Quiet this long while "running" = the batch was killed; resume.
	const LOCK_OPTION    = 'ses_rc_batch_lock';  // Time the working batch last showed life. Only one batch works at a time.
	const LOCK_TTL       = 90;                   // A lock older than this belongs to a killed batch.
	const INTERVAL       = 6 * HOUR_IN_SECONDS;
	const QUEUE_OPTION   = 'ses_rc_sync_queue';
	const STATUS_OPTION  = 'ses_rc_sync_status';
	const FOLDERS_OPTION = 'ses_rc_sync_folders';         // Rentman folder id => array( name, parent id ).
	const TERM_FOLDER    = '_ses_rentman_folder';         // product_cat term meta: the Rentman folder id it came from.
	const FACTORS_OPTION = 'ses_rc_sync_factors';         // Rentman hire-length factors: group id => list of array( from, to, factor ). Read only.

	// Product meta keys (shared with the hand-loaded products).
	const META_ID            = '_ses_rentman_id';
	const META_MODE_OVERRIDE = '_ses_pricing_mode';          // Manual: "show" | "request" | "".
	const META_MODE_RENTMAN  = '_ses_rentman_pricing_mode';  // From Rentman's custom field.
	const META_IMAGE_REF     = '_ses_rentman_image';
	const META_SYNCED_AT     = '_ses_rentman_synced_at';
	const META_FACTOR_GROUP  = '_ses_rentman_factor_group';  // Rentman factor group id (hire-length discount table), "" if none.
	const META_KEEP          = '_ses_keep_content';          // "yes" = keep website name, category, descriptions, SEO text and photo.
	const PREVIEW_OPTION     = 'ses_rc_sync_preview';
	const FIRST_DONE_OPTION  = 'ses_rc_first_sync_done';     // Set by the first "Sync now". Automatic 6-hourly runs only start after it.

	/** Fields requested for the sync list. */
	const LIST_FIELDS = array(
		'id',
		'name',
		'code',
		'in_shop',
		'in_archive',
		'rental_sales',
		'shop_featured',
		'shop_description_short',
		'shop_description_long',
		'shop_seo_title',
		'shop_seo_keyword',
		'shop_seo_description',
		'price',
		'folder',
		'image',
		'custom',
		'factor_group',
	);

	private SES_RC_API $api;

	/** @var string[] Problems with the current item (e.g. a photo that did not download). */
	private $notes = array();

	public function __construct( SES_RC_API $api ) {
		$this->api = $api;
	}

	public function register(): void {
		add_action( self::HOOK_START, array( $this, 'start' ) );
		add_action( self::HOOK_BATCH, array( $this, 'batch' ), 10, 2 );
		add_action( 'init', array( $this, 'ensure_schedule' ) );
		add_action( 'init', array( $this, 'resume_if_stalled' ), 20 );
	}

	public function ensure_schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! $this->api->has_token() ) {
			return;
		}
		if ( ! get_option( self::FIRST_DONE_OPTION ) ) {
			// No automatic runs until someone has clicked "Sync now" once.
			if ( as_has_scheduled_action( self::HOOK_START, array(), self::GROUP ) ) {
				as_unschedule_all_actions( self::HOOK_START, array(), self::GROUP );
			}
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK_START, array(), self::GROUP ) ) {
			// First automatic run one full interval after the first sync, never while it is still running.
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK_START, array(), self::GROUP );
		}
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_START, array(), self::GROUP );
			as_unschedule_all_actions( self::HOOK_BATCH, array(), self::GROUP );
		}
	}

	/** Queue a sync to run in the next minute (the "Sync now" button). */
	public function queue_now(): bool {
		if ( ! function_exists( 'as_enqueue_async_action' ) || self::is_busy() ) {
			return false;
		}
		as_enqueue_async_action( self::HOOK_START, array( 'manual' => 1 ), self::GROUP );
		$this->set_status( array( 'state' => 'queued' ) );
		return true;
	}

	/** Let a batch finish even if the request that started it hangs up (LiteSpeed otherwise stops PHP silently). */
	private static function keep_alive(): void {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}

	public static function is_locked(): bool {
		$at = (int) get_option( self::LOCK_OPTION, 0 );
		return $at && ( time() - $at ) < self::LOCK_TTL;
	}

	/** Take the batch lock. add_option() is atomic, so two batches can't both get it. */
	private static function lock(): bool {
		if ( self::is_locked() ) {
			return false;
		}
		delete_option( self::LOCK_OPTION );
		return add_option( self::LOCK_OPTION, time(), '', false );
	}

	/**
	 * Work on the sync for one short step from the open Rentman Connect page, so it doesn't rely only on the
	 * background runner. Does nothing if a batch is already working.
	 */
	public function drive(): void {
		$s = self::status();
		if ( 'running' !== ( $s['state'] ?? '' ) || self::is_locked() || ( time() - (int) ( $s['touched'] ?? 0 ) ) < 20 ) {
			return;
		}
		$this->batch( (int) ( $s['done'] ?? 0 ), (string) ( $s['run'] ?? '' ) );
	}

	/**
	 * A sync is queued or running. A run that has not saved progress for 15 minutes counts as stuck, not busy.
	 */
	public static function is_busy(): bool {
		$s = self::status();
		return in_array( $s['state'] ?? '', array( 'queued', 'running' ), true )
			&& ( time() - (int) ( $s['touched'] ?? 0 ) ) < 15 * MINUTE_IN_SECONDS;
	}

	public static function status(): array {
		$status = get_option( self::STATUS_OPTION, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Progress figures for the admin progress bar.
	 *
	 * @return array{state:string,percent:int,done:int,total:int,current:string,elapsed:int,eta:int|null,created:int,updated:int,hidden:int,errors:int}
	 */
	public static function progress(): array {
		$s       = self::status();
		$state   = (string) ( $s['state'] ?? '' );
		$total   = (int) ( $s['total'] ?? 0 );
		$done    = 'done' === $state ? $total : min( (int) ( $s['done'] ?? 0 ), $total );
		$started = (int) ( $s['started'] ?? 0 );
		$end     = 'running' === $state ? time() : (int) ( $s['finished'] ?? time() );
		$elapsed = $started ? max( 0, $end - $started ) : 0;
		$eta     = null;
		if ( 'running' === $state && $done > 0 && $total > $done && $elapsed > 0 ) {
			$eta = (int) round( ( $total - $done ) * ( $elapsed / $done ) );
		}
		return array(
			'state'   => $state,
			'percent' => $total ? (int) floor( 100 * $done / $total ) : 0,
			'done'    => $done,
			'total'   => $total,
			'current' => (string) ( $s['current'] ?? '' ),
			'elapsed' => $elapsed,
			'eta'     => $eta,
			'created' => (int) ( $s['created'] ?? 0 ),
			'updated' => (int) ( $s['updated'] ?? 0 ),
			'hidden'  => (int) ( $s['hidden'] ?? 0 ),
			'errors'  => count( (array) ( $s['errors'] ?? array() ) ),
		);
	}

	private function set_status( array $changes ): void {
		update_option( self::STATUS_OPTION, array_merge( self::status(), $changes, array( 'touched' => time() ) ), false );
	}

	/**
	 * Step 1 of a sync: fetch the full list from Rentman, then queue batches.
	 */
	public function start( $manual = 0 ): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		self::keep_alive();

		// Automatic runs wait until the first sync has been started by hand.
		if ( ! $manual && ! get_option( self::FIRST_DONE_OPTION ) ) {
			$this->set_status(
				array(
					'state'  => 'waiting',
					'errors' => array( 'Automatic sync is off until the first "Sync now".' ),
				)
			);
			return;
		}

		// The first sync only runs after someone has looked at a preview.
		if ( ! get_option( self::PREVIEW_OPTION ) ) {
			$this->set_status(
				array(
					'state'  => 'waiting',
					'errors' => array( 'Run "Preview sync" first. Nothing is synced until a preview has been checked.' ),
				)
			);
			return;
		}

		// Lock: never start a second run while one is going (the queued "Sync now" itself may start).
		$now = self::status();
		if ( 'running' === ( $now['state'] ?? '' ) && ( time() - (int) ( $now['touched'] ?? 0 ) ) < 15 * MINUTE_IN_SECONDS ) {
			return;
		}

		if ( $manual && ! get_option( self::FIRST_DONE_OPTION ) ) {
			update_option( self::FIRST_DONE_OPTION, time(), false );
		}
		$run = wp_generate_password( 12, false );

		$this->set_status(
			array(
				'state'    => 'running',
				'started'  => time(),
				'created'  => 0,
				'updated'  => 0,
				'hidden'   => 0,
				'errors'   => array(),
				'total'    => 0,
				'finished' => null,
				'done'     => 0,
				'current'  => 'Getting the item list from Rentman',
				'run'      => $run,
			)
		);

		$records = $this->api->get_all( 'equipment', self::LIST_FIELDS );
		if ( is_wp_error( $records ) ) {
			$this->set_status(
				array(
					'state'  => 'failed',
					'errors' => array( $records->get_error_message() ),
				)
			);
			return;
		}

		$folders = $this->load_folders();
		update_option( self::FOLDERS_OPTION, $folders, false );
		$factors = $this->load_factors();
		if ( null !== $factors ) { // Keep the last good table if Rentman didn't answer.
			update_option( self::FACTORS_OPTION, $factors, false );
		}
		$in_shop = array_values( array_filter( $records, fn( $r ) => self::is_shop_item( $r ) && ! $this->in_skipped_folder( $r, $folders ) ) );

		if ( $in_shop && ! array_key_exists( 'price', $in_shop[0] ) ) {
			$this->set_status( array( 'errors' => array( 'Rentman did not send prices: the API token needs the "v1fields:financial_prices" scope. Prices on the website were left unchanged.' ) ) );
		}

		// Safety: never hide the whole shop because of an empty or unexpected answer.
		if ( ! $in_shop ) {
			$this->set_status(
				array(
					'state'  => 'failed',
					'errors' => array( sprintf( 'Rentman returned %d items but none with "In webshop" = Yes. Nothing was changed.', count( $records ) ) ),
				)
			);
			return;
		}

		update_option( self::QUEUE_OPTION, $in_shop, false );

		$this->set_status( array( 'total' => count( $in_shop ) ) );
		$this->hide_missing( array_map( static fn( $r ) => (int) $r['id'], $in_shop ) );

		as_enqueue_async_action( self::HOOK_BATCH, array( 'offset' => 0, 'run' => $run ), self::GROUP );
	}

	/**
	 * Step 2: create or update one batch of products, then queue the next batch.
	 */
	public function batch( $offset = 0, $run = '' ): void {
		$offset = (int) $offset;
		// Only the newest run's batch chain may work; an older chain stops here, so counts never mix.
		$status      = self::status();
		$current_run = (string) ( $status['run'] ?? '' );
		if ( '' !== $current_run && (string) $run !== $current_run ) {
			return;
		}
		if ( 'running' !== ( $status['state'] ?? '' ) ) {
			return;
		}
		if ( ! self::lock() ) {
			// Another batch is working right now: look again shortly instead of working side by side.
			if ( ! as_has_scheduled_action( self::HOOK_BATCH, null, self::GROUP ) ) {
				as_schedule_single_action( time() + 30, self::HOOK_BATCH, array( 'offset' => 0, 'run' => $run ), self::GROUP );
			}
			return;
		}
		self::keep_alive();
		$status = self::status();          // Re-read under the lock.
		$offset = (int) ( $status['done'] ?? 0 ); // Always carry on from the last finished item.
		$queue  = get_option( self::QUEUE_OPTION, array() );
		$queue = is_array( $queue ) ? array_values( $queue ) : array();
		$total = count( $queue );
		$began = microtime( true );
		$i     = $offset;

		while ( $i < $total ) {
			// Stop well inside the server's time limit and hand the rest to a fresh batch.
			if ( $i > $offset && ( microtime( true ) - $began ) > self::TIME_BUDGET ) {
				break;
			}
			$record = $queue[ $i ];
			$label  = sprintf( '%s (Rentman id %d)', $record['name'] ?? '?', (int) ( $record['id'] ?? 0 ) );

			// If the server killed a batch in the middle of this item twice, skip it so one item can't block the run.
			$tries = ( (int) ( $status['working_on'] ?? -1 ) === $i ) ? (int) ( $status['working_tries'] ?? 0 ) + 1 : 1;
			if ( $tries > 2 ) {
				$status['errors'][]      = $label . ': skipped, the server stopped twice while syncing it. It is tried again on the next sync.';
				$status['working_on']    = -1;
				$status['working_tries'] = 0;
				++$i;
				$status['done'] = $i;
				$this->set_status( $status );
				continue;
			}
			$status['working_on']    = $i;
			$status['working_tries'] = $tries;
			$status['done']          = $i;
			$status['current']       = (string) ( $record['name'] ?? '' );
			$this->set_status( $status );

			$this->notes = array();
			try {
				$result = $this->upsert( $record );
				if ( 'created' === $result ) {
					++$status['created'];
				} else {
					++$status['updated'];
				}
			} catch ( Throwable $e ) {
				$status['errors'][] = $label . ': ' . $e->getMessage();
			}
			foreach ( $this->notes as $note ) {
				$status['errors'][] = $label . ': ' . $note;
			}
			++$i;
			$status['errors']        = array_slice( $status['errors'] ?? array(), -50 );
			$status['done']          = $i;
			$status['working_on']    = -1;
			$status['working_tries'] = 0;
			$this->set_status( $status ); // Saved after every item: a killed batch resumes from here.
			update_option( self::LOCK_OPTION, time(), false );
		}

		delete_option( self::LOCK_OPTION );
		if ( $i < $total ) {
			if ( ! as_has_scheduled_action( self::HOOK_BATCH, null, self::GROUP ) ) {
				as_enqueue_async_action( self::HOOK_BATCH, array( 'offset' => $i, 'run' => $run ), self::GROUP );
			}
			return;
		}

		delete_option( self::QUEUE_OPTION );
		$this->set_status(
			array(
				'state'    => 'done',
				'finished' => time(),
				'current'  => '',
				'done'     => $total,
			)
		);
	}

	/**
	 * If a batch was killed by the server (time limit, memory), nothing queues the next one.
	 * Checked on page loads and background runs: after a few quiet minutes, carry on from the last finished item.
	 */
	public function resume_if_stalled(): void {
		$s = self::status();
		if ( 'running' !== ( $s['state'] ?? '' ) || ( time() - (int) ( $s['touched'] ?? 0 ) ) < self::STALL_AFTER ) {
			return;
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! get_option( self::QUEUE_OPTION ) || self::is_locked() ) {
			return;
		}
		// A killed batch can sit "in progress" in the runner for 5 minutes; don't wait for that.
		$this->set_status( array( 'resumed' => (int) ( $s['resumed'] ?? 0 ) + 1 ) ); // Also refreshes "touched", so this queues once.
		as_enqueue_async_action( self::HOOK_BATCH, array( 'offset' => (int) ( $s['done'] ?? 0 ), 'run' => (string) ( $s['run'] ?? '' ) ), self::GROUP );
	}

	/**
	 * Create or update the WooCommerce product for one Rentman item.
	 *
	 * @return string "created" or "updated".
	 */
	public function upsert( array $record ): string {
		$rentman_id = (int) $record['id'];
		$name       = trim( (string) ( $record['name'] ?? '' ) );
		$code       = trim( (string) ( $record['code'] ?? '' ) );

		$product_id = $this->find_product( $rentman_id, $code, $name );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		$created    = false;

		if ( ! $product ) {
			$product = new WC_Product_Simple();
			$created = true;
		}

		$keep = ! $created && 'yes' === (string) $product->get_meta( self::META_KEEP );
		if ( ! $keep ) {
			$product->set_name( '' !== $name ? SES_RC_Words::correct( $name ) : 'Rentman item ' . $rentman_id );
		}
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'visible' );
		// "price" is only sent when the token has the v1fields:financial_prices scope. Never zero a price because it's missing.
		if ( array_key_exists( 'price', $record ) && null !== $record['price'] ) {
			$product->set_regular_price( SES_RC_Settings::web_price( $record['price'] ) );
		}
		$product->set_sale_price( '' );
		$product->set_featured( ! empty( $record['shop_featured'] ) );
		$product->set_virtual( true ); // Hire items are not shipped through WooCommerce.
		$product->set_sold_individually( false );

		$long  = (string) ( $record['shop_description_long'] ?? '' );
		$short = (string) ( $record['shop_description_short'] ?? '' );
		// Empty Rentman text never blanks the website text.
		if ( ! $keep && '' !== trim( wp_strip_all_tags( $long ) ) ) {
			$product->set_description( SES_RC_Words::correct( wp_kses_post( $long ) ) );
		}
		if ( ! $keep && '' !== trim( wp_strip_all_tags( $short ) ) ) {
			$product->set_short_description( SES_RC_Words::correct( wp_kses_post( $short ) ) );
		}

		if ( '' !== $code ) {
			$owner = wc_get_product_id_by_sku( $code );
			if ( ! $owner || $owner === $product->get_id() ) {
				$product->set_sku( $code );
			}
		}

		$category = $this->category_id( $record['folder'] ?? null );
		if ( $category && ( ! $keep || ! $product->get_category_ids() ) ) {
			// Categories made by hand on the website (no Rentman folder behind them) always stay on the product.
			$hand = array_filter(
				$product->get_category_ids(),
				static fn( $term_id ) => '' === (string) get_term_meta( (int) $term_id, self::TERM_FOLDER, true ) && (int) get_option( 'default_product_cat' ) !== (int) $term_id
			);
			$product->set_category_ids( array_values( array_unique( array_merge( array( $category ), array_map( 'intval', $hand ) ) ) ) );
		}

		$product->update_meta_data( self::META_ID, (string) $rentman_id );
		$product->update_meta_data( self::META_MODE_RENTMAN, $this->pricing_mode_from_rentman( $record ) );
		if ( array_key_exists( 'factor_group', $record ) ) {
			$group = (int) SES_RC_API::ref_id( $record['factor_group'] );
			$product->update_meta_data( self::META_FACTOR_GROUP, $group > 0 ? (string) $group : '' );
		}
		if ( ! $keep ) {
			foreach ( array( 'shop_seo_title' => '_ses_seo_title', 'shop_seo_keyword' => '_ses_seo_keyword', 'shop_seo_description' => '_ses_seo_description' ) as $field => $meta ) {
				$value = SES_RC_Words::correct( sanitize_textarea_field( (string) ( $record[ $field ] ?? '' ) ) );
				if ( '' !== $value ) {
					$product->update_meta_data( $meta, $value );
				}
			}
		}
		$product->update_meta_data( self::META_SYNCED_AT, (string) time() );

		$product->save();

		// WooCommerce only rewrites the active price when the day rate changes. A save cut off mid-way once left
		// a product with a day rate but no active price, so make sure they match.
		if ( (string) get_post_meta( $product->get_id(), '_price', true ) !== (string) $product->get_regular_price() ) {
			update_post_meta( $product->get_id(), '_price', $product->get_regular_price() );
			wc_delete_product_transients( $product->get_id() );
		}

		if ( ! $keep ) {
			$this->sync_image( $product, $record['image'] ?? null );
		}

		return $created ? 'created' : 'updated';
	}

	/**
	 * Dry run: fetch the Rentman list and report what the sync would match or create. Writes nothing to products.
	 *
	 * @return array|WP_Error Rows: rentman_id, name, code, match (id|sku|name|new), product_id, product_name.
	 */
	public function preview() {
		$records = $this->api->get_all( 'equipment', array( 'id', 'name', 'code', 'in_shop', 'in_archive', 'rental_sales', 'price', 'folder' ) );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		$folders = $this->load_folders();
		$rows    = array();
		foreach ( $records as $record ) {
			if ( empty( $record['in_shop'] ) || ! empty( $record['in_archive'] ) ) {
				continue;
			}
			$sale = self::is_sale_item( $record );
			if ( $sale || $this->in_skipped_folder( $record, $folders ) ) {
				$rows[] = array(
					'rentman_id'   => (int) $record['id'],
					'name'         => trim( (string) ( $record['name'] ?? '' ) ),
					'code'         => trim( (string) ( $record['code'] ?? '' ) ),
					'match'        => 'skip',
					'reason'       => $sale ? 'Sale item in Rentman' : 'In a "Leave off" folder',
					'product_id'   => 0,
					'product_name' => '',
					'category'     => $this->folder_path( SES_RC_API::ref_id( $record['folder'] ?? null ), $folders ),
				);
				continue;
			}
			$name       = trim( (string) ( $record['name'] ?? '' ) );
			$code       = trim( (string) ( $record['code'] ?? '' ) );
			$product_id = $this->find_product( (int) $record['id'], $code, $name, $how );
			$rows[]     = array(
				'rentman_id'   => (int) $record['id'],
				'name'         => $name,
				'code'         => $code,
				'match'        => $product_id ? $how : 'new',
				'product_id'   => $product_id,
				'product_name' => $product_id ? get_the_title( $product_id ) : '',
				'rentman_price' => array_key_exists( 'price', $record ) && null !== $record['price'] ? (float) $record['price'] : null,
				'new_price'    => array_key_exists( 'price', $record ) && null !== $record['price'] ? SES_RC_Settings::web_price( $record['price'] ) : '',
				'web_price'    => $product_id ? (string) get_post_meta( $product_id, '_regular_price', true ) : '',
				'category'     => $this->folder_path( SES_RC_API::ref_id( $record['folder'] ?? null ), $folders ),
				'check'        => self::looks_like_sale( $name ),
			);
		}
		update_option(
			self::PREVIEW_OPTION,
			array(
				'time' => time(),
				'rows' => $rows,
			),
			false
		);
		return $rows;
	}

	/** "In webshop" = Yes and not archived in Rentman. */
	public static function is_shop_item( array $record ): bool {
		return ! empty( $record['in_shop'] ) && empty( $record['in_archive'] ) && ! self::is_sale_item( $record );
	}

	/** Rentman "Rental or sale" = Sale. Sale items never go in the hire shop. */
	public static function is_sale_item( array $record ): bool {
		return 'sale' === strtolower( trim( (string) ( $record['rental_sales'] ?? '' ) ) );
	}

	/** Hire items whose name suggests a sale item, for a human to check. */
	public static function looks_like_sale( string $name ): bool {
		return (bool) preg_match( '/\bsales?\b|^\s*shop\s*\|/i', $name );
	}

	private function find_product( int $rentman_id, string $code, string $name, &$how = '' ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'meta_key'       => self::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => (string) $rentman_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( $ids ) {
			$how = 'id';
			return (int) $ids[0];
		}

		if ( '' !== $code ) {
			$by_sku = (int) wc_get_product_id_by_sku( $code );
			if ( $by_sku && ! get_post_meta( $by_sku, self::META_ID, true ) ) {
				$how = 'sku';
				return $by_sku;
			}
		}

		if ( '' !== $name ) {
			$by_name = get_posts(
				array(
					'post_type'      => 'product',
					'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
					'title'          => $name,
					'fields'         => 'ids',
					'posts_per_page' => 5,
					'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
						array(
							'key'     => self::META_ID,
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
			if ( 1 === count( $by_name ) ) {
				$how = 'name';
				return (int) $by_name[0];
			}
		}

		return 0;
	}

	/**
	 * Read the "web pricing" custom field chosen on the settings page.
	 * Any value containing "request" (or "no"/"false"/"0" for a yes/no field named "show price") means price on request.
	 */
	private function pricing_mode_from_rentman( array $record ): string {
		// No day rate in Rentman: never show $0, ask for a price instead.
		if ( array_key_exists( 'price', $record ) && (float) $record['price'] <= 0 ) {
			return 'request';
		}
		$key = SES_RC_Settings::get( 'pricing_field' );
		if ( '' === $key ) {
			return '';
		}
		$custom = is_array( $record['custom'] ?? null ) ? $record['custom'] : array();
		$value  = $custom[ $key ] ?? ( $record[ $key ] ?? null );
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'show' : 'request';
		}
		$value = strtolower( trim( (string) $value ) );
		if ( str_contains( $value, 'request' ) || in_array( $value, array( 'no', 'false', '0' ), true ) ) {
			return 'request';
		}
		return 'show';
	}

	/**
	 * Rentman folder tree: id => array( 'name' => ..., 'parent' => id|0 ).
	 */
	private function load_folders(): array {
		$list = $this->api->get_all( 'folders', array( 'id', 'name', 'parent' ) );
		$tree = array();
		if ( ! is_wp_error( $list ) ) {
			foreach ( $list as $folder ) {
				$tree[ (int) $folder['id'] ] = array(
					'name'   => trim( (string) ( $folder['name'] ?? '' ) ),
					'parent' => (int) SES_RC_API::ref_id( $folder['parent'] ?? null ),
				);
			}
		}
		return $tree;
	}

	/**
	 * Rentman hire-length factors (GET /factors, scope v1equipment:read), grouped by factor group:
	 * group id => list of array( 'from' => days, 'to' => days, 'factor' => float ). Null if Rentman didn't answer.
	 */
	private function load_factors(): ?array {
		$list = $this->api->get_all( 'factors', array( 'id', 'from_days', 'to_days', 'factor', 'factor_group' ) );
		if ( is_wp_error( $list ) ) {
			return null;
		}
		$groups = array();
		foreach ( $list as $row ) {
			$group  = (int) SES_RC_API::ref_id( $row['factor_group'] ?? null );
			$factor = str_replace( ',', '.', trim( (string) ( $row['factor'] ?? '' ) ) );
			if ( $group <= 0 || ! is_numeric( $factor ) ) {
				continue;
			}
			$groups[ $group ][] = array(
				'from'   => (int) ( $row['from_days'] ?? 0 ),
				'to'     => (int) ( $row['to_days'] ?? 0 ),
				'factor' => (float) $factor,
			);
		}
		foreach ( $groups as &$rows ) {
			usort( $rows, static fn( $a, $b ) => $a['from'] <=> $b['from'] );
		}
		return $groups;
	}

	/**
	 * Rentman's price factor for hiring $product for $days days: day price x factor = hire price.
	 * Null when the product has no factor group, the table hasn't been read yet, or no row covers $days.
	 * A row with to_days of 0 or less is taken as open-ended.
	 */
	public static function hire_factor( WC_Product $product, int $days ): ?float {
		$group = (int) $product->get_meta( self::META_FACTOR_GROUP );
		if ( $group <= 0 || $days < 1 ) {
			return null;
		}
		$table = get_option( self::FACTORS_OPTION );
		if ( ! is_array( $table ) || empty( $table[ $group ] ) ) {
			return null;
		}
		$found = null;
		foreach ( $table[ $group ] as $row ) {
			if ( $days >= $row['from'] && ( $row['to'] <= 0 || $days <= $row['to'] ) ) {
				$found = (float) $row['factor']; // Rows are sorted by from_days, so the most specific match wins.
			}
		}
		return $found;
	}

	/** Folder ids from the top level down to $folder_id. */
	private function folder_chain( int $folder_id, array $tree ): array {
		$chain = array();
		$seen  = array();
		while ( $folder_id && isset( $tree[ $folder_id ] ) && ! isset( $seen[ $folder_id ] ) ) {
			$seen[ $folder_id ] = true;
			array_unshift( $chain, $folder_id );
			$folder_id = (int) $tree[ $folder_id ]['parent'];
		}
		return $chain;
	}

	private function folder_path( int $folder_id, array $tree ): string {
		return implode( ' > ', array_map( static fn( $id ) => $tree[ $id ]['name'], $this->folder_chain( $folder_id, $tree ) ) );
	}

	/** True when the item sits in (or under) a folder listed in the "Leave off" setting. */
	private function in_skipped_folder( array $record, array $tree ): bool {
		$skip = SES_RC_Settings::skip_folders();
		if ( ! $skip ) {
			return false;
		}
		foreach ( $this->folder_chain( (int) SES_RC_API::ref_id( $record['folder'] ?? null ), $tree ) as $id ) {
			if ( in_array( strtolower( $tree[ $id ]['name'] ), $skip, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Product category for a Rentman folder, nested like the Rentman folder tree.
	 * Terms remember their Rentman folder id, so renaming a folder in Rentman renames nothing twice.
	 */
	private function category_id( $folder_ref ): int {
		$tree  = get_option( self::FOLDERS_OPTION, array() );
		$tree  = is_array( $tree ) ? $tree : array();
		$chain = $this->folder_chain( (int) SES_RC_API::ref_id( $folder_ref ), $tree );
		$term_id = 0;
		foreach ( $chain as $folder_id ) {
			$name = $tree[ $folder_id ]['name'] ?? '';
			if ( '' === $name ) {
				return 0;
			}
			$found = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
					'fields'     => 'ids',
					'number'     => 1,
					'meta_key'   => self::TERM_FOLDER, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => (string) $folder_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);
			if ( ! is_wp_error( $found ) && $found ) {
				$term_id = (int) $found[0];
				continue;
			}
			$existing = term_exists( $name, 'product_cat', $term_id );
			if ( $existing ) {
				$new_id = (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
			} else {
				$made = wp_insert_term( $name, 'product_cat', array( 'parent' => $term_id ) );
				if ( is_wp_error( $made ) ) {
					return $term_id;
				}
				$new_id = (int) $made['term_id'];
			}
			update_term_meta( $new_id, self::TERM_FOLDER, (string) $folder_id );
			$term_id = $new_id;
		}
		return $term_id;
	}

	/**
	 * Download the Rentman image once; only re-download when the Rentman file changes.
	 */
	private function sync_image( WC_Product $product, $image_ref ): void {
		$file_id = SES_RC_API::ref_id( $image_ref );
		if ( ! $file_id || (string) $file_id === (string) $product->get_meta( self::META_IMAGE_REF ) ) {
			return;
		}
		// Never replace a photo that was added on the website by hand.
		if ( $product->get_image_id() && '' === (string) $product->get_meta( self::META_IMAGE_REF ) ) {
			return;
		}

		$file = $this->api->get_one( '/files/' . $file_id );
		if ( is_wp_error( $file ) || empty( $file['url'] ) ) {
			$this->notes[] = 'photo not found in Rentman; tried again next sync.';
			return;
		}

		// A photo already saved by a cut-off earlier try: reuse it instead of downloading a second copy.
		$existing = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_parent'    => $product->get_id(),
				'meta_key'       => '_ses_rentman_file', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => (string) $file_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( $existing ) {
			$product->set_image_id( (int) $existing[0] );
			$product->update_meta_data( self::META_IMAGE_REF, (string) $file_id );
			$product->save();
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( (string) $file['url'], self::IMAGE_TIMEOUT );
		if ( is_wp_error( $tmp ) ) {
			$this->notes[] = 'photo skipped (' . $tmp->get_error_message() . '); tried again next sync.';
			return;
		}

		$filename = sanitize_file_name( (string) ( $file['name'] ?? ( 'rentman-' . $file_id . '.jpg' ) ) );
		$attach   = media_handle_sideload(
			array(
				'name'     => $filename,
				'tmp_name' => $tmp,
			),
			$product->get_id(),
			$product->get_name()
		);

		if ( is_wp_error( $attach ) ) {
			wp_delete_file( $tmp );
			$this->notes[] = 'photo could not be saved (' . $attach->get_error_message() . '); tried again next sync.';
			return;
		}

		update_post_meta( $attach, '_ses_rentman_file', (string) $file_id );
		$product->set_image_id( $attach );
		$product->update_meta_data( self::META_IMAGE_REF, (string) $file_id );
		$product->save();
	}

	/**
	 * Products linked to Rentman whose item is no longer "In webshop" go to Draft (never deleted).
	 */
	private function hide_missing( array $live_ids ): void {
		$linked = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'meta_key'       => self::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		$live   = array_flip( $live_ids );
		$hidden = 0;
		foreach ( $linked as $post_id ) {
			$rid = (int) get_post_meta( $post_id, self::META_ID, true );
			if ( $rid && ! isset( $live[ $rid ] ) ) {
				wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => 'draft',
					)
				);
				++$hidden;
			}
		}
		$this->set_status( array( 'hidden' => $hidden ) );
	}
}
