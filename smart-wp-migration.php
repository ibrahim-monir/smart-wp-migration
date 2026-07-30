<?php
/**
 * Plugin Name: Smart WP Migration
 * Description: Backup, Export and Import your full site (database + files) as .wpress packages.
 * Version: 2.2.0
 * Author: Custom
 * License: GPL v2 or later
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'No direct access' );
}

define( 'SFB_VERSION', '2.2.0' );
define( 'SFB_BACKUP_DIR', WP_CONTENT_DIR . '/sfb-backups' );
define( 'SFB_URL_SLUG', 'smart-wp-migration' );

register_activation_hook( __FILE__, 'sfb_activate' );
function sfb_activate() {
	sfb_prepare_backup_dir();
}

register_deactivation_hook( __FILE__, 'sfb_deactivate' );
function sfb_deactivate() {
	wp_clear_scheduled_hook( 'sfb_scheduled_backup' );
}

function sfb_prepare_backup_dir() {
	if ( ! is_dir( SFB_BACKUP_DIR ) ) {
		wp_mkdir_p( SFB_BACKUP_DIR );
	}

	$htaccess = SFB_BACKUP_DIR . '/.htaccess';
	if ( ! file_exists( $htaccess ) ) {
		file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
	}

	$webconfig = SFB_BACKUP_DIR . '/web.config';
	if ( ! file_exists( $webconfig ) ) {
		file_put_contents(
			$webconfig,
			"<configuration>\n<system.webServer>\n<authorization>\n<deny users=\"*\" />\n</authorization>\n</system.webServer>\n</configuration>\n"
		);
	}

	$index = SFB_BACKUP_DIR . '/index.php';
	if ( ! file_exists( $index ) ) {
		file_put_contents( $index, "<?php\n// Silence is golden.\n" );
	}
}

add_action( 'admin_menu', 'sfb_admin_menu' );
function sfb_admin_menu() {
	add_menu_page(
		'Smart WP Migration',
		'Smart WP Migration',
		'manage_options',
		SFB_URL_SLUG,
		'sfb_render_admin_page',
		'dashicons-database-export',
		80
	);
}

add_action( 'admin_enqueue_scripts', 'sfb_enqueue_assets' );
add_action( 'admin_init', 'sfb_increase_upload_limits' );
add_filter( 'upload_size_limit', 'sfb_upload_size_limit', 20 );

function sfb_enqueue_assets( $hook ) {
	if ( 'toplevel_page_' . SFB_URL_SLUG !== $hook ) {
		return;
	}

	wp_enqueue_style( 'dashicons' );
	wp_enqueue_style( 'sfb-admin', plugins_url( 'assets/admin.css', __FILE__ ), array(), SFB_VERSION );
}

add_action( 'admin_post_sfb_create_backup', 'sfb_handle_create_backup' );
add_action( 'admin_post_sfb_download_backup', 'sfb_handle_download_backup' );
add_action( 'admin_post_sfb_delete_backup', 'sfb_handle_delete_backup' );
add_action( 'admin_post_sfb_export', 'sfb_handle_export' );
add_action( 'wp_ajax_sfb_upload_backup', 'sfb_ajax_upload_backup' );
add_action( 'admin_post_sfb_restore_backup', 'sfb_handle_restore_backup' );
add_action( 'wp_ajax_sfb_progress', 'sfb_ajax_progress' );
add_action( 'admin_post_sfb_save_schedule', 'sfb_handle_save_schedule' );
add_action( 'sfb_scheduled_backup', 'sfb_run_scheduled_backup' );
add_filter( 'cron_schedules', 'sfb_cron_schedules' );

/* ------------------------------------------------------------------ */
/* Scheduled (automatic) backups via WP-Cron                           */
/* ------------------------------------------------------------------ */

function sfb_cron_schedules( $schedules ) {
	if ( ! isset( $schedules['sfb_weekly'] ) ) {
		$schedules['sfb_weekly'] = array(
			'interval' => WEEK_IN_SECONDS,
			'display'  => 'Weekly',
		);
	}

	return $schedules;
}

/**
 * @return array{frequency: string, retain: int}
 */
function sfb_get_schedule_settings() {
	return array(
		'frequency' => get_option( 'sfb_schedule_frequency', 'off' ),
		'retain'    => max( 1, (int) get_option( 'sfb_schedule_retain', 5 ) ),
	);
}

/**
 * @return array<string, string>
 */
function sfb_schedule_frequency_choices() {
	return array(
		'off'        => 'Off',
		'twicedaily' => 'Twice daily',
		'daily'      => 'Daily',
		'sfb_weekly' => 'Weekly',
	);
}

function sfb_handle_save_schedule() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to do this.' );
	}
	check_admin_referer( 'sfb_save_schedule' );

	$frequency = isset( $_POST['frequency'] ) ? sanitize_key( wp_unslash( $_POST['frequency'] ) ) : 'off';
	if ( ! array_key_exists( $frequency, sfb_schedule_frequency_choices() ) ) {
		$frequency = 'off';
	}

	$retain = isset( $_POST['retain'] ) ? max( 1, (int) $_POST['retain'] ) : 5;

	update_option( 'sfb_schedule_frequency', $frequency );
	update_option( 'sfb_schedule_retain', $retain );

	wp_clear_scheduled_hook( 'sfb_scheduled_backup' );
	if ( 'off' !== $frequency ) {
		wp_schedule_event( time(), $frequency, 'sfb_scheduled_backup' );
	}

	wp_safe_redirect(
		add_query_arg(
			array( 'sfb_notice' => 'Schedule saved.' ),
			admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=backup' )
		)
	);
	exit;
}

/**
 * Runs on the WP-Cron schedule: create a full backup and prune old
 * automatic ones beyond the configured retention count. Manually created
 * backups (no "auto-" prefix) are never touched by pruning.
 */
function sfb_run_scheduled_backup() {
	sfb_prepare_backup_dir();
	sfb_raise_limits();

	$settings = sfb_get_schedule_settings();

	try {
		$archive_path = sfb_build_package( array_keys( sfb_available_components() ), SFB_BACKUP_DIR, 'auto-' );
		sfb_prune_auto_backups( $settings['retain'] );

		update_option( 'sfb_last_scheduled_backup', array(
			'time'    => time(),
			'success' => true,
			'message' => basename( $archive_path ),
		) );
	} catch ( Exception $e ) {
		update_option( 'sfb_last_scheduled_backup', array(
			'time'    => time(),
			'success' => false,
			'message' => $e->getMessage(),
		) );
		error_log( 'Smart WP Migration scheduled backup failed: ' . $e->getMessage() );
	}
}

/**
 * Delete the oldest "auto-*.wpress" backups beyond $keep, leaving manually
 * created backups untouched.
 *
 * @param int $keep
 * @return void
 */
function sfb_prune_auto_backups( $keep ) {
	$autos = glob( SFB_BACKUP_DIR . '/auto-*.wpress' );
	if ( ! $autos || count( $autos ) <= $keep ) {
		return;
	}

	usort( $autos, function ( $a, $b ) {
		return filemtime( $b ) <=> filemtime( $a );
	} );

	foreach ( array_slice( $autos, $keep ) as $old ) {
		@unlink( $old );
	}
}

/* ------------------------------------------------------------------ */
/* Progress reporting: written by the long-running request, read by a  */
/* short polling AJAX request running alongside it in the browser.     */
/* ------------------------------------------------------------------ */

define( 'SFB_PROGRESS_KEY', 'sfb_progress' );

function sfb_progress_reset() {
	delete_transient( SFB_PROGRESS_KEY );
}

/**
 * @param int         $percent 0-100
 * @param string      $message
 * @param bool        $done
 * @param string|null $error
 * @return void
 */
