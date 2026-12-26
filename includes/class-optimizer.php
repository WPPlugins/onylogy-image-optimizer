<?php
/**
 * Server-side file operations for the optimizer. The server NEVER encodes an
 * image — the browser sends already-optimized bytes. This class only:
 *   - flags new uploads as pending (so nothing is missed),
 *   - applies the resize-on-upload threshold via core,
 *   - backs up originals, then REPLACES the attachment's own file in place
 *     (so Media Library, theme, and page builders all serve the optimized /
 *     next-gen file automatically — no separate "sibling" file, no front-end
 *     rewriting needed),
 *   - records savings, and restores from backup.
 *
 * @package Onylogy_Image_Optimizer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Optimizer (storage side).
 */
class ONYIO_Optimizer {

	/**
	 * Settings.
	 *
	 * @var ONYIO_Settings
	 */
	private $settings;

	/**
	 * Attachments helper.
	 *
	 * @var ONYIO_Attachments
	 */
	private $attachments;

	/**
	 * Constructor.
	 *
	 * @param ONYIO_Settings    $settings    Settings.
	 * @param ONYIO_Attachments $attachments Attachments helper.
	 */
	public function __construct( $settings, $attachments ) {
		$this->settings    = $settings;
		$this->attachments = $attachments;

		add_filter( 'wp_generate_attachment_metadata', array( $this, 'mark_pending' ), 20, 2 );
		add_filter( 'big_image_size_threshold', array( $this, 'resize_threshold' ) );
	}

