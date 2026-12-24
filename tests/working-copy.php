<?php

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/src/TargetWorkingCopy.php';

use RAN\UpdaterSupport\V1\TargetWorkingCopy;

( static function (): void {
	if ( TargetWorkingCopy::is_working_copy( '' ) || TargetWorkingCopy::is_working_copy( "\0" ) ) {
		throw new RuntimeException( 'An empty or NUL-byte working-copy target must be refused.' );
	}
	$ran_root = sys_get_temp_dir() . '/ran-working-copy-' . bin2hex( random_bytes( 8 ) );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
	mkdir( $ran_root );
	try {
		$ran_target = $ran_root . '/target';
		if ( TargetWorkingCopy::is_working_copy( $ran_target ) ) {
			throw new RuntimeException( 'Missing target detected as a working copy.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
		mkdir( $ran_target );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated CLI filesystem fixture requires native operations.
		file_put_contents( $ran_target . '/composer.json', '{}' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
		mkdir( $ran_root . '/.git' );
		if ( TargetWorkingCopy::is_working_copy( $ran_target ) ) {
			throw new RuntimeException( 'Parent marker or composer manifest detected.' );
		}
		// Guard NUL bytes and stream-wrapper URIs even when a real .git marker exists at the underlying path.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Fail if any wrapper path reaches native stat functions.
		set_error_handler(
			static function ( int $severity, string $message ): never {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Isolated CLI contract failure only.
				throw new RuntimeException( 'Unexpected warning for guarded working-copy path: ' . $message );
			},
			E_WARNING
		);
		try {
			foreach (
				array(
					$ran_root . "\0",
					'file://' . $ran_root,
					'FILE://' . $ran_root,
					'phar://' . $ran_root,
					'data:,sample',
					'DATA:,sample',
					'12fixture://sample',
				) as $ran_unsafe_target
			) {
				if ( TargetWorkingCopy::is_working_copy( $ran_unsafe_target ) ) {
					throw new RuntimeException( 'NUL-byte or stream-wrapper working-copy target was not refused.' );
				}
			}
		} finally {
			restore_error_handler();
		}
		foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $ran_marker ) {
			$ran_marker_path = $ran_target . '/' . $ran_marker;
			foreach ( array( 'directory', 'file', 'symlink', 'dangling' ) as $ran_marker_type ) {
				if ( 'directory' === $ran_marker_type ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
					mkdir( $ran_marker_path );
				} elseif ( 'file' === $ran_marker_type ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated CLI filesystem fixture requires native operations.
					file_put_contents( $ran_marker_path, 'marker' );
				} else {
					symlink( 'dangling' === $ran_marker_type ? $ran_root . '/missing' : $ran_root, $ran_marker_path );
				}
				if ( ! TargetWorkingCopy::is_working_copy( $ran_target ) || ! TargetWorkingCopy::is_working_copy( $ran_target . '/' ) ) {
					throw new RuntimeException( 'Marker not detected.' );
				}
				if ( 'directory' === $ran_marker_type ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated CLI filesystem fixture requires native operations.
					rmdir( $ran_marker_path );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated CLI filesystem fixture requires native operations.
					unlink( $ran_marker_path );
				}
				if ( TargetWorkingCopy::is_working_copy( $ran_target ) || TargetWorkingCopy::is_working_copy( $ran_target . '/' ) ) {
					throw new RuntimeException( 'Removed marker still detected from stale stat cache.' );
				}
			}
		}

		// Symlinked targets, resolved ancestors, extra roots, and combined target_refusal() checks.
		$ran_clean_root = sys_get_temp_dir() . '/ran-working-copy-clean-' . bin2hex( random_bytes( 8 ) );
		$ran_repo_root  = sys_get_temp_dir() . '/ran-working-copy-repo-' . bin2hex( random_bytes( 8 ) );
		$ran_abs_root   = sys_get_temp_dir() . '/ran-working-copy-abs-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
		mkdir( $ran_clean_root . '/plugins/clean-plugin', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
		mkdir( $ran_repo_root . '/.git', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
		mkdir( $ran_repo_root . '/packages/sub-plugin', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
		mkdir( $ran_abs_root . '/.svn', 0700, true );
		try {
			$ran_clean_plugin  = $ran_clean_root . '/plugins/clean-plugin';
			$ran_link_clean    = $ran_clean_root . '/plugins/link-to-clean';
			$ran_link_repo     = $ran_clean_root . '/plugins/link-to-repo-pkg';
			$ran_link_dangling = $ran_clean_root . '/plugins/link-dangling';
			$ran_link_parent   = $ran_clean_root . '/linked-packages';
			symlink( $ran_clean_plugin, $ran_link_clean );
			symlink( $ran_repo_root . '/packages/sub-plugin', $ran_link_repo );
			symlink( $ran_clean_root . '/does-not-exist', $ran_link_dangling );
			symlink( $ran_repo_root . '/packages', $ran_link_parent );

			// 1. Clean target under clean parents is admitted.
			if ( TargetWorkingCopy::is_symlinked_target( $ran_clean_plugin ) || TargetWorkingCopy::has_ancestor_working_copy( $ran_clean_plugin ) || null !== TargetWorkingCopy::target_refusal( $ran_clean_plugin ) ) {
				throw new RuntimeException( 'Clean target was refused.' );
			}

			// 2. Symlinked target (with or without trailing slash or "/.", live or dangling) is always refused even when allow_parent_vcs_checkout is true.
			foreach ( array( $ran_link_clean, $ran_link_clean . '/', $ran_link_clean . '/.', $ran_link_clean . '/./', $ran_link_repo, $ran_link_repo . '/', $ran_link_dangling, $ran_link_dangling . '/', $ran_link_dangling . '/.' ) as $ran_symlink_case ) {
				if ( ! TargetWorkingCopy::is_symlinked_target( $ran_symlink_case ) ) {
					throw new RuntimeException( 'Symlinked target was not detected.' );
				}
				if ( 'target_symlink' !== TargetWorkingCopy::target_refusal( $ran_symlink_case, false ) || 'target_symlink' !== TargetWorkingCopy::target_refusal( $ran_symlink_case, true ) ) {
					throw new RuntimeException( 'Symlinked target was not refused as target_symlink.' );
				}
			}

			// 3. Resolved target ancestor inside a VCS repo is detected even when logical parent is clean.
			if ( ! TargetWorkingCopy::has_ancestor_working_copy( $ran_link_repo ) ) {
				throw new RuntimeException( 'Resolved ancestor working copy of symlinked target was not detected.' );
			}

			// 4. Multi-level nonexistent child under a symlinked parent inside a VCS repo is detected as parent_vcs_checkout.
			$ran_nested_nonexistent = $ran_link_parent . '/new-dir/fresh-plugin';
			if ( ! TargetWorkingCopy::has_ancestor_working_copy( $ran_nested_nonexistent ) ) {
				throw new RuntimeException( 'Resolved symlinked ancestor was not detected for nonexistent target.' );
			}
			if ( 'parent_vcs_checkout' !== TargetWorkingCopy::target_refusal( $ran_nested_nonexistent, false ) ) {
				throw new RuntimeException( 'Parent VCS checkout was not refused by default.' );
			}
			if ( null !== TargetWorkingCopy::target_refusal( $ran_nested_nonexistent, true ) ) {
				throw new RuntimeException( 'Parent VCS checkout was not allowed when allow_parent_vcs_checkout is true.' );
			}

			// 4b. Out-of-process repointing of a cached symlinked ancestor (direct and chained L1 -> L2) is detected without an external clearstatcache().
			$ran_repoint_link = static function ( string $target, string $link ): void {
				$descriptors = array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				);
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Repoint symlink in a child process so PHP's in-process realpath cache is not flushed by unlink().
				$process = proc_open( array( 'ln', '-sfn', $target, $link ), $descriptors, $pipes );
				if ( ! is_resource( $process ) ) {
					throw new RuntimeException( 'Failed to invoke ln -sfn for repoint fixture.' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdin pipe.
				fclose( $pipes[0] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stdout pipe.
				fclose( $pipes[1] );
				$stderr = stream_get_contents( $pipes[2] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child stderr pipe.
				fclose( $pipes[2] );
				if ( 0 !== proc_close( $process ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Isolated CLI fixture failure only.
					throw new RuntimeException( 'ln -sfn failed: ' . ( is_string( $stderr ) ? $stderr : '' ) );
				}
			};
			if ( '/' === DIRECTORY_SEPARATOR ) {
				$ran_link_repoint     = $ran_clean_root . '/repoint-parent';
				$ran_link_chain_inner = $ran_clean_root . '/chain-inner';
				$ran_link_chain_outer = $ran_clean_root . '/chain-outer';
				symlink( $ran_clean_root . '/plugins', $ran_link_repoint );
				symlink( $ran_clean_root . '/plugins', $ran_link_chain_inner );
				symlink( $ran_link_chain_inner, $ran_link_chain_outer );

				// Direct repointed symlinked ancestor (tested via has_ancestor_working_copy directly and target_refusal).
				if ( TargetWorkingCopy::has_ancestor_working_copy( $ran_link_repoint . '/clean-plugin' ) ) {
					throw new RuntimeException( 'Clean repointable ancestor was unexpectedly refused.' );
				}
				$ran_repoint_link( $ran_repo_root . '/packages', $ran_link_repoint );
				if ( ! TargetWorkingCopy::has_ancestor_working_copy( $ran_link_repoint . '/sub-plugin' ) || 'parent_vcs_checkout' !== TargetWorkingCopy::target_refusal( $ran_link_repoint . '/sub-plugin', false ) ) {
					throw new RuntimeException( 'Repointed symlinked ancestor was missed due to stale realpath cache.' );
				}

				// Chained indirect symlinked ancestor (chain-outer -> chain-inner, repointing only chain-inner out-of-process).
				if ( TargetWorkingCopy::has_ancestor_working_copy( $ran_link_chain_outer . '/clean-plugin' ) ) {
					throw new RuntimeException( 'Clean chained symlinked ancestor was unexpectedly refused.' );
				}
				$ran_repoint_link( $ran_repo_root . '/packages', $ran_link_chain_inner );
				if ( ! TargetWorkingCopy::has_ancestor_working_copy( $ran_link_chain_outer . '/sub-plugin' ) || 'parent_vcs_checkout' !== TargetWorkingCopy::target_refusal( $ran_link_chain_outer . '/sub-plugin', false ) ) {
					throw new RuntimeException( 'Indirectly repointed chained symlinked ancestor was missed due to stale realpath cache.' );
				}
			}

			// 5. Direct working copy is ALWAYS refused as target_working_copy even when allow_parent_vcs_checkout is true.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated CLI filesystem fixture requires native operations.
			mkdir( $ran_clean_plugin . '/.git', 0700 );
			if ( TargetWorkingCopy::has_ancestor_working_copy( $ran_clean_plugin ) ) {
				throw new RuntimeException( 'Direct marker was misreported as an ancestor working copy.' );
			}
			if ( 'target_working_copy' !== TargetWorkingCopy::target_refusal( $ran_clean_plugin, false ) || 'target_working_copy' !== TargetWorkingCopy::target_refusal( $ran_clean_plugin, true ) ) {
				throw new RuntimeException( 'Direct working copy was not refused as target_working_copy.' );
			}
			// Extra root aliasing or sitting below the target itself must not misclassify a direct marker as an ancestor checkout.
			if ( TargetWorkingCopy::has_ancestor_working_copy( $ran_clean_plugin, array( $ran_clean_plugin, $ran_link_clean, $ran_clean_plugin . '/subdir' ) ) ) {
				throw new RuntimeException( 'Extra root matching or walking through target itself was treated as an ancestor.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated CLI filesystem fixture requires native operations.
			rmdir( $ran_clean_plugin . '/.git' );

			// 6. Extra ancestor root (such as Bedrock ABSPATH outside WP_CONTENT_DIR) is walked when provided.
			if ( ! TargetWorkingCopy::has_ancestor_working_copy( $ran_clean_plugin, array( $ran_abs_root ) ) ) {
				throw new RuntimeException( 'Extra ancestor root VCS checkout was not detected.' );
			}
			if ( 'parent_vcs_checkout' !== TargetWorkingCopy::target_refusal( $ran_clean_plugin, false, array( $ran_abs_root ) ) ) {
				throw new RuntimeException( 'Extra ancestor root was not refused as parent_vcs_checkout.' );
			}
			if ( null !== TargetWorkingCopy::target_refusal( $ran_clean_plugin, true, array( $ran_abs_root ) ) ) {
				throw new RuntimeException( 'Extra ancestor root was not allowed when allow_parent_vcs_checkout is true.' );
			}

			// 7. Unsafe paths and stream wrappers return false/null across all new helpers without triggering warnings.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Fail if any wrapper path reaches native stat functions.
			set_error_handler(
				static function ( int $severity, string $message ): never {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Isolated CLI contract failure only.
					throw new RuntimeException( 'Unexpected warning for guarded path: ' . $message );
				},
				E_WARNING
			);
			try {
				foreach ( array( '', $ran_clean_root . "\0", 'file://' . $ran_link_clean, 'phar://' . $ran_repo_root, 'data:,sample' ) as $ran_bad ) {
					if ( TargetWorkingCopy::is_symlinked_target( $ran_bad ) || TargetWorkingCopy::has_ancestor_working_copy( $ran_bad ) || null !== TargetWorkingCopy::target_refusal( $ran_bad ) ) {
						throw new RuntimeException( 'Unsafe target path was not ignored.' );
					}
				}
			} finally {
				restore_error_handler();
			}
		} finally {
			foreach (
				array(
					$ran_clean_root . '/plugins/link-to-clean',
					$ran_clean_root . '/plugins/link-to-repo-pkg',
					$ran_clean_root . '/plugins/link-dangling',
					$ran_clean_root . '/linked-packages',
					$ran_clean_root . '/repoint-parent',
					$ran_clean_root . '/chain-outer',
					$ran_clean_root . '/chain-inner',
				) as $ran_link
			) {
				if ( is_link( $ran_link ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated CLI filesystem fixture teardown.
					unlink( $ran_link );
				}
			}
			foreach (
				array(
					$ran_clean_root . '/plugins/clean-plugin/.git',
					$ran_clean_root . '/plugins/clean-plugin',
					$ran_clean_root . '/plugins',
					$ran_clean_root,
					$ran_repo_root . '/.git',
					$ran_repo_root . '/packages/sub-plugin',
					$ran_repo_root . '/packages',
					$ran_repo_root,
					$ran_abs_root . '/.svn',
					$ran_abs_root,
				) as $ran_dir
			) {
				if ( is_dir( $ran_dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated CLI filesystem fixture teardown.
					rmdir( $ran_dir );
				}
			}
		}
	} finally {
		foreach ( array( '.git', '.svn', '.hg', '.bzr', 'composer.json' ) as $ran_name ) {
			$ran_fixture_path = $ran_target . '/' . $ran_name;
			if ( is_link( $ran_fixture_path ) || is_file( $ran_fixture_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated CLI filesystem fixture requires native operations.
				unlink( $ran_fixture_path );
			} elseif ( is_dir( $ran_fixture_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated CLI filesystem fixture requires native operations.
				rmdir( $ran_fixture_path );
			}
		}
		if ( is_dir( $ran_target ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated CLI filesystem fixture requires native operations.
			rmdir( $ran_target );
		}
		if ( is_dir( $ran_root . '/.git' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated CLI filesystem fixture requires native operations.
			rmdir( $ran_root . '/.git' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated CLI filesystem fixture requires native operations.
		rmdir( $ran_root );
	}
} )();