function sfb_progress_set( $percent, $message, $done = false, $error = null ) {
	static $last_percent = -1;

	$percent = max( 0, min( 100, (int) $percent ) );

	// Skip redundant writes, but always write on done/error.
	if ( ! $done && ! $error && $percent === $last_percent ) {
		return;
	}
	$last_percent = $percent;

	set_transient(
		SFB_PROGRESS_KEY,
		array(
			'percent' => $percent,
			'message' => $message,
			'done'    => (bool) $done,
			'error'   => $error,
		),
		300
	);
}

function sfb_ajax_progress() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error();
	}

	$progress = get_transient( SFB_PROGRESS_KEY );
	if ( ! $progress ) {
		$progress = array(
			'percent' => 0,
			'message' => 'Starting…',
			'done'    => false,
			'error'   => null,
		);
	}

	wp_send_json_success( $progress );
}

/**
 * Progress bar + restore-selection modal markup, and the JS driving both.
 * Shared by the Backup and Import tabs.
 *
 * @return void
 */
function sfb_render_progress_assets() {
	?>
	<div id="sfb-progress-overlay">
		<div class="sfb-progress-head">
			<span id="sfb-progress-message"></span>
			<span id="sfb-progress-percent"></span>
		</div>
		<div class="sfb-progress-track">
			<div id="sfb-progress-bar"></div>
		</div>
	</div>

	<div id="sfb-restore-modal">
		<div class="sfb-modal-box">
			<div class="sfb-modal-icon"><span class="dashicons dashicons-warning"></span></div>
			<p id="sfb-restore-modal-message"></p>
			<p>This will overwrite your current database and/or files, according to what you select below. This cannot be undone.</p>
			<div id="sfb-restore-modal-components" class="sfb-modal-components"></div>
			<div class="sfb-modal-actions">
				<button type="button" id="sfb-restore-modal-no" class="sfb-btn sfb-btn-outline">Cancel</button>
				<button type="button" id="sfb-restore-modal-yes" class="sfb-btn sfb-btn-primary">Restore selected</button>
			</div>
		</div>
	</div>

	<script>
	var SFB_COMPONENT_LABELS = <?php echo wp_json_encode( array_combine( array_keys( sfb_available_components() ), array_map( 'sfb_component_short_label', array_keys( sfb_available_components() ) ) ) ); ?>;

	( function () {
		function showOverlay() {
			document.getElementById( 'sfb-progress-overlay' ).style.display = 'block';
		}
		function hideOverlay() {
			document.getElementById( 'sfb-progress-overlay' ).style.display = 'none';
		}
		function update( percent, message ) {
			var bar = document.getElementById( 'sfb-progress-bar' );
			bar.style.width = percent + '%';
			bar.classList.toggle( 'is-complete', percent >= 100 );
			document.getElementById( 'sfb-progress-percent' ).textContent = percent + '%';
			document.getElementById( 'sfb-progress-message' ).textContent = message || '';
		}
		function poll() {
			return setInterval( function () {
				fetch( ajaxurl + '?action=sfb_progress', { credentials: 'same-origin' } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( json ) {
						if ( json && json.success ) {
							update( json.data.percent, json.data.message );
						}
					} )
					.catch( function () {} );
			}, 700 );
		}
		function runWithProgress( e, url, method, formEl ) {
			if ( e ) {
				e.preventDefault();
			}
			showOverlay();
			update( 0, 'Starting…' );

			var timer = poll();
			var opts  = { method: method, credentials: 'same-origin' };
			if ( formEl ) {
				opts.body = new FormData( formEl );
			}

			fetch( url, opts ).then( function ( response ) {
				clearInterval( timer );
				update( 100, 'Done' );
				window.location.href = response.url;
			} ).catch( function () {
				clearInterval( timer );
				update( 0, 'Something went wrong — reload the page to check the result.' );
			} );
		}

		/**
		 * opts: {
		 *   message: string,
		 *   components: string[],       // component keys present in this archive
		 *   restoreBaseUrl: string,     // action=sfb_restore_backup&file=...&_wpnonce=...
		 *   cancelLabel: string,
		 *   onCancel: function|null     // if omitted, Cancel just closes the modal
		 * }
		 */
		function openRestoreModal( opts ) {
			var modal = document.getElementById( 'sfb-restore-modal' );
			document.getElementById( 'sfb-restore-modal-message' ).textContent = opts.message;

			var wrap = document.getElementById( 'sfb-restore-modal-components' );
			wrap.innerHTML = '';
			( opts.components || [] ).forEach( function ( key ) {
				var label = document.createElement( 'label' );
				var checkbox = document.createElement( 'input' );
				checkbox.type = 'checkbox';
				checkbox.value = key;
				checkbox.checked = true;
				label.appendChild( checkbox );
				label.appendChild( document.createTextNode( SFB_COMPONENT_LABELS[ key ] || key ) );
				wrap.appendChild( label );
			} );
			if ( ! ( opts.components || [] ).length ) {
				wrap.textContent = 'Nothing recognizable was found in this package.';
			}

			document.getElementById( 'sfb-restore-modal-no' ).textContent = opts.cancelLabel || 'Cancel';
			modal.style.display = 'flex';

			document.getElementById( 'sfb-restore-modal-yes' ).onclick = function ( e ) {
				var checked = Array.prototype.slice.call( wrap.querySelectorAll( 'input:checked' ) ).map( function ( c ) { return c.value; } );
				if ( ! checked.length ) {
					alert( 'Select at least one component to restore.' );
					return;
				}
				modal.style.display = 'none';
				var url = opts.restoreBaseUrl + '&' + checked.map( function ( k ) { return 'components%5B%5D=' + encodeURIComponent( k ); } ).join( '&' );
				runWithProgress( e, url, 'GET', null );
			};
			document.getElementById( 'sfb-restore-modal-no' ).onclick = function () {
				modal.style.display = 'none';
				if ( opts.onCancel ) {
					opts.onCancel();
				}
			};
		}

		document.addEventListener( 'DOMContentLoaded', function () {
			var backupForm = document.getElementById( 'sfb-backup-form' );
			if ( backupForm ) {
				backupForm.addEventListener( 'submit', function ( e ) {
					runWithProgress( e, backupForm.getAttribute( 'action' ), 'POST', backupForm );
				} );
			}

			var dropzone = document.getElementById( 'sfb-dropzone' );
			if ( dropzone ) {
				var fileInput = dropzone.querySelector( 'input[type="file"]' );
				var filenameLabel = document.getElementById( 'sfb-dropzone-filename' );
				var defaultHint = filenameLabel ? filenameLabel.textContent : '';

				function showPickedFile( file ) {
					if ( ! filenameLabel ) {
						return;
					}
					filenameLabel.textContent = file ? ( 'Selected: ' + file.name + ' (' + Math.round( file.size / 1024 ) + ' KB)' ) : defaultHint;
				}

				fileInput.addEventListener( 'change', function () {
					showPickedFile( fileInput.files[0] || null );
				} );

				[ 'dragenter', 'dragover' ].forEach( function ( evtName ) {
					dropzone.addEventListener( evtName, function ( e ) {
						e.preventDefault();
						e.stopPropagation();
						dropzone.classList.add( 'is-dragover' );
					} );
				} );

				[ 'dragleave', 'dragend' ].forEach( function ( evtName ) {
					dropzone.addEventListener( evtName, function ( e ) {
						e.preventDefault();
						e.stopPropagation();
						dropzone.classList.remove( 'is-dragover' );
					} );
				} );

				dropzone.addEventListener( 'drop', function ( e ) {
					e.preventDefault();
					e.stopPropagation();
					dropzone.classList.remove( 'is-dragover' );

					var dropped = e.dataTransfer && e.dataTransfer.files ? e.dataTransfer.files : null;
					if ( ! dropped || ! dropped.length ) {
						return;
					}

					var file = dropped[0];
					if ( ! /\.wpress$/i.test( file.name ) ) {
						alert( 'Only .wpress packages are supported.' );
						return;
					}

					fileInput.files = dropped;
					showPickedFile( file );
				} );
			}

			var importForm = document.getElementById( 'sfb-import-form' );
			if ( importForm ) {
				importForm.addEventListener( 'submit', function ( e ) {
					e.preventDefault();
					showOverlay();
					update( 0, 'Uploading…' );

					fetch( importForm.getAttribute( 'action' ), {
						method: 'POST',
						credentials: 'same-origin',
						body: new FormData( importForm ),
					} )
						.then( function ( r ) { return r.json(); } )
						.then( function ( json ) {
							if ( ! json || ! json.success ) {
								hideOverlay();
								alert( ( json && json.data && json.data.message ) || 'Upload failed.' );
								return;
							}
							// Keep the green "complete" bar visible behind the modal —
							// it only goes away once the user picks Cancel/Restore below.
							update( 100, 'Upload complete!' );
							openRestoreModal( {
								message: 'Uploaded as ' + json.data.filename + '.',
								components: json.data.components,
								restoreBaseUrl: json.data.restore_url,
								cancelLabel: 'No, just save it',
								onCancel: function () {
									hideOverlay();
									window.location.href = json.data.backup_tab_url;
								},
							} );
						} )
						.catch( function () {
							hideOverlay();
							alert( 'Upload failed.' );
						} );
				} );
			}

			document.querySelectorAll( '.sfb-restore-link' ).forEach( function ( link ) {
				link.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					var components = [];
					try {
						components = JSON.parse( link.getAttribute( 'data-components' ) || '[]' );
					} catch ( err ) {}

					openRestoreModal( {
						message: 'Restore ' + link.getAttribute( 'data-filename' ) + '?',
						components: components,
						restoreBaseUrl: link.href,
						cancelLabel: 'Cancel',
						onCancel: null,
					} );
				} );
			} );
		} );
	} )();
	</script>
	<?php
}