	/**
	 * Flag every freshly generated attachment as pending optimization.
	 *
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array Unmodified metadata.
	 */
	public function mark_pending( $metadata, $attachment_id ) {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return $metadata;
		}
		$rec = $this->attachments->record( $attachment_id );
		if ( empty( $rec['status'] ) ) {
			update_post_meta( $attachment_id, ONYIO_Attachments::META_KEY, array( 'status' => 'pending' ) );
		}
		return $metadata;
	}

	/**
	 * Feed the configured max dimension into core's on-upload downscale.
	 *
	 * @param int $threshold Default threshold.
	 * @return int
	 */
	public function resize_threshold( $threshold ) {
		$max = (int) $this->settings->get( 'resizeMax' );
		return $max > 0 ? $max : $threshold;
	}

	/**
	 * Protected backup root under the uploads directory. Backups live under the
	 * plugin slug folder so they stay inside the site's uploads area, with an
	 * access-deny rule and unguessable per-attachment folder names.
	 *
	 * @return string Absolute path (trailing slash).
	 */
	private function backups_root() {
		$uploads = wp_get_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . 'onylogy-image-optimizer/backups/';
	}

	/**
	 * Backup directory for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string Absolute path (trailing slash).
	 */
	private function backup_dir( $attachment_id ) {
		return $this->backups_root() . (int) $attachment_id . '/';
	}

	/**
	 * Whether a path is inside the site's uploads directory.
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	private function is_uploads_path( $path ) {
		$uploads = wp_get_upload_dir();
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$path    = wp_normalize_path( $path );
		return 0 === strpos( $path, $base ) && false === strpos( $path, '..' );
	}

	/**
	 * Create and protect the backup root from direct web access.
	 *
	 * @return bool True if the protected root exists and is writable.
	 */
	private function protect_backups() {
		$root = $this->backups_root();
		if ( ! wp_mkdir_p( $root ) ) {
			return false;
		}
		$guards = array(
			'.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'index.php' => "<?php\n// Silence is golden.\n",
		);
		foreach ( $guards as $name => $contents ) {
			$path = $root . $name;
			if ( ! file_exists( $path ) ) {
				@file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		return is_writable( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	}

	/**
	 * Verify uploaded bytes are actually an image of the claimed format.
	 *
	 * @param string $tmp    Uploaded temp file.
	 * @param string $format jpeg|png|webp|avif.
	 * @return bool
	 */
	private function verify_image( $tmp, $format ) {
		if ( ! is_file( $tmp ) || ! is_readable( $tmp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
			return false;
		}
		$detected = wp_get_image_mime( $tmp );
		$expected = $this->mime_for( $format );
		if ( $detected && $detected !== $expected ) {
			return false;
		}
		$head = @file_get_contents( $tmp, false, null, 0, 32 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_string( $head ) ) {
			return false;
		}
		switch ( $format ) {
			case 'jpeg':
				return 0 === strncmp( $head, "\xFF\xD8\xFF", 3 );
			case 'png':
				return 0 === strncmp( $head, "\x89PNG\r\n\x1A\n", 8 );
			case 'webp':
				return 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 );
			case 'avif':
				return 'ftyp' === substr( $head, 4, 4 ) && in_array( substr( $head, 8, 4 ), array( 'avif', 'avis' ), true );
		}
		return false;
	}

	/**
	 * MIME type for a format key.
	 *
	 * @param string $format jpeg|png|webp|avif.
	 * @return string
	 */
	private function mime_for( $format ) {
		$map = array(
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
			'avif' => 'image/avif',
		);
		return isset( $map[ $format ] ) ? $map[ $format ] : 'application/octet-stream';
	}

	/**
	 * File extension to use for a format, preserving the existing extension
	 * when the format family hasn't actually changed (e.g. don't rename a
	 * .jpeg to .jpg just because we recompressed it).
	 *
	 * @param string $format  jpeg|png|webp|avif.
	 * @param string $old_ext The file's current extension.
	 * @return string
	 */
	private function ext_for( $format, $old_ext ) {
		$old_ext = strtolower( $old_ext );
		$family  = array(
			'jpeg' => array( 'jpg', 'jpeg' ),
			'png'  => array( 'png' ),
			'webp' => array( 'webp' ),
			'avif' => array( 'avif' ),
		);
		if ( isset( $family[ $format ] ) && in_array( $old_ext, $family[ $format ], true ) ) {
			return $old_ext;
		}
		$default = array(
			'jpeg' => 'jpg',
			'png'  => 'png',
			'webp' => 'webp',
			'avif' => 'avif',
		);
		return isset( $default[ $format ] ) ? $default[ $format ] : $old_ext;
	}

	/**
	 * Store an optimized file, REPLACING the attachment's own size file (and
	 * its extension/MIME type, if the format changed). Called by the REST
	 * endpoint after validating caps.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $size          Size key (must exist for this attachment).
	 * @param string $format        'jpeg' | 'png' | 'webp' | 'avif' — the winning format.
	 * @param string $tmp           Absolute path to the uploaded temp file.
	 * @param int    $width         Output width.
	 * @param int    $height        Output height.
	 * @param int    $original_size Reported original byte size.
	 * @return array|WP_Error { saved, newSize } or error.
	 */
	public function store( $attachment_id, $size, $format, $tmp, $width, $height, $original_size ) {
		if ( ! in_array( $format, array( 'jpeg', 'png', 'webp', 'avif' ), true ) || ! $this->verify_image( $tmp, $format ) ) {
			return new WP_Error( 'onyio_bad_file', 'The uploaded file is not a valid image of the chosen format.', array( 'status' => 400 ) );
		}
		$paths = $this->attachments->allowed_paths( $attachment_id );
		if ( ! isset( $paths[ $size ] ) ) {
			return new WP_Error( 'onyio_bad_size', 'Unknown size for this attachment.', array( 'status' => 400 ) );
		}
		$old_path = $paths[ $size ];
		if ( ! $this->is_uploads_path( $old_path ) ) {
			return new WP_Error( 'onyio_bad_path', 'Attachment file is outside the uploads directory.', array( 'status' => 400 ) );
		}
		$new_bytes = (int) @filesize( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.filesize_filesize
		if ( $new_bytes <= 0 ) {
			return new WP_Error( 'onyio_empty', 'The uploaded file is empty.', array( 'status' => 400 ) );
		}

		$rec = $this->attachments->record( $attachment_id );

		// One-time backup of every current size file + a full metadata/mime
		// snapshot, taken before any writes so Restore can put everything
		// back exactly as it was. Abort if the backup could not be written.
		if ( $this->settings->get( 'backup' ) && empty( $rec['backed_up'] ) ) {
			if ( ! $this->snapshot( $attachment_id ) ) {
				return new WP_Error( 'onyio_backup_failed', 'Could not back up the original before optimizing.', array( 'status' => 500 ) );
			}
			$rec = $this->attachments->record( $attachment_id );
		}

		$old_ext  = pathinfo( $old_path, PATHINFO_EXTENSION );
		$new_ext  = $this->ext_for( $format, $old_ext );
		$new_path = trailingslashit( dirname( $old_path ) ) . pathinfo( $old_path, PATHINFO_FILENAME ) . '.' . $new_ext;

		// Never overwrite a different attachment's file when a format conversion
		// picks an extension that already exists for another same-basename image.
		if ( $new_path !== $old_path && file_exists( $new_path ) ) {
			$new_path = trailingslashit( dirname( $old_path ) ) . wp_unique_filename( dirname( $old_path ), wp_basename( $new_path ) );
		}
		if ( ! $this->is_uploads_path( $new_path ) || ( $new_path !== $old_path && file_exists( $new_path ) ) ) {
			return new WP_Error( 'onyio_bad_path', 'Refusing to overwrite an existing file.', array( 'status' => 409 ) );
		}

		if ( ! $this->write_file( $tmp, $new_path ) ) {
			return new WP_Error( 'onyio_write', 'Could not write optimized file.', array( 'status' => 500 ) );
		}
		if ( $new_path !== $old_path && file_exists( $old_path ) ) {
			wp_delete_file( $old_path );
		}

		$mime = $this->mime_for( $format );

		if ( 'full' === $size ) {
			update_post_meta( $attachment_id, '_wp_attached_file', _wp_relative_upload_path( $new_path ) );
			wp_update_post( array( 'ID' => $attachment_id, 'post_mime_type' => $mime ) );

			$meta = wp_get_attachment_metadata( $attachment_id );
			if ( ! is_array( $meta ) ) {
				$meta = array();
			}
			$meta['file']     = _wp_relative_upload_path( $new_path );
			$meta['filesize'] = $new_bytes;
			if ( $width > 0 && $height > 0 ) {
				$meta['width']  = $width;
				$meta['height'] = $height;
			}
			wp_update_attachment_metadata( $attachment_id, $meta );
		} else {
			$meta = wp_get_attachment_metadata( $attachment_id );
			if ( is_array( $meta ) && isset( $meta['sizes'][ $size ] ) ) {
				$meta['sizes'][ $size ]['file']      = basename( $new_path );
				$meta['sizes'][ $size ]['mime-type'] = $mime;
				$meta['sizes'][ $size ]['filesize']  = $new_bytes;
				if ( $width > 0 && $height > 0 ) {
					$meta['sizes'][ $size ]['width']  = $width;
					$meta['sizes'][ $size ]['height'] = $height;
				}
				wp_update_attachment_metadata( $attachment_id, $meta );
			}
		}

		if ( ! isset( $rec['files'][ $size ] ) || ! is_array( $rec['files'][ $size ] ) ) {
			$rec['files'][ $size ] = array();
		}
		$rec['files'][ $size ]['o'] = max( isset( $rec['files'][ $size ]['o'] ) ? (int) $rec['files'][ $size ]['o'] : 0, (int) $original_size );
		$rec['files'][ $size ]['n'] = $new_bytes;
		update_post_meta( $attachment_id, ONYIO_Attachments::META_KEY, $rec );

		return array(
			'saved'   => max( 0, (int) $original_size - $new_bytes ),
			'newSize' => $new_bytes,
		);
	}

	/**
	 * Record the original size of a size file that wasn't replaced (no
	 * candidate beat it), so savings math stays correct.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $size          Size key.
	 * @param int    $original_size Original byte size.
	 */
	public function record_original( $attachment_id, $size, $original_size ) {
		$rec = $this->attachments->record( $attachment_id );
		if ( ! isset( $rec['files'][ $size ] ) || ! is_array( $rec['files'][ $size ] ) ) {
			$rec['files'][ $size ] = array();
		}
		$rec['files'][ $size ]['o'] = max(
			isset( $rec['files'][ $size ]['o'] ) ? (int) $rec['files'][ $size ]['o'] : 0,
			(int) $original_size
		);
		update_post_meta( $attachment_id, ONYIO_Attachments::META_KEY, $rec );
	}

	/**
	 * Finalize an attachment: recompute totals and mark done.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array The record.
	 */
	public function complete( $attachment_id ) {
		$rec  = $this->attachments->record( $attachment_id );
		$orig = 0;
		$opt  = 0;
		if ( ! empty( $rec['files'] ) ) {
			foreach ( $rec['files'] as $f ) {
				if ( ! isset( $f['o'] ) ) {
					continue;
				}
				$orig += (int) $f['o'];
				$opt  += isset( $f['n'] ) ? (int) $f['n'] : (int) $f['o'];
			}
		}
		$rec['original']  = $orig;
		$rec['optimized'] = $opt;
		$rec['saved']     = max( 0, $orig - $opt );
		$rec['status']    = 'done';
		update_post_meta( $attachment_id, ONYIO_Attachments::META_KEY, $rec );
		return $rec;
	}

	/**
	 * Restore an attachment to exactly the state it was in before its first
	 * optimization: original files, original filenames/extensions, original
	 * MIME type and metadata.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function restore( $attachment_id ) {
		$rec   = $this->attachments->record( $attachment_id );
		$token = isset( $rec['backup_token'] ) ? (string) $rec['backup_token'] : '';
		if ( empty( $rec['backed_up'] ) || ! preg_match( '/^[A-Za-z0-9]{20,64}$/', $token ) ) {
			return false;
		}
		$src = $this->backup_dir( $attachment_id ) . $token . '/';
		if ( ! is_dir( $src ) ) {
			return false;
		}

		$backups = array();
		foreach ( (array) glob( $src . '*' ) as $file ) {
			if ( is_file( $file ) ) {
				$backups[] = $file;
			}
		}
		if ( empty( $backups ) ) {
			return false;
		}

		$full_path = get_attached_file( $attachment_id );
		if ( ! $full_path ) {
			return false;
		}
		$target_dir = trailingslashit( dirname( $full_path ) );
		if ( ! $this->is_uploads_path( $target_dir ) ) {
			return false;
		}

		// Only files that belonged to THIS attachment's original layout (the
		// snapshot's attached-file pointer and metadata) may ever be restored,
		// and only under their original names. A backup basename on its own
		// proves nothing: if another attachment has since reused that
		// filename in the same folder, writing to it would overwrite the
		// other attachment's file.
		$expected = array();
		if ( ! empty( $rec['attached_backup'] ) ) {
			$expected[ wp_basename( (string) $rec['attached_backup'] ) ] = true;
		}
		if ( ! empty( $rec['meta_backup'] ) && is_array( $rec['meta_backup'] ) ) {
			if ( ! empty( $rec['meta_backup']['file'] ) ) {
				$expected[ wp_basename( (string) $rec['meta_backup']['file'] ) ] = true;
			}
			if ( ! empty( $rec['meta_backup']['sizes'] ) && is_array( $rec['meta_backup']['sizes'] ) ) {
				foreach ( $rec['meta_backup']['sizes'] as $info ) {
					if ( ! empty( $info['file'] ) ) {
						$expected[ wp_basename( (string) $info['file'] ) ] = true;
					}
				}
			}
		}
		if ( empty( $expected ) ) {
			return false;
		}

		// This attachment's current files: the only existing files Restore
		// may overwrite. Remembered now so format leftovers can be removed
		// after the originals are back.
		$current            = $this->attachments->allowed_paths( $attachment_id );
		$current_normalized = array();
		foreach ( $current as $path ) {
			$current_normalized[ wp_normalize_path( $path ) ] = true;
		}

		// Stage verified copies inside the plugin's protected uploads folder
		// (an unguessable staging folder under the access-denied backup root)
		// before any live file is touched. Nothing is moved until every
		// backup is staged, size-verified, and collision-checked, so a
		// failure never deletes current files or the backup itself.
		if ( ! $this->protect_backups() ) {
			return false;
		}
		$stage_dir = $this->backups_root() . 'staging/' . $token . '-' . wp_generate_password( 12, false, false ) . '/';
		if ( ! wp_mkdir_p( $stage_dir ) ) {
			return false;
		}

		$staged = array();
		foreach ( $backups as $backup ) {
			$name = wp_basename( $backup );
			if ( ! isset( $expected[ $name ] ) ) {
				$this->rrmdir( $stage_dir );
				return false;
			}
			$target = $target_dir . $name;
			if ( ! $this->is_uploads_path( $target ) ) {
				$this->rrmdir( $stage_dir );
				return false;
			}
			// Collision guard: an existing target may only be overwritten
			// when it is this attachment's own current file, or when its
			// bytes already match the backup (a previous restore attempt
			// that failed part-way — making a retry safe and idempotent).
			// Anything else belongs to another attachment: abort untouched.
			if ( file_exists( $target ) && ! isset( $current_normalized[ wp_normalize_path( $target ) ] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_exists
				$target_size = @filesize( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.filesize_filesize
				$backup_size = @filesize( $backup ); // phpcs:ignore WordPress.WP.AlternativeFunctions.filesize_filesize
				$target_hash = @md5_file( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$backup_hash = @md5_file( $backup ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$already_restored = false !== $target_size && $target_size === $backup_size
					&& false !== $target_hash && $target_hash === $backup_hash;
				if ( ! $already_restored ) {
					$this->rrmdir( $stage_dir );
					return false;
				}
			}
			$stage = $stage_dir . $name;
			if ( ! @copy( $backup, $stage ) || @filesize( $stage ) !== @filesize( $backup ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.filesize_filesize
				$this->rrmdir( $stage_dir );
				return false;
			}
			$staged[] = array(
				'tmp'    => $stage,
				'target' => $target,
				'name'   => $name,
			);
		}

		foreach ( $staged as $s ) {
			if ( ! $this->move_file( $s['tmp'], $s['target'] ) ) {
				$this->rrmdir( $stage_dir );
				return false;
			}
		}
		$this->rrmdir( $stage_dir );

		$restored = array_fill_keys( array_column( $staged, 'name' ), true );
		foreach ( $current as $path ) {
			if ( ! isset( $restored[ wp_basename( $path ) ] ) && $this->is_uploads_path( $path ) && file_exists( $path ) ) {
				wp_delete_file( $path );
			}
		}

		// Restore MIME type, the attached-file pointer, and the full metadata
		// snapshot (covers filenames, dimensions, and per-size MIME types).
		if ( ! empty( $rec['mime_backup'] ) ) {
			wp_update_post( array( 'ID' => $attachment_id, 'post_mime_type' => $rec['mime_backup'] ) );
		}
		if ( ! empty( $rec['attached_backup'] ) ) {
			update_post_meta( $attachment_id, '_wp_attached_file', $rec['attached_backup'] );
		}
		if ( ! empty( $rec['meta_backup'] ) && is_array( $rec['meta_backup'] ) ) {
			wp_update_attachment_metadata( $attachment_id, $rec['meta_backup'] );
		}

		delete_post_meta( $attachment_id, ONYIO_Attachments::META_KEY );
		$this->rrmdir( $this->backup_dir( $attachment_id ) );
		return true;
	}

	/**
	 * Snapshot an attachment's current file layout before the first write:
	 * back up every size file under an unguessable token folder inside the
	 * protected backup root, and record the MIME type / attached-file pointer /
	 * full metadata needed to restore it.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool True if every original file was backed up.
	 */
	private function snapshot( $attachment_id ) {
		$files = $this->attachments->size_files( $attachment_id );
		if ( empty( $files ) || ! $this->protect_backups() ) {
			return false;
		}
		$dir = $this->backup_dir( $attachment_id );
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$token = preg_replace( '/[^A-Za-z0-9]/', '', wp_generate_password( 40, false, false ) );
		if ( strlen( $token ) < 20 ) {
			return false;
		}
		$token_dir = $dir . $token . '/';
		if ( ! wp_mkdir_p( $token_dir ) ) {
			return false;
		}

		$copied = array();
		foreach ( $files as $f ) {
			$dest = $token_dir . wp_basename( $f['path'] );
			if ( ! @copy( $f['path'], $dest ) ) {
				foreach ( $copied as $c ) {
					if ( file_exists( $c ) ) {
						wp_delete_file( $c );
					}
				}
				$this->rrmdir( $token_dir );
				return false;
			}
			$copied[] = $dest;
		}

		$rec                    = $this->attachments->record( $attachment_id );
		$rec['backed_up']       = 1;
		$rec['backup_token']    = $token;
		$rec['meta_backup']     = wp_get_attachment_metadata( $attachment_id );
		$rec['mime_backup']     = get_post_field( 'post_mime_type', $attachment_id );
		$rec['attached_backup'] = get_post_meta( $attachment_id, '_wp_attached_file', true );
		update_post_meta( $attachment_id, ONYIO_Attachments::META_KEY, $rec );
		return true;
	}

	/**
	 * Move/copy an uploaded temp file to a destination, overwriting.
	 *
	 * @param string $tmp  Source temp path.
	 * @param string $dest Destination path.
	 * @return bool
	 */
	private function write_file( $tmp, $dest ) {
		if ( ! is_file( $tmp ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_file
			return false;
		}
		$dir = trailingslashit( dirname( $dest ) );
		if ( ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_dir
			return false;
		}
		// Stage a complete copy in the destination directory (inside the
		// uploads directory, same filesystem, unguessable name), verify its
		// size, and only then move it over the destination. The live file is
		// never the target of a copy, so a failed or partial write cannot
		// truncate or corrupt it — and no backup needs to exist for the
		// original to survive a failed write.
		$stage = $dir . 'onyio-' . wp_generate_password( 16, false, false ) . '.tmp';
		if ( ! @copy( $tmp, $stage ) ) {
			return false;
		}
		$src_size   = @filesize( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.filesize_filesize
		$stage_size = @filesize( $stage ); // phpcs:ignore WordPress.WP.AlternativeFunctions.filesize_filesize
		if ( false === $src_size || $src_size !== $stage_size ) {
			wp_delete_file( $stage );
			return false;
		}
		if ( ! $this->move_file( $stage, $dest ) ) {
			if ( file_exists( $stage ) ) {
				wp_delete_file( $stage );
			}
			return false;
		}
		return true;
	}

	/**
	 * Move a fully staged file over its destination. rename() replaces the
	 * destination atomically on POSIX hosts; WP_Filesystem (which deletes
	 * the destination first, then renames/copies) is only a fallback for
	 * hosts where rename() over an existing file fails (Windows).
	 *
	 * @param string $src  Staged source path.
	 * @param string $dest Destination path.
	 * @return bool
	 */
	private function move_file( $src, $dest ) {
		if ( @rename( $src, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			return true;
		}
		$fs = $this->filesystem();
		return $fs ? (bool) $fs->move( $src, $dest, true ) : false;
	}

	/**
	 * Get an initialized WP_Filesystem instance, using the 'direct' method —
	 * the same filesystem access this plugin already relies on elsewhere
	 * (copy(), file_exists()) to write optimized files in place.
	 *
	 * @return WP_Filesystem_Base|null Null if WP_Filesystem couldn't
	 *                                 initialize (e.g. a host that requires
	 *                                 FTP credentials for direct access).
	 */
	private function filesystem() {
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( ! WP_Filesystem() ) {
				return null;
			}
		}
		return $wp_filesystem;
	}

	/**
	 * Recursively remove a directory via WP_Filesystem. Falls back to
	 * deleting whatever files it can reach (leaving the empty directory
	 * itself in place) on the rare host where direct filesystem access
	 * isn't available — harmless leftover, not a functional problem, since
	 * the backup contents are already gone either way.
	 *
	 * @param string $dir Directory.
	 */
	private function rrmdir( $dir ) {
		$fs = $this->filesystem();
		if ( $fs && $fs->is_dir( $dir ) ) {
			$fs->delete( $dir, true );
			return;
		}
		foreach ( (array) glob( trailingslashit( $dir ) . '*' ) as $file ) {
			if ( is_dir( $file ) ) {
				$this->rrmdir( $file );
			} else {
				wp_delete_file( $file );
			}
		}
	}
}
