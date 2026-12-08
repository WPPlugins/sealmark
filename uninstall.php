<?php
/**
 * Runs when Sealmark is deleted from the Plugins screen.
 *
 * Always removed: settings, saved jobs, status notes, temporary values.
 * Kept unless the site owner ticked "Also delete the safe copies of the
 * originals": the safe copies and the notes that link each image to its copy,
 * so Sealmark can be installed again later to remove the watermarks.
 *
 * Images in the Media Library are never changed here.
 *
 * @package Sealmark
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! function_exists( 'sealmark_uninstall_site' ) ) {
	/**
	 * Clean one site.
	 */
	function sealmark_uninstall_site() {
		$settings = get_option( 'sealmark_settings', array() );
		$delete   = is_array( $settings ) && ! empty( $settings['delete_originals'] );

		delete_option( 'sealmark_settings' );
		delete_transient( 'sealmark_folder_blocked' );
		delete_post_meta_by_key( '_sealmark_status' );
		delete_post_meta_by_key( '_sealmark_skip' );

		if ( ! $delete ) {
			return;
		}

		// Sealmark keeps all its files in uploads/sealmark: the safe copies of
		// originals and nothing else. The whole folder is removed.
		$up   = wp_get_upload_dir();
		$path = untrailingslashit( wp_normalize_path( $up['basedir'] ) ) . '/sealmark';
		if ( '' !== $up['basedir'] ) {
			if ( is_dir( $path ) ) {
				$items = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ( $items as $item ) {
					if ( $item->isDir() && ! $item->isLink() ) {
						@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
					} else {
						wp_delete_file( $item->getPathname() );
					}
				}
				@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
		delete_option( 'sealmark_backup_folder' );
		delete_post_meta_by_key( '_sealmark' );
	}
}

if ( is_multisite() ) {
	$sealmark_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $sealmark_sites as $sealmark_site ) {
		switch_to_blog( $sealmark_site );
		sealmark_uninstall_site();
		restore_current_blog();
	}
} else {
	sealmark_uninstall_site();
}

// Saved bulk jobs belong to users, who are shared by all sites.
delete_metadata( 'user', 0, 'sealmark_job', '', true );