/**
 * Which top-level parts of the site a package can include.
 *
 * @return array<string, string>
 */
function sfb_available_components() {
	return array(
		'database' => 'Database',
		'plugins'  => 'Plugins (wp-content/plugins)',
		'themes'   => 'Themes (wp-content/themes)',
		'uploads'  => 'Media (wp-content/uploads)',
		'other'    => 'Other wp-content files',
		'core'     => 'WordPress core files',
	);
}

/**
 * @param string $key A key from sfb_available_components().
 * @return string Dashicon class.
 */
function sfb_component_icon( $key ) {
	$icons = array(
		'database' => 'dashicons-database',
		'plugins'  => 'dashicons-admin-plugins',
		'themes'   => 'dashicons-admin-appearance',
		'uploads'  => 'dashicons-admin-media',
		'other'    => 'dashicons-category',
		'core'     => 'dashicons-wordpress',
	);

	return isset( $icons[ $key ] ) ? $icons[ $key ] : 'dashicons-media-default';
}

/**
 * @param string $key A key from sfb_available_components().
 * @return string Short label for compact pill display.
 */
function sfb_component_short_label( $key ) {
	$labels = array(
		'database' => 'Database',
		'plugins'  => 'Plugins',
		'themes'   => 'Themes',
		'uploads'  => 'Uploads',
		'other'    => 'Other',
		'core'     => 'Core',
	);

	return isset( $labels[ $key ] ) ? $labels[ $key ] : ucfirst( $key );
}

/* ------------------------------------------------------------------ */
/* Admin page + tabs                                                   */
/* ------------------------------------------------------------------ */

