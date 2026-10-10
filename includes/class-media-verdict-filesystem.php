<?php
/**
 * Filesystem scan: walks the uploads directory, classifies every file as
 * used / orphan / orphan_derivative, and hashes files for duplicate detection.
 *
 * Fail-safe: a file is only flagged orphan when it matches NO known library
 * file and NO resolvable master file.
 *
 * @package Media_Verdict
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filesystem scanner.
 */
class Media_Verdict_Filesystem {

	/**
	 * Batch size for AJAX scans.
	 *
	 * @var int
	 */
	const BATCH = 400;

	/**
	 * Max file size to hash (bytes). Bigger files are classified without hash.
	 *
	 * @var int
	 */
	const HASH_MAX_BYTES = 209715200; // 200 MB.

	/**
	 * Known library files: rel_path => attachment_id. Built once per request.
	 *
	 * @var array|null
	 */
	private static $known = null;

	/**
	 * Uploads basedir.
	 *
	 * @var string
	 */
	private $basedir;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$upload_dir    = wp_upload_dir();
		$this->basedir = wp_normalize_path( $upload_dir['basedir'] );
	}

	/**
	 * Returns the uploads basedir.
	 *
	 * @return string
	 */
	public function basedir() {
		return $this->basedir;
	}

	/**
	 * Counts all files under the uploads dir (for progress bars).
	 *
	 * @return int
	 */
	public function count_all() {
		$n = 0;
		foreach ( $this->walk() as $file ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			++$n;
		}
		return $n;
	}

	/**
	 * Scans one batch of files.
	 *
	 * @param int $offset Offset in the file list.
	 * @param int $limit  Max files.
	 * @return array {done, next_offset, processed}
	 */
	public function scan_batch( $offset, $limit = self::BATCH ) {
		$known     = $this->known_files();
		$processed = 0;
		$i         = 0;

		foreach ( $this->walk() as $rel_path => $abs_path ) {
			if ( $i++ < $offset ) {
				continue;
			}
			if ( $processed >= $limit ) {
				break;
			}
			++$processed;

			$size = @filesize( $abs_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$mtime = @filemtime( $abs_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $size ) {
				continue; // Unreadable; skip (fail-safe: never flag).
			}

			$attachment_id = isset( $known[ $rel_path ] ) ? (int) $known[ $rel_path ] : null;
			$status        = 'orphan';
			if ( $attachment_id ) {
				$status = 'used';
			} elseif ( $this->is_orphan_derivative( $rel_path, $known ) ) {
				$status = 'orphan_derivative';
			}

			$sha256 = '';
			if ( $size > 0 && $size <= self::HASH_MAX_BYTES && $this->is_hashable( $rel_path ) ) {
				$hash = @hash_file( 'sha256', $abs_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( is_string( $hash ) ) {
					$sha256 = $hash;
				}
			}

			Media_Verdict_DB::upsert_file( $rel_path, (int) $size, (int) $mtime, $sha256, $attachment_id, $status );
		}

		$next = $offset + $processed;
		return array(
			'done'        => $processed < $limit,
			'next_offset' => $next,
			'processed'   => $processed,
		);
	}

	/**
	 * Yields rel_path => abs_path for every file under basedir.
	 *
	 * Manual stack walk (not RecursiveDirectoryIterator): skips unreadable
	 * directories silently and yields in deterministic scandir() order, so
	 * batch offsets stay stable across requests.
	 *
	 * @return Generator
	 */
	private function walk() {
		if ( ! is_dir( $this->basedir ) || ! is_readable( $this->basedir ) ) {
			return;
		}
		$stack = array( '' ); // Relative dirs to visit.
		while ( ! empty( $stack ) ) {
			$reldir  = array_pop( $stack );
			$absdir  = $this->basedir . ( '' === $reldir ? '' : '/' . $reldir );
			$entries = @scandir( $absdir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $entries ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$rel = '' === $reldir ? $entry : $reldir . '/' . $entry;
				// Never scan our own quarantine/snapshot data.
				if ( 0 === strpos( $rel, 'media-verdict/' ) ) {
					continue;
				}
				$abs = $this->basedir . '/' . $rel;
				if ( is_dir( $abs ) ) {
					if ( is_readable( $abs ) ) {
						$stack[] = $rel;
					}
					continue;
				}
				if ( ! is_readable( $abs ) ) {
					continue;
				}
				yield $rel => $abs;
			}
		}
	}

	/**
	 * Builds the map of every file WordPress knows: rel_path => attachment_id.
	 * Covers main files, registered thumbnails, scaled originals and original_image.
	 *
	 * @return array
	 */
	private function known_files() {
		if ( null !== self::$known ) {
			return self::$known;
		}
		global $wpdb;

		$map = array();

		// Main files from _wp_attached_file.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file'"
		);
		foreach ( $rows as $row ) {
			$rel = wp_normalize_path( (string) $row->meta_value );
			if ( '' !== $rel ) {
				$map[ $rel ] = (int) $row->post_id;
			}
		}

		// Thumbnails + scaled/originals from _wp_attachment_metadata.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata'"
		);
		foreach ( $rows as $row ) {
			$meta = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $meta ) ) {
				continue;
			}
			$aid = (int) $row->post_id;
			if ( ! empty( $meta['file'] ) ) {
				$map[ wp_normalize_path( (string) $meta['file'] ) ] = $aid;
			}
			if ( ! empty( $meta['original_image'] ) ) {
				$dir  = dirname( wp_normalize_path( (string) $meta['file'] ) );
				$rel  = ( '.' === $dir ? '' : $dir . '/' ) . (string) $meta['original_image'];
				$map[ $rel ] = $aid;
			}
			if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				$dir = dirname( wp_normalize_path( (string) $meta['file'] ) );
				$dir = ( '.' === $dir ) ? '' : $dir . '/';
				foreach ( $meta['sizes'] as $size ) {
					if ( is_array( $size ) && ! empty( $size['file'] ) ) {
						$map[ $dir . (string) $size['file'] ] = $aid;
					}
				}
			}
		}

		self::$known = $map;
		return $map;
	}

	/**
	 * Decides whether a file that matched nothing is a derivative (thumbnail,
	 * retina, scaled, webp) whose master is also gone — the safest orphan class.
	 *
	 * @param string $rel_path Relative path.
	 * @param array  $known    Known-files map.
	 * @return bool
	 */
	private function is_orphan_derivative( $rel_path, array $known ) {
		$masters = $this->master_paths( $rel_path );
		if ( empty( $masters ) ) {
			return false;
		}
		// Any master known to the library or present on disk => plain orphan (conservative).
		foreach ( $masters as $master ) {
			if ( isset( $known[ $master ] ) ) {
				return false;
			}
			if ( file_exists( $this->basedir . '/' . $master ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Resolves probable master files of a derivative.
	 *
	 * @param string $rel_path Relative path.
	 * @return array
	 */
	private function master_paths( $rel_path ) {
		$dir  = dirname( $rel_path );
		$dir  = ( '.' === $dir ) ? '' : $dir . '/';
		$base = basename( $rel_path );

		// Thumbnail: image-300x200.jpg -> image.jpg (extension may differ).
		if ( preg_match( '/^(.*)-\d+x\d+(\.[a-z0-9]+)$/i', $base, $m ) ) {
			$out = array();
			foreach ( $this->master_candidates( $m[1], $m[2] ) as $candidate ) {
				$out[] = $dir . $candidate;
			}
			return $out;
		}
		// Retina: image@2x.jpg -> image.jpg
		if ( preg_match( '/^(.*)@2x(\.[a-z0-9]+)$/i', $base, $m ) ) {
			return array( $dir . $m[1] . $m[2] );
		}
		// Scaled: image-scaled.jpg -> image.jpg
		if ( preg_match( '/^(.*)-scaled(\.[a-z0-9]+)$/i', $base, $m ) ) {
			return array( $dir . $m[1] . $m[2] );
		}
		// WebP twin: image.jpg.webp -> image.jpg
		if ( preg_match( '/^(.*\.jpe?g)\.webp$/i', $base, $m ) ) {
			return array( $dir . $m[1] );
		}
		return array();
	}

	/**
	 * Candidate master names for a thumbnail stem (extension may differ).
	 *
	 * @param string $stem Stem without size suffix.
	 * @param string $ext  Derivative extension (with dot).
	 * @return array
	 */
	private function master_candidates( $stem, $ext ) {
		$candidates = array( $stem . $ext );
		foreach ( array( '.jpg', '.jpeg', '.png', '.gif', '.webp', '.avif' ) as $e ) {
			if ( 0 !== strcasecmp( $e, $ext ) ) {
				$candidates[] = $stem . $e;
			}
		}
		return $candidates;
	}

	/**
	 * Whether a file is worth hashing for duplicate detection.
	 *
	 * @param string $rel_path Relative path.
	 * @return bool
	 */
	private function is_hashable( $rel_path ) {
		return (bool) preg_match( '/\.(jpe?g|png|gif|webp|avif|bmp|tiff?|svg|pdf|mp4|mov|avi|webm|mp3|wav|ogg|zip)$/i', $rel_path );
	}
}
