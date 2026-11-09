<?php
/** Isolate WPForms' native Modern uploader for one authorized cloud test. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SiteAssure_WPForms_Test_Uploads {
	const CLEANUP_HOOK = 'siteassure_wpforms_test_upload_cleanup';

	/** These are the provider's native, non-submitting upload actions. */
	public static function is_upload_action( $action ) {
		return in_array( $action, array( 'wpforms_upload_chunk_init', 'wpforms_upload_chunk', 'wpforms_file_chunks_uploaded' ), true );
	}

	/** The runner has already matched the bytes to its bundled fixture. */
	public static function matches_fixture( $action, $input, $name, $files ) {
		$fixture = '/^siteassure-test\.(?:pdf|png|jpg|txt|csv|doc)$/D';
		if ( 'wpforms_upload_chunk' !== $action ) {
			return empty( $files ) && is_string( $name ) && 1 === preg_match( $fixture, $name );
		}
		$file = $files[ $input ] ?? array();
		$filename = $file['name'] ?? '';
		return 1 === count( $files ) && is_string( $filename ) && ( 'blob' === $filename || preg_match( $fixture, $filename ) )
			&& is_int( $file['size'] ?? null ) && $file['size'] > 0 && $file['size'] <= 4096
			&& UPLOAD_ERR_OK === ( $file['error'] ?? null );
	}

	private static function path( $run_id ) {
		$base = realpath( get_temp_dir() );
		if ( ! $base || ! is_string( $run_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,150}$/D', $run_id ) ) {
			return '';
		}
		return $base . DIRECTORY_SEPARATOR . 'siteassure-wpforms-' . hash( 'sha256', $run_id );
	}

	/** Route provider storage into an isolated directory for this request. */
	public static function isolate( $run_id, $allow_create ) {
		$path = self::path( $run_id );
		if ( ! $path || is_link( $path ) || ( ! is_dir( $path ) && ( ! $allow_create || ! wp_mkdir_p( $path ) ) ) || realpath( $path ) !== $path || ! wp_is_writable( $path ) ) {
			return '';
		}
		$args = array( $run_id );
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK, $args ) && ! wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::CLEANUP_HOOK, $args ) && ! wp_next_scheduled( self::CLEANUP_HOOK, $args ) ) {
			self::cleanup( $run_id );
			return '';
		}
		add_filter( 'wpforms_upload_root', static function () use ( $path ) { return $path; }, PHP_INT_MAX );
		return $path;
	}

	/** Record only fields WPForms processed and for which it stored a sample. */
	public static function receipt( $path, $expected, $fields ) {
		$processed = array();
		foreach ( $expected as $id ) {
			$field = $fields[ $id ] ?? array();
			if ( 'file-upload' === ( $field['type'] ?? '' ) && ! empty( $field['value'] ) && ! in_array( $field['value'], array( '[]', '{}' ), true ) ) {
				$processed[] = array( 'field' => 'wpforms[fields][' . $id . ']', 'upload_mode' => 'modern', 'upload_error' => UPLOAD_ERR_OK );
			}
		}
		if ( ! $processed || ! is_dir( $path ) || realpath( $path ) !== $path ) {
			return array();
		}
		$files = 0;
		try {
			$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $entries as $entry ) {
				if ( ! $entry->isLink() && $entry->isFile() && $entry->getSize() > 0 && $entry->getSize() <= 4096 && preg_match( '/\.(?:pdf|png|jpe?g|txt|csv|doc)$/iD', $entry->getFilename() ) ) {
					++$files;
				}
			}
		} catch ( RuntimeException $exception ) {
			return array();
		}
		return $files >= count( $processed ) ? $processed : array();
	}

	/** Remove only this test's storage, including partial uploads after a stop. */
	public static function cleanup( $run_id ) {
		$path = self::path( $run_id );
		if ( ! $path || is_link( $path ) ) {
			return false;
		}
		if ( ! file_exists( $path ) ) {
			return true;
		}
		if ( ! is_dir( $path ) || realpath( $path ) !== $path ) {
			return false;
		}
		try {
			$entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $entries as $entry ) {
				if ( $entry->isLink() ) {
					return false;
				}
				if ( $entry->isDir() ) {
					rmdir( $entry->getPathname() );
				} else {
					wp_delete_file_from_directory( $entry->getPathname(), $path );
				}
			}
			return rmdir( $path );
		} catch ( RuntimeException $exception ) {
			return false;
		}
	}
}