function sfb_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to access this page.' );
	}

	$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'backup';
	if ( ! in_array( $tab, array( 'backup', 'export', 'import' ), true ) ) {
		$tab = 'backup';
	}

	$notice = isset( $_GET['sfb_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['sfb_notice'] ) ) : '';
	$error  = isset( $_GET['sfb_error'] ) ? sanitize_text_field( wp_unslash( $_GET['sfb_error'] ) ) : '';

	$tabs = array(
		'backup' => array( 'label' => 'Backup', 'icon' => 'dashicons-archive' ),
		'export' => array( 'label' => 'Export', 'icon' => 'dashicons-download' ),
		'import' => array( 'label' => 'Import', 'icon' => 'dashicons-upload' ),
	);
	?>
	<div class="wrap sfb-wrap">
		<div class="sfb-header">
			<h1>Smart WP Migration</h1>
			<p>Backup, export and import your full site as portable <code>.wpress</code> packages.</p>
		</div>

		<nav class="sfb-tabs">
			<?php foreach ( $tabs as $key => $data ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=' . $key ) ); ?>" class="sfb-tab <?php echo $tab === $key ? 'is-active' : ''; ?>">
					<span class="dashicons <?php echo esc_attr( $data['icon'] ); ?>"></span>
					<?php echo esc_html( $data['label'] ); ?>
				</a>
			<?php endforeach; ?>
		</nav>

		<?php if ( $notice ) : ?>
			<div class="sfb-notice is-success"><span class="dashicons dashicons-yes-alt"></span><span><?php echo wp_kses_post( $notice ); ?></span></div>
		<?php endif; ?>

		<?php if ( $error ) : ?>
			<div class="sfb-notice is-error"><span class="dashicons dashicons-warning"></span><span><?php echo wp_kses_post( $error ); ?></span></div>
		<?php endif; ?>

		<?php sfb_render_progress_assets(); ?>

		<?php
		if ( 'export' === $tab ) {
			sfb_render_export_tab();
		} elseif ( 'import' === $tab ) {
			sfb_render_import_tab();
		} else {
			sfb_render_backup_tab();
		}
		?>
	</div>
	<?php
}

function sfb_render_component_checkboxes( $name, $checked_default = true ) {
	?>
	<div class="sfb-components">
		<?php foreach ( sfb_available_components() as $key => $label ) : ?>
			<label class="sfb-component">
				<input type="checkbox" class="sfb-component-input" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $checked_default ); ?> />
				<span class="sfb-component-card">
					<span class="dashicons <?php echo esc_attr( sfb_component_icon( $key ) ); ?>"></span>
					<span class="sfb-component-title"><?php echo esc_html( $label ); ?></span>
				</span>
			</label>
		<?php endforeach; ?>
	</div>
	<?php
}

/* ------------------------------------------------------------------ */
/* Backup tab: full snapshot, kept on the server                       */
/* ------------------------------------------------------------------ */

function sfb_render_backup_tab() {
	$backups  = sfb_list_backups();
	$schedule = sfb_get_schedule_settings();
	$next_run = wp_next_scheduled( 'sfb_scheduled_backup' );
	$last_run = get_option( 'sfb_last_scheduled_backup' );
	?>
	<div class="sfb-card">
		<h2>Create a backup</h2>
		<p class="sfb-card-description">Creates a full snapshot (database + every file) and keeps it on the server so you can download or restore it later.</p>

		<form id="sfb-backup-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sfb_create_backup' ); ?>
			<input type="hidden" name="action" value="sfb_create_backup" />
			<button type="submit" class="sfb-btn sfb-btn-primary">
				<span class="dashicons dashicons-plus-alt2"></span> Create New Backup
			</button>
		</form>
	</div>

	<div class="sfb-card">
		<h2>Automatic backups</h2>
		<p class="sfb-card-description">Runs on WordPress's built-in cron (fires on real site visits, no server-level cron needed). Old automatic backups beyond the limit below are pruned automatically &mdash; manual backups are never touched.</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sfb_save_schedule' ); ?>
			<input type="hidden" name="action" value="sfb_save_schedule" />

			<div class="sfb-schedule-fields">
				<label class="sfb-field">
					<span class="sfb-field-label">Frequency</span>
					<select name="frequency">
						<?php foreach ( sfb_schedule_frequency_choices() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $schedule['frequency'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>

				<label class="sfb-field">
					<span class="sfb-field-label">Keep last</span>
					<input type="number" name="retain" min="1" max="50" value="<?php echo esc_attr( $schedule['retain'] ); ?>" />
				</label>

				<button type="submit" class="sfb-btn sfb-btn-outline">
					<span class="dashicons dashicons-clock"></span> Save Schedule
				</button>
			</div>
		</form>

		<p class="sfb-hint" style="margin-top:14px; margin-bottom:0;">
			<?php if ( $next_run ) : ?>
				Next automatic backup: <?php echo esc_html( date_i18n( 'Y-m-d H:i:s', $next_run ) ); ?><br />
			<?php else : ?>
				Automatic backups are off.<br />
			<?php endif; ?>
			<?php if ( $last_run ) : ?>
				Last automatic backup: <?php echo esc_html( date_i18n( 'Y-m-d H:i:s', $last_run['time'] ) ); ?> &mdash;
				<?php echo $last_run['success'] ? esc_html( $last_run['message'] ) : 'failed: ' . esc_html( $last_run['message'] ); ?>
			<?php endif; ?>
		</p>
	</div>

	<div class="sfb-card">
		<div class="sfb-card-title-row">
			<h2>Existing backups</h2>
			<?php if ( ! empty( $backups ) ) : ?>
				<span class="sfb-badge-count"><?php echo count( $backups ); ?></span>
			<?php endif; ?>
		</div>
		<p class="sfb-card-description">Restore runs in place with no re-upload needed — the archive is already on this server.</p>

		<?php if ( empty( $backups ) ) : ?>
			<div class="sfb-empty-state">
				<span class="dashicons dashicons-archive"></span>
				<p>No backups yet. Create one above to get started.</p>
			</div>
		<?php else : ?>
			<table class="sfb-backup-table">
				<thead>
					<tr>
						<th>Backup</th>
						<th>Contents</th>
						<th>Size</th>
						<th style="text-align:right;">Actions</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $backups as $backup ) : ?>
						<tr>
							<td>
								<div class="sfb-backup-name"><?php echo esc_html( $backup['name'] ); ?></div>
								<div class="sfb-backup-meta"><?php echo esc_html( date_i18n( 'Y-m-d H:i:s', $backup['mtime'] ) ); ?></div>
							</td>
							<td>
								<div class="sfb-pill-group">
									<?php if ( empty( $backup['components'] ) ) : ?>
										<span class="sfb-pill sfb-pill-muted">Unknown</span>
									<?php else : ?>
										<?php foreach ( $backup['components'] as $component ) : ?>
											<span class="sfb-pill"><?php echo esc_html( sfb_component_short_label( $component ) ); ?></span>
										<?php endforeach; ?>
									<?php endif; ?>
								</div>
							</td>
							<td><?php echo esc_html( size_format( $backup['size'], 2 ) ); ?></td>
							<td>
								<div class="sfb-backup-actions">
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sfb_restore_backup&file=' . rawurlencode( $backup['name'] ) ), 'sfb_restore_backup' ) ); ?>" class="sfb-btn sfb-btn-primary sfb-restore-link" data-filename="<?php echo esc_attr( $backup['name'] ); ?>" data-components="<?php echo esc_attr( wp_json_encode( $backup['components'] ) ); ?>">
										<span class="dashicons dashicons-image-rotate"></span> Restore
									</a>
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sfb_download_backup&file=' . rawurlencode( $backup['name'] ) ), 'sfb_download_backup' ) ); ?>" class="sfb-btn sfb-btn-outline sfb-btn-icon-only" title="Download" aria-label="Download">
										<span class="dashicons dashicons-download"></span>
									</a>
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sfb_delete_backup&file=' . rawurlencode( $backup['name'] ) ), 'sfb_delete_backup' ) ); ?>" class="sfb-btn sfb-btn-danger sfb-btn-icon-only" title="Delete" aria-label="Delete" onclick="return confirm('Delete this backup?');">
										<span class="dashicons dashicons-trash"></span>
									</a>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * @return array<int, array{name: string, mtime: int, size: int, components: string[]}>
 */
function sfb_list_backups() {
	$backups = array();

	if ( ! is_dir( SFB_BACKUP_DIR ) ) {
		return $backups;
	}

	foreach ( glob( SFB_BACKUP_DIR . '/*.wpress' ) as $path ) {
		$backups[] = array(
			'name'       => basename( $path ),
			'mtime'      => filemtime( $path ),
			'size'       => filesize( $path ),
			'components' => sfb_wpress_detect_components( $path ),
		);
	}

	usort( $backups, function ( $a, $b ) {
		return $b['mtime'] <=> $a['mtime'];
	} );

	return $backups;
}

function sfb_handle_create_backup() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to do this.' );
	}
	check_admin_referer( 'sfb_create_backup' );

	sfb_prepare_backup_dir();
	sfb_raise_limits();
	sfb_progress_reset();

	try {
		$archive_path  = sfb_build_package( array_keys( sfb_available_components() ), SFB_BACKUP_DIR );
		sfb_progress_set( 100, 'Backup complete.', true );
		$redirect_args = array( 'sfb_notice' => 'Backup created: ' . basename( $archive_path ) );
	} catch ( Exception $e ) {
		sfb_progress_set( 0, $e->getMessage(), true, $e->getMessage() );
		$redirect_args = array( 'sfb_error' => 'Backup failed: ' . $e->getMessage() );
	}

	wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=backup' ) ) );
	exit;
}

function sfb_handle_download_backup() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to do this.' );
	}
	check_admin_referer( 'sfb_download_backup' );

	$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
	$path = sfb_resolve_backup_path( $file );

	if ( ! $path ) {
		wp_die( 'Backup file not found.' );
	}

	sfb_stream_file_and_exit( $path );
}

function sfb_handle_delete_backup() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to do this.' );
	}
	check_admin_referer( 'sfb_delete_backup' );

	$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
	$path = sfb_resolve_backup_path( $file );

	$redirect_args = array();
	if ( $path && @unlink( $path ) ) {
		$redirect_args['sfb_notice'] = 'Backup deleted.';
	} else {
		$redirect_args['sfb_error'] = 'Could not delete backup.';
	}

	wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=backup' ) ) );
	exit;
}

/**
 * Restore a stored backup in place, with a single click + confirm — no
 * download/re-upload round trip, since the archive is already on disk.
 */
function sfb_handle_restore_backup() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to do this.' );
	}
	check_admin_referer( 'sfb_restore_backup' );

	$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
	$path = sfb_resolve_backup_path( $file );

	if ( ! $path ) {
		wp_die( 'Backup file not found.' );
	}

	// Components the user picked in the restore modal. Absent entirely
	// (old-style link) means "restore everything the archive has".
	$selected_components = null;
	if ( isset( $_GET['components'] ) && is_array( $_GET['components'] ) ) {
		$selected_components = array_values( array_intersect(
			array_map( 'sanitize_key', wp_unslash( $_GET['components'] ) ),
			array_keys( sfb_available_components() )
		) );
	}

	sfb_raise_limits();
	sfb_progress_reset();

	try {
		$result  = sfb_restore_from_archive( $path, $selected_components );
		$message = sprintf( 'Restored from %s. %d SQL statements executed.', esc_html( basename( $path ) ), $result['executed'] );
		if ( ! empty( $result['errors'] ) ) {
			$message .= ' ' . count( $result['errors'] ) . ' statement(s) had errors (see error log).';
			foreach ( $result['errors'] as $err ) {
				error_log( 'Smart WP Migration restore error: ' . $err );
			}
		}
		sfb_progress_set( 100, 'Restore complete.', true );
		$redirect_args = array( 'sfb_notice' => $message );
	} catch ( Exception $e ) {
		sfb_progress_set( 0, $e->getMessage(), true, $e->getMessage() );
		$redirect_args = array( 'sfb_error' => 'Restore failed: ' . $e->getMessage() );
	}

	wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=backup' ) ) );
	exit;
}

/**
 * Resolve a requested backup filename to an absolute path, only if it
 * exists inside SFB_BACKUP_DIR (prevents path traversal).
 *
 * @param string $file
 * @return string|false
 */
function sfb_resolve_backup_path( $file ) {
	if ( '' === $file ) {
		return false;
	}

	$path = SFB_BACKUP_DIR . '/' . basename( $file );

	if ( ! file_exists( $path ) ) {
		return false;
	}

	return $path;
}

/* ------------------------------------------------------------------ */
/* Export tab: pick components, download immediately, nothing kept     */
/* ------------------------------------------------------------------ */

function sfb_render_export_tab() {
	?>
	<div class="sfb-card">
		<h2>Export a package</h2>
		<p class="sfb-card-description">Choose what to include and download a package immediately. Nothing is kept on the server.</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sfb_export' ); ?>
			<input type="hidden" name="action" value="sfb_export" />
			<?php sfb_render_component_checkboxes( 'components', true ); ?>
			<button type="submit" class="sfb-btn sfb-btn-primary">
				<span class="dashicons dashicons-download"></span> Export &amp; Download
			</button>
		</form>
	</div>
	<?php
}

function sfb_handle_export() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to do this.' );
	}
	check_admin_referer( 'sfb_export' );

	$components = isset( $_POST['components'] ) && is_array( $_POST['components'] )
		? array_map( 'sanitize_key', wp_unslash( $_POST['components'] ) )
		: array();

	$components = array_intersect( $components, array_keys( sfb_available_components() ) );

	if ( empty( $components ) ) {
		wp_safe_redirect(
			add_query_arg(
				array( 'sfb_error' => 'Select at least one component to export.' ),
				admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=export' )
			)
		);
		exit;
	}

	sfb_raise_limits();

	$temp_dir = trailingslashit( get_temp_dir() ) . 'sfb-export-' . wp_generate_password( 8, false );
	wp_mkdir_p( $temp_dir );

	try {
		$archive_path = sfb_build_package( $components, $temp_dir );
	} catch ( Exception $e ) {
		wp_safe_redirect(
			add_query_arg(
				array( 'sfb_error' => 'Export failed: ' . $e->getMessage() ),
				admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=export' )
			)
		);
		exit;
	}

	sfb_stream_file_and_exit( $archive_path, true );
}

/* ------------------------------------------------------------------ */
/* Import tab: upload a package, restore DB + files                    */
/* ------------------------------------------------------------------ */

function sfb_render_import_tab() {
	?>
	<div class="sfb-card">
		<h2>Import a package</h2>
		<p class="sfb-card-description">Upload a <code>.wpress</code> package created by this plugin's Backup or Export (must contain <code>database.sql</code>). It's saved to your Backup list first &mdash; you'll be asked whether to restore it right away.</p>

		<form id="sfb-import-form" method="post" action="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" enctype="multipart/form-data">
			<?php wp_nonce_field( 'sfb_import', 'nonce' ); ?>
			<input type="hidden" name="action" value="sfb_upload_backup" />

			<div id="sfb-dropzone" class="sfb-dropzone">
				<span class="dashicons dashicons-cloud-upload"></span>
				<span class="sfb-dropzone-title">Drag &amp; drop a .wpress package here, or choose a file</span>
				<span id="sfb-dropzone-filename" class="sfb-dropzone-hint">Server upload limit: <?php echo esc_html( sfb_upload_limit_label() ); ?></span>
				<input type="file" name="import_file" accept=".wpress" required />
			</div>

			<button type="submit" class="sfb-btn sfb-btn-primary">
				<span class="dashicons dashicons-upload"></span> Upload
			</button>
		</form>

		<p class="sfb-hint" style="margin-top:16px;">This plugin attempts to remove upload limits for the import flow. If you still hit a server restriction, raise <code>upload_max_filesize</code> / <code>post_max_size</code> in php.ini.</p>
	</div>
	<?php
}

/**
 * AJAX: save the uploaded .wpress package into the Backup list only —
 * restoring it is a separate, explicit step the browser asks about
 * afterwards (see the confirm modal in sfb_render_progress_assets()).
 */
function sfb_ajax_upload_backup() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'You do not have permission to do this.' ) );
	}
	check_ajax_referer( 'sfb_import', 'nonce' );

	if ( empty( $_FILES['import_file']['tmp_name'] ) || UPLOAD_ERR_OK !== $_FILES['import_file']['error'] ) {
		wp_send_json_error( array( 'message' => 'No valid file was uploaded.' ) );
	}

	$uploaded_name = sanitize_file_name( wp_unslash( $_FILES['import_file']['name'] ) );
	if ( 'wpress' !== strtolower( pathinfo( $uploaded_name, PATHINFO_EXTENSION ) ) ) {
		wp_send_json_error( array( 'message' => 'Only .wpress packages are supported.' ) );
	}

	sfb_prepare_backup_dir();

	// Avoid clobbering an existing backup with the same filename.
	$base     = pathinfo( $uploaded_name, PATHINFO_FILENAME );
	$filename = $base . '.wpress';
	$suffix   = 1;
	while ( file_exists( SFB_BACKUP_DIR . '/' . $filename ) ) {
		$filename = $base . '-' . $suffix . '.wpress';
		$suffix++;
	}

	$target = SFB_BACKUP_DIR . '/' . $filename;

	if ( ! @move_uploaded_file( $_FILES['import_file']['tmp_name'], $target ) ) {
		wp_send_json_error( array( 'message' => 'Could not save the uploaded file.' ) );
	}

	wp_send_json_success(
		array(
			'filename'       => $filename,
			'components'     => sfb_wpress_detect_components( $target ),
			// Built with add_query_arg() (not wp_nonce_url()) because this URL is
			// consumed by JS from a JSON response, not printed into HTML — wp_nonce_url()
			// HTML-escapes "&" to "&amp;", which breaks it as a literal fetch() URL.
			'restore_url'    => add_query_arg(
				array(
					'action'   => 'sfb_restore_backup',
					'file'     => rawurlencode( $filename ),
					'_wpnonce' => wp_create_nonce( 'sfb_restore_backup' ),
				),
				admin_url( 'admin-post.php' )
			),
			'backup_tab_url' => admin_url( 'admin.php?page=' . SFB_URL_SLUG . '&tab=backup' ),
		)
	);
}

/**
 * @param string        $archive_path
 * @param string[]|null $selected_components Restrict the restore to these
 *                                            component keys. Null restores
 *                                            everything the archive has.
 * @return array{executed: int, errors: string[]}
 * @throws Exception
 */
function sfb_restore_from_archive( $archive_path, $selected_components = null ) {
	$extract_dir = trailingslashit( get_temp_dir() ) . 'sfb-restore-' . wp_generate_password( 8, false );
	wp_mkdir_p( $extract_dir );

	$db_result = array(
		'executed' => 0,
		'errors'   => array(),
	);

	try {
		sfb_progress_set( 0, 'Reading archive…' );
		sfb_wpress_extract( $archive_path, $extract_dir, $selected_components );

		$sql_file = $extract_dir . '/database.sql';
		if ( file_exists( $sql_file ) ) {
			$db_result = sfb_import_database( $sql_file );
		} else {
			sfb_progress_set( 89, 'No database to restore (not included or not selected).' );
		}

		sfb_progress_set( 90, 'Restoring files…' );
		sfb_import_files( $extract_dir );
		sfb_progress_set( 99, 'Cleaning up…' );
	} finally {
		sfb_delete_directory( $extract_dir );
	}

	return $db_result;
}

/**
 * Run every statement in an SQL dump file produced by sfb_dump_database().
 *
 * @param string $sql_file
 * @return array{executed: int, errors: string[]}
 */
function sfb_import_database( $sql_file ) {
	global $wpdb;

	$sql = file_get_contents( $sql_file );
	if ( false === $sql ) {
		throw new Exception( 'Could not read database.sql from the package.' );
	}

	$statements = sfb_split_sql_statements( $sql );
	$total      = max( 1, count( $statements ) );

	$executed = 0;
	$errors   = array();

	foreach ( $statements as $i => $statement ) {
		sfb_progress_set( 40 + (int) ( ( $i / $total ) * 50 ), sprintf( 'Restoring database: statement %d of %d', $i + 1, $total ) );

		if ( '' === trim( $statement ) || 0 === strpos( ltrim( $statement ), '--' ) ) {
			continue;
		}

		$result = $wpdb->query( $statement );
		if ( false === $result ) {
			$errors[] = $wpdb->last_error . ' -- in statement starting: ' . substr( $statement, 0, 80 );
		} else {
			$executed++;
		}
	}

	return array(
		'executed' => $executed,
		'errors'   => $errors,
	);
}

/**
 * Split a SQL dump into individual statements, respecting single-quoted
 * string literals (with backslash-escaping) so semicolons inside data
 * values don't get treated as statement terminators.
 *
 * @param string $sql
 * @return string[]
 */
function sfb_split_sql_statements( $sql ) {
	$statements = array();
	$current    = '';
	$in_string  = false;
	$len        = strlen( $sql );

	for ( $i = 0; $i < $len; $i++ ) {
		$char     = $sql[ $i ];
		$current .= $char;

		if ( $in_string && '\\' === $char ) {
			$i++;
			if ( $i < $len ) {
				$current .= $sql[ $i ];
			}
			continue;
		}

		if ( "'" === $char ) {
			$in_string = ! $in_string;
			continue;
		}

		if ( ';' === $char && ! $in_string ) {
			$statements[] = trim( $current );
			$current      = '';
		}
	}

	if ( '' !== trim( $current ) ) {
		$statements[] = trim( $current );
	}

	return array_filter(
		$statements,
		function ( $statement ) {
			return '' !== $statement;
		}
	);
}

/**
 * Copy extracted package files over the live site.
 *
 * Two different skip lists are needed here, because they're checked against
 * two different roots: some entries just shouldn't be copied out of the
 * extract dir at all (compared against the source path), while others are
 * live-site locations that must never be overwritten no matter what the
 * archive contains (compared against the destination path). Conflating the
 * two previously let a stale copy of this plugin's own files — bundled into
 * an old backup — silently overwrite the live plugin on restore.
 *
 * @param string $extract_dir
 * @return void
 */
function sfb_import_files( $extract_dir ) {
	$root = rtrim( wp_normalize_path( ABSPATH ), '/' );

	$skip_source_paths = array(
		wp_normalize_path( $extract_dir . '/database.sql' ),
		wp_normalize_path( $extract_dir . '/package.json' ),
	);

	$skip_destination_paths = array(
		wp_normalize_path( $root . '/wp-config.php' ),
		wp_normalize_path( __DIR__ ),
		wp_normalize_path( SFB_BACKUP_DIR ),
	);

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $extract_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);

	foreach ( $iterator as $item ) {
		$item_path     = wp_normalize_path( $item->getPathname() );
		$relative_path = ltrim( substr( $item_path, strlen( rtrim( wp_normalize_path( $extract_dir ), '/' ) ) ), '/' );

		if ( '' === $relative_path ) {
			continue;
		}

		if ( in_array( $item_path, $skip_source_paths, true ) ) {
			continue;
		}

		$destination = $root . '/' . $relative_path;

		$skip_destination = false;
		foreach ( $skip_destination_paths as $skip_path ) {
			if ( $destination === $skip_path || 0 === strpos( $destination, $skip_path . '/' ) ) {
				$skip_destination = true;
				break;
			}
		}
		if ( $skip_destination ) {
			continue;
		}

		if ( $item->isDir() ) {
			wp_mkdir_p( $destination );
		} else {
			wp_mkdir_p( dirname( $destination ) );
			@copy( $item_path, $destination );
		}
	}
}

/* ------------------------------------------------------------------ */
/* Shared helpers                                                      */
/* ------------------------------------------------------------------ */

/**
 * wp_tempnam() lives in wp-admin/includes/file.php, which isn't loaded on a
 * wp-cron.php request (unlike a normal admin-post.php request) — calling it
 * directly from the scheduled-backup path crashes with a fatal error. Load
 * it on demand so both paths work.
 *
 * @param string $filename
 * @return string
 */
function sfb_tempnam( $filename ) {
	if ( ! function_exists( 'wp_tempnam' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	return wp_tempnam( $filename );
}

function sfb_raise_limits() {
	sfb_increase_upload_limits();
}

function sfb_increase_upload_limits() {
	@set_time_limit( 0 );
	if ( function_exists( 'ignore_user_abort' ) ) {
		ignore_user_abort( true );
	}

	@ini_set( 'upload_max_filesize', '1024M' );
	@ini_set( 'post_max_size', '1024M' );
	@ini_set( 'memory_limit', '1024M' );
	@ini_set( 'max_input_time', '600' );
}

/**
 * Filter the displayed upload limit so the plugin can show a larger value
 * and attempt to work around default limits in environments where allowed.
 *
 * @param int $size Existing upload size limit in bytes.
 * @return int
 */
function sfb_upload_size_limit( $size ) {
	return max( $size, 1024 * 1024 * 1024 );
}

/**
 * @return string
 */
function sfb_upload_limit_label() {
	$size = wp_max_upload_size();
	if ( $size >= 1024 * 1024 * 1024 ) {
		return 'Unlimited';
	}
	return size_format( $size );
}

/**
 * Build a .wpress package (database + selected file components) inside
 * $destination_dir and return the full path to the created archive.
 *
 * @param string[] $components Keys from sfb_available_components().
 * @param string   $destination_dir
 * @param string   $filename_prefix Optional filename prefix (e.g. "auto-" for scheduled backups).
 * @return string
 * @throws Exception
 */
function sfb_build_package( $components, $destination_dir, $filename_prefix = '' ) {
	wp_mkdir_p( $destination_dir );

	$site_slug = sanitize_title( get_bloginfo( 'name' ) );
	if ( '' === $site_slug ) {
		$site_slug = 'site';
	}

	$filename = sprintf( '%s%s-%s.wpress', $filename_prefix, $site_slug, gmdate( 'Ymd-His' ) );
	$filepath = rtrim( $destination_dir, '/' ) . '/' . $filename;

	$handle = @fopen( $filepath, 'wb' );
	if ( ! $handle ) {
		throw new Exception( 'Could not create archive file at ' . $filepath );
	}

	// package.json (always included, at archive root — this is what lets
	// All-in-One WP Migration recognize/list the archive as a valid package).
	$package_json_tmp = sfb_tempnam( 'sfb-package' );
	file_put_contents( $package_json_tmp, sfb_build_package_json() );
	sfb_wpress_write_entry( $handle, $package_json_tmp, 'package.json' );
	@unlink( $package_json_tmp );

	sfb_progress_set( 1, 'Preparing…' );

	$sql_tmp = null;
	if ( in_array( 'database', $components, true ) ) {
		$sql_tmp = sfb_dump_database();
		sfb_wpress_write_entry( $handle, $sql_tmp, 'database.sql' );
	}

	sfb_progress_set( 30, 'Database dump complete.' );

	sfb_add_files_to_wpress( $handle, ABSPATH, $components );

	sfb_progress_set( 95, 'Finalizing archive…' );

	fwrite( $handle, sfb_wpress_eof_block() );
	fclose( $handle );

	if ( $sql_tmp ) {
		@unlink( $sql_tmp );
	}

	return $filepath;
}

/**
 * Build the package.json manifest content (same field names/shape as
 * All-in-One WP Migration's own export, best-effort).
 *
 * @return string JSON
 */
function sfb_build_package_json() {
	global $wpdb, $wp_version;

	$config = array(
		'SiteURL'  => site_url(),
		'HomeURL'  => home_url(),
		'Plugin'   => array( 'Version' => SFB_VERSION ),
		'WordPress' => array(
			'Version' => $wp_version,
			'Absolute' => ABSPATH,
			'Content'  => WP_CONTENT_DIR,
		),
		'Database' => array(
			'Version' => $wpdb->db_version(),
			'Charset' => defined( 'DB_CHARSET' ) ? DB_CHARSET : 'undefined',
			'Collate' => defined( 'DB_COLLATE' ) ? DB_COLLATE : 'undefined',
			'Prefix'  => $wpdb->prefix,
		),
		'PHP' => array(
			'Version' => PHP_VERSION,
			'System'  => PHP_OS,
			'Integer' => PHP_INT_SIZE,
		),
		'Template'   => get_option( 'template' ),
		'Stylesheet' => get_option( 'stylesheet' ),
		'Uploads'    => get_option( 'upload_path' ),
		'UploadsURL' => get_option( 'upload_url_path' ),
	);

	return wp_json_encode( $config );
}

/**
 * Dump the full WordPress database to a temporary .sql file using $wpdb
 * (no dependency on the mysqldump binary being available/allowed).
 *
 * @return string Path to the temporary SQL file.
 * @throws Exception
 */
function sfb_dump_database() {
	global $wpdb;

	$tmp_file = sfb_tempnam( 'sfb-database' );
	$handle   = fopen( $tmp_file, 'w' );

	if ( ! $handle ) {
		throw new Exception( 'Could not open temporary file for database dump.' );
	}

	fwrite( $handle, "-- Smart WP Migration database dump\n" );
	fwrite( $handle, '-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n\n" );
	fwrite( $handle, "SET FOREIGN_KEY_CHECKS=0;\n\n" );

	$tables       = $wpdb->get_col( 'SHOW TABLES' );
	$total_tables = max( 1, count( $tables ) );

	foreach ( $tables as $table_index => $table ) {
		sfb_progress_set( (int) ( ( $table_index / $total_tables ) * 30 ), sprintf( 'Dumping database: table %d of %d (%s)', $table_index + 1, $total_tables, $table ) );

		$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
		if ( empty( $create[1] ) ) {
			continue;
		}

		fwrite( $handle, "DROP TABLE IF EXISTS `{$table}`;\n" );
		fwrite( $handle, $create[1] . ";\n\n" );

		$row_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		if ( 0 === $row_count ) {
			continue;
		}

		$batch_size = 200;
		for ( $offset = 0; $offset < $row_count; $offset += $batch_size ) {
			$rows = $wpdb->get_results( "SELECT * FROM `{$table}` LIMIT {$batch_size} OFFSET {$offset}", ARRAY_A );
			if ( empty( $rows ) ) {
				continue;
			}

			$columns = array_map( function ( $col ) {
				return '`' . $col . '`';
			}, array_keys( $rows[0] ) );

			$values_sql = array();
			foreach ( $rows as $row ) {
				$escaped = array_map( function ( $value ) use ( $wpdb ) {
					if ( is_null( $value ) ) {
						return 'NULL';
					}
					return "'" . $wpdb->_real_escape( $value ) . "'";
				}, array_values( $row ) );

				$values_sql[] = '(' . implode( ',', $escaped ) . ')';
			}

			fwrite(
				$handle,
				"INSERT INTO `{$table}` (" . implode( ',', $columns ) . ") VALUES\n" . implode( ",\n", $values_sql ) . ";\n"
			);
		}

		fwrite( $handle, "\n" );
	}

	fwrite( $handle, "SET FOREIGN_KEY_CHECKS=1;\n" );
	fclose( $handle );

	return $tmp_file;
}

/**
 * Recursively add files under $root to the .wpress archive, limited to the
 * requested components and always skipping the backup storage dir, noise
 * dirs, and this plugin's own directory (a backup must never bundle a
 * snapshot of itself — that stale copy would silently overwrite the live
 * plugin the next time this same backup gets restored).
 *
 * @param resource $handle Open archive file handle (append mode).
 * @param string   $root
 * @param string[] $components
 * @return void
 */
function sfb_add_files_to_wpress( $handle, $root, $components ) {
	$root = rtrim( wp_normalize_path( $root ), '/' );

	$always_skip = array(
		wp_normalize_path( SFB_BACKUP_DIR ),
		wp_normalize_path( $root . '/wp-content/cache' ),
		wp_normalize_path( $root . '/.git' ),
		wp_normalize_path( $root . '/node_modules' ),
		wp_normalize_path( $root . '/wp-config.php' ),
		wp_normalize_path( __DIR__ ),
	);

	if ( ! in_array( 'plugins', $components, true ) ) {
		$always_skip[] = wp_normalize_path( $root . '/wp-content/plugins' );
	}
	if ( ! in_array( 'themes', $components, true ) ) {
		$always_skip[] = wp_normalize_path( $root . '/wp-content/themes' );
	}
	if ( ! in_array( 'uploads', $components, true ) ) {
		$always_skip[] = wp_normalize_path( $root . '/wp-content/uploads' );
	}

	$include_other = in_array( 'other', $components, true );
	$include_core  = in_array( 'core', $components, true );

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);

	// Collect the file list first so the progress bar knows a total upfront.
	$files = array();

	foreach ( $iterator as $item ) {
		$item_path = wp_normalize_path( $item->getPathname() );

		foreach ( $always_skip as $skip_path ) {
			if ( $item_path === $skip_path || 0 === strpos( $item_path, $skip_path . '/' ) ) {
				continue 2;
			}
		}

		$relative_path = ltrim( substr( $item_path, strlen( $root ) ), '/' );
		if ( '' === $relative_path ) {
			continue;
		}

		$is_wp_content = 0 === strpos( $relative_path, 'wp-content/' );

		if ( $is_wp_content ) {
			if ( ! $include_other ) {
				// wp-content items not covered by plugins/themes/uploads (already
				// filtered above) belong to "other" — skip them if not requested.
				$covered = 0 === strpos( $relative_path, 'wp-content/plugins/' )
					|| 0 === strpos( $relative_path, 'wp-content/themes/' )
					|| 0 === strpos( $relative_path, 'wp-content/uploads/' )
					|| 'wp-content' === $relative_path
					|| 'wp-content/plugins' === $relative_path
					|| 'wp-content/themes' === $relative_path
					|| 'wp-content/uploads' === $relative_path;

				if ( ! $covered ) {
					continue;
				}
			}
		} elseif ( ! $include_core ) {
			continue;
		}

		// The .wpress format only stores files — directories are recreated
		// on extraction from each file's path, same as All-in-One WP Migration.
		if ( ! $item->isDir() ) {
			$files[] = array( 'item_path' => $item_path, 'relative_path' => $relative_path );
		}
	}

	$total = max( 1, count( $files ) );

	foreach ( $files as $i => $file ) {
		sfb_progress_set( 30 + (int) ( ( $i / $total ) * 65 ), sprintf( 'Archiving files: %d of %d', $i + 1, $total ) );
		sfb_wpress_write_entry( $handle, $file['item_path'], $file['relative_path'] );
	}
}

/**
 * Append one file to an open .wpress archive handle, in the same binary
 * block format used by All-in-One WP Migration: a 4377-byte header
 * (filename/size/mtime/path/crc32) followed by the raw file bytes.
 *
 * @param resource $handle        Open archive file handle (append mode).
 * @param string   $source_path   Absolute path of the file to read.
 * @param string   $relative_path Forward-slash path to store it under (e.g. "wp-content/themes/foo/style.css").
 * @return void
 */
function sfb_wpress_write_entry( $handle, $source_path, $relative_path ) {
	$size  = filesize( $source_path );
	$mtime = filemtime( $source_path );
	$name  = basename( $relative_path );
	$path  = dirname( $relative_path ); // "." for root-level entries.

	$header = pack( 'a255a14a12a4088a8', $name, $size, $mtime, $path, '' );
	fwrite( $handle, $header );

	$in = fopen( $source_path, 'rb' );
	while ( ! feof( $in ) ) {
		fwrite( $handle, fread( $in, 1024 * 1024 ) );
	}
	fclose( $in );
}

/**
 * The end-of-file marker block: a 4377-byte block of all-empty fields.
 *
 * @return string
 */
function sfb_wpress_eof_block() {
	return pack( 'a255a14a4100a8', '', '', '', '' );
}

/**
 * Classify a .wpress entry's relative path into one of
 * sfb_available_components()'s keys, or null for package.json (which is
 * always kept regardless of selection — it isn't a selectable component).
 *
 * @param string $relative_path
 * @return string|null
 */
function sfb_classify_relative_path( $relative_path ) {
	if ( 'package.json' === $relative_path ) {
		return null;
	}
	if ( 'database.sql' === $relative_path ) {
		return 'database';
	}
	if ( 0 === strpos( $relative_path, 'wp-content/plugins/' ) ) {
		return 'plugins';
	}
	if ( 0 === strpos( $relative_path, 'wp-content/themes/' ) ) {
		return 'themes';
	}
	if ( 0 === strpos( $relative_path, 'wp-content/uploads/' ) ) {
		return 'uploads';
	}
	if ( 0 === strpos( $relative_path, 'wp-content/' ) ) {
		return 'other';
	}

	return 'core';
}

/**
 * @param string        $archive_path
 * @param string        $destination
 * @param string[]|null $only_components Restrict extraction to these component
 *                                        keys (see sfb_available_components()).
 *                                        Null extracts everything.
 * @return void
 * @throws Exception
 */
function sfb_wpress_extract( $archive_path, $destination, $only_components = null ) {
	$total_entries = sfb_wpress_count_entries( $archive_path );

	$handle = @fopen( $archive_path, 'rb' );
	if ( ! $handle ) {
		throw new Exception( 'Could not open the archive file.' );
	}

	$header_size = 4377;
	$eof_block   = sfb_wpress_eof_block();
	$index       = 0;

	while ( ! feof( $handle ) ) {
		$block = fread( $handle, $header_size );
		if ( false === $block || strlen( $block ) < $header_size ) {
			break;
		}

		if ( $block === $eof_block ) {
			break;
		}

		$data = unpack( 'a255name/a14size/a12mtime/a4088path/a8crc32', $block );
		if ( ! $data ) {
			break;
		}

		$name = trim( $data['name'] );
		$size = (int) trim( $data['size'] );
		$path = trim( $data['path'] );

		if ( '' === $name ) {
			break;
		}

		$index++;
		sfb_progress_set( (int) ( ( $index / max( 1, $total_entries ) ) * 40 ), sprintf( 'Extracting: %d of %d (%s)', $index, $total_entries, $name ) );

		$relative_path = ( '.' === $path || '' === $path ) ? $name : $path . '/' . $name;

		// Guard against directory traversal in a hand-crafted/corrupt archive.
		if ( 0 !== validate_file( $relative_path ) ) {
			fseek( $handle, $size, SEEK_CUR );
			continue;
		}

		if ( null !== $only_components ) {
			$component = sfb_classify_relative_path( $relative_path );
			if ( null !== $component && ! in_array( $component, $only_components, true ) ) {
				fseek( $handle, $size, SEEK_CUR );
				continue;
			}
		}

		$destination_path = rtrim( $destination, '/' ) . '/' . $relative_path;
		wp_mkdir_p( dirname( $destination_path ) );

		$out = fopen( $destination_path, 'wb' );
		$remaining = $size;
		while ( $remaining > 0 ) {
			$chunk = fread( $handle, min( $remaining, 1024 * 1024 ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			fwrite( $out, $chunk );
			$remaining -= strlen( $chunk );
		}
		fclose( $out );
	}

	fclose( $handle );
}

/**
 * Quickly count the entries in a .wpress archive by reading only headers
 * (seeking past each file's content) — used to size the progress bar.
 *
 * @param string $archive_path
 * @return int
 */
function sfb_wpress_count_entries( $archive_path ) {
	$handle = @fopen( $archive_path, 'rb' );
	if ( ! $handle ) {
		return 0;
	}

	$header_size = 4377;
	$eof_block   = sfb_wpress_eof_block();
	$count       = 0;

	while ( ! feof( $handle ) ) {
		$block = fread( $handle, $header_size );
		if ( false === $block || strlen( $block ) < $header_size || $block === $eof_block ) {
			break;
		}

		$data = unpack( 'a255name/a14size/a12mtime', $block );
		$name = trim( $data['name'] );
		$size = (int) trim( $data['size'] );

		if ( '' === $name ) {
			break;
		}

		$count++;
		fseek( $handle, $size, SEEK_CUR );
	}

	fclose( $handle );

	return $count;
}

/**
 * Scan a .wpress archive's headers (no content read) and report which
 * components from sfb_available_components() are actually present in it —
 * a Backup-tab entry always has all of them, but an Export or an uploaded
 * third-party package may only contain a subset.
 *
 * @param string $archive_path
 * @return string[] Present component keys.
 */
function sfb_wpress_detect_components( $archive_path ) {
	$handle = @fopen( $archive_path, 'rb' );
	if ( ! $handle ) {
		return array();
	}

	$header_size = 4377;
	$eof_block   = sfb_wpress_eof_block();
	$present     = array();

	while ( ! feof( $handle ) ) {
		$block = fread( $handle, $header_size );
		if ( false === $block || strlen( $block ) < $header_size || $block === $eof_block ) {
			break;
		}

		$data = unpack( 'a255name/a14size/a12mtime/a4088path', $block );
		$name = trim( $data['name'] );
		$size = (int) trim( $data['size'] );
		$path = trim( $data['path'] );

		if ( '' === $name ) {
			break;
		}

		$relative_path = ( '.' === $path || '' === $path ) ? $name : $path . '/' . $name;
		$component     = sfb_classify_relative_path( $relative_path );
		if ( null !== $component ) {
			$present[ $component ] = true;
		}

		fseek( $handle, $size, SEEK_CUR );
	}

	fclose( $handle );

	return array_keys( $present );
}

function sfb_stream_file_and_exit( $path, $delete_after = false ) {
	nocache_headers();
	header( 'Content-Type: application/octet-stream' );
	header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
	header( 'Content-Length: ' . filesize( $path ) );

	readfile( $path );

	if ( $delete_after ) {
		@unlink( $path );
		@rmdir( dirname( $path ) );
	}

	exit;
}

function sfb_delete_directory( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $iterator as $item ) {
		if ( $item->isDir() ) {
			@rmdir( $item->getPathname() );
		} else {
			@unlink( $item->getPathname() );
		}
	}

	@rmdir( $dir );
}
