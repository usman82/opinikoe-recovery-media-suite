<?php
/**
 * Admin View for Media Auditor, Regenerator & Partial Media Backup inside Opinikoe Recovery & Media Suite.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opinikoe_MM_View {

	/**
	 * Render the Media Suite tab panel.
	 *
	 * @param string $subtab Active subtab slug ('audit', 'regenerate', or 'backup').
	 */
	public static function render( $subtab = 'audit' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Anda tidak memiliki izin mengakses halaman ini.', 'opinikoe-recovery-media-suite' ) );
		}

		if ( ! in_array( $subtab, array( 'audit', 'regenerate', 'backup' ), true ) ) {
			$subtab = 'audit';
		}

		$has_zip        = class_exists( 'ZipArchive' );
		$total_images   = Opinikoe_MM_Scanner::count_image_attachments();
		$total_featured = Opinikoe_MM_Regenerator::count_targets( 'featured' );
		$reg_sizes      = Opinikoe_MM_Regenerator::get_registered_sizes();
		?>
		<div class="opinikoe-mm-wrap">
			<p class="description">
				<?php esc_html_e( 'Audit gambar di Media Library yang tidak terdeteksi penggunaannya di artikel, featured image, meta, maupun pengaturan theme. Aman: tidak ada penghapusan otomatis. Gunakan sebelum Full Backup .wbr untuk menghemat ukuran backup, atau untuk restore media secara parsial.', 'opinikoe-recovery-media-suite' ); ?>
			</p>

			<?php if ( ! $has_zip ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'Ekstensi PHP ZipArchive tidak aktif di server ini. Fitur Backup ZIP dan Restore Media membutuhkan ekstensi ZipArchive.', 'opinikoe-recovery-media-suite' ); ?></p>
				</div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper opinikoe-mm-tabs" style="margin-top:12px;">
				<a href="#tab-audit" class="nav-tab <?php echo 'audit' === $subtab ? 'nav-tab-active' : ''; ?>" data-tab="audit"><?php esc_html_e( 'Audit Media Tidak Terpakai', 'opinikoe-recovery-media-suite' ); ?></a>
				<a href="#tab-regenerate" class="nav-tab <?php echo 'regenerate' === $subtab ? 'nav-tab-active' : ''; ?>" data-tab="regenerate"><?php esc_html_e( 'Regenerate Thumbnails', 'opinikoe-recovery-media-suite' ); ?></a>
				<a href="#tab-backup" class="nav-tab <?php echo 'backup' === $subtab ? 'nav-tab-active' : ''; ?>" data-tab="backup"><?php esc_html_e( 'Backup & Restore Media (Parsial)', 'opinikoe-recovery-media-suite' ); ?></a>
			</nav>

			<!-- SUBTAB 1: AUDIT -->
			<div id="opinikoe-mm-tab-audit" class="opinikoe-mm-tab-panel <?php echo 'audit' === $subtab ? 'active' : ''; ?>" <?php echo 'audit' !== $subtab ? 'style="display:none;"' : ''; ?>>
				<div class="opinikoe-mm-card">
					<div class="opinikoe-mm-toolbar">
						<div>
							<strong><?php esc_html_e( 'Total Gambar di Media Library:', 'opinikoe-recovery-media-suite' ); ?></strong>
							<span id="opinikoe-mm-total-count"><?php echo esc_html( number_format_i18n( $total_images ) ); ?></span>
						</div>
						<div class="opinikoe-mm-actions">
							<button type="button" id="opinikoe-mm-start-scan" class="button button-primary">
								<?php esc_html_e( 'Mulai Audit Media', 'opinikoe-recovery-media-suite' ); ?>
							</button>
							<button type="button" id="opinikoe-mm-export-csv" class="button" disabled>
								<?php esc_html_e( 'Export List (CSV)', 'opinikoe-recovery-media-suite' ); ?>
							</button>
						</div>
					</div>

					<div id="opinikoe-mm-progress-wrap" class="opinikoe-mm-progress-wrap" style="display:none;">
						<div class="opinikoe-mm-progress-bar">
							<div id="opinikoe-mm-progress-fill" class="opinikoe-mm-progress-fill" style="width:0%;"></div>
						</div>
						<p id="opinikoe-mm-progress-text" class="opinikoe-mm-progress-text"></p>
					</div>
				</div>

				<div id="opinikoe-mm-summary-bar" class="opinikoe-mm-summary-bar" style="display:none;">
					<div class="opinikoe-mm-stat">
						<span class="label"><?php esc_html_e( 'Total Dipindai', 'opinikoe-recovery-media-suite' ); ?></span>
						<strong id="stat-scanned">0</strong>
					</div>
					<div class="opinikoe-mm-stat stat-unused">
						<span class="label"><?php esc_html_e( 'Tidak Terpakai (Unused)', 'opinikoe-recovery-media-suite' ); ?></span>
						<strong id="stat-unused">0</strong>
					</div>
					<div class="opinikoe-mm-stat stat-size">
						<span class="label"><?php esc_html_e( 'Potensi Hemat Storage', 'opinikoe-recovery-media-suite' ); ?></span>
						<strong id="stat-unused-size">0 B</strong>
					</div>
					<div class="opinikoe-mm-filter-group">
						<label for="opinikoe-mm-filter"><?php esc_html_e( 'Tampilkan:', 'opinikoe-recovery-media-suite' ); ?></label>
						<select id="opinikoe-mm-filter">
							<option value="unused"><?php esc_html_e( 'Hanya Tidak Terpakai (Unused)', 'opinikoe-recovery-media-suite' ); ?></option>
							<option value="used"><?php esc_html_e( 'Hanya Terpakai', 'opinikoe-recovery-media-suite' ); ?></option>
							<option value="all"><?php esc_html_e( 'Semua Gambar', 'opinikoe-recovery-media-suite' ); ?></option>
						</select>
						<button type="button" id="opinikoe-mm-backup-selected" class="button" <?php disabled( ! $has_zip ); ?>>
							<?php esc_html_e( 'Backup ZIP Yang Dipilih', 'opinikoe-recovery-media-suite' ); ?>
						</button>
						<button type="button" id="opinikoe-mm-regen-selected" class="button">
							<?php esc_html_e( 'Regenerate Yang Dipilih', 'opinikoe-recovery-media-suite' ); ?>
						</button>
					</div>
				</div>

				<table class="wp-list-table widefat fixed striped opinikoe-mm-table" id="opinikoe-mm-results-table" style="display:none;">
					<thead>
						<tr>
							<td class="manage-column column-cb check-column"><input type="checkbox" id="opinikoe-mm-select-all" /></td>
							<th style="width:70px;"><?php esc_html_e( 'Preview', 'opinikoe-recovery-media-suite' ); ?></th>
							<th><?php esc_html_e( 'File & Attachment ID', 'opinikoe-recovery-media-suite' ); ?></th>
							<th style="width:120px;"><?php esc_html_e( 'Ukuran Disk', 'opinikoe-recovery-media-suite' ); ?></th>
							<th><?php esc_html_e( 'Status & Lokasi Pemakaian', 'opinikoe-recovery-media-suite' ); ?></th>
							<th style="width:190px;"><?php esc_html_e( 'Aksi Manual', 'opinikoe-recovery-media-suite' ); ?></th>
						</tr>
					</thead>
					<tbody id="opinikoe-mm-results-body"></tbody>
				</table>
			</div>

			<!-- SUBTAB 2: REGENERATE THUMBNAILS -->
			<div id="opinikoe-mm-tab-regenerate" class="opinikoe-mm-tab-panel <?php echo 'regenerate' === $subtab ? 'active' : ''; ?>" <?php echo 'regenerate' !== $subtab ? 'style="display:none;"' : ''; ?>>
				<div class="opinikoe-mm-card">
					<h2><?php esc_html_e( 'Regenerate Thumbnails', 'opinikoe-recovery-media-suite' ); ?></h2>
					<p class="description">
						<?php esc_html_e( 'Buat ulang file thumbnail untuk gambar yang sudah di-upload saat Anda mengganti theme atau mengubah ukuran thumbnail di Settings → Media.', 'opinikoe-recovery-media-suite' ); ?>
					</p>

					<p>
						<label>
							<input type="checkbox" id="opinikoe-mm-regen-skip" checked />
							<?php esc_html_e( 'Skip regenerating existing correctly sized thumbnails (lebih cepat).', 'opinikoe-recovery-media-suite' ); ?>
						</label>
						<br />
						<label>
							<input type="checkbox" id="opinikoe-mm-regen-delete-old" />
							<?php esc_html_e( 'Hapus file thumbnail untuk ukuran lama yang sudah tidak terdaftar (dapat menyebabkan broken image jika URL lama masih dipakai di artikel).', 'opinikoe-recovery-media-suite' ); ?>
						</label>
					</p>

					<div class="opinikoe-mm-actions">
						<button type="button" class="button button-primary opinikoe-mm-regen-trigger" data-scope="all" data-total="<?php echo esc_attr( $total_images ); ?>">
							<?php
							printf(
								/* translators: %s: total attachment count */
								esc_html__( 'Regenerate Thumbnails Untuk Semua (%s) Gambar', 'opinikoe-recovery-media-suite' ),
								esc_html( number_format_i18n( $total_images ) )
							);
							?>
						</button>
						<button type="button" class="button button-primary opinikoe-mm-regen-trigger" data-scope="featured" data-total="<?php echo esc_attr( $total_featured ); ?>">
							<?php
							printf(
								/* translators: %s: featured images count */
								esc_html__( 'Regenerate Khusus (%s) Featured Images', 'opinikoe-recovery-media-suite' ),
								esc_html( number_format_i18n( $total_featured ) )
							);
							?>
						</button>
					</div>

					<div id="opinikoe-mm-regen-progress-wrap" class="opinikoe-mm-progress-wrap" style="display:none;">
						<div class="opinikoe-mm-progress-header">
							<span id="opinikoe-mm-regen-spinner" class="spinner is-active" style="float:none; margin:0 6px 0 0;"></span>
							<strong id="opinikoe-mm-regen-progress-text" class="opinikoe-mm-progress-text" style="margin:0;"></strong>
							<span id="opinikoe-mm-regen-pct" class="opinikoe-mm-pct-badge">0%</span>
						</div>
						<div class="opinikoe-mm-progress-bar">
							<div id="opinikoe-mm-regen-progress-fill" class="opinikoe-mm-progress-fill is-animated" style="width:0%;"></div>
						</div>
						<div id="opinikoe-mm-regen-stats" class="opinikoe-mm-summary-bar" style="margin-top:12px;">
							<div class="opinikoe-mm-stat">
								<span class="label"><?php esc_html_e( 'Diproses', 'opinikoe-recovery-media-suite' ); ?></span>
								<strong id="regen-stat-processed">0 / 0</strong>
							</div>
							<div class="opinikoe-mm-stat">
								<span class="label"><?php esc_html_e( 'Sukses (Regenerated)', 'opinikoe-recovery-media-suite' ); ?></span>
								<strong id="regen-stat-regenerated" style="color:#007017;">0</strong>
							</div>
							<div class="opinikoe-mm-stat">
								<span class="label"><?php esc_html_e( 'Dilewati (Skipped)', 'opinikoe-recovery-media-suite' ); ?></span>
								<strong id="regen-stat-skipped" style="color:#646970;">0</strong>
							</div>
							<div class="opinikoe-mm-stat">
								<span class="label"><?php esc_html_e( 'File Lama Dihapus', 'opinikoe-recovery-media-suite' ); ?></span>
								<strong id="regen-stat-deleted">0</strong>
							</div>
							<div class="opinikoe-mm-stat" style="border-right:none;">
								<span class="label"><?php esc_html_e( 'Error', 'opinikoe-recovery-media-suite' ); ?></span>
								<strong id="regen-stat-error" style="color:#d63638;">0</strong>
							</div>
						</div>
					</div>

					<div id="opinikoe-mm-regen-log" class="opinikoe-mm-status-box opinikoe-mm-regen-log" style="display:none;"></div>
				</div>

				<div class="opinikoe-mm-card">
					<h3><?php esc_html_e( 'Thumbnail Sizes Terdaftar Saat Ini', 'opinikoe-recovery-media-suite' ); ?></h3>
					<ul class="opinikoe-mm-usage-list" style="font-size:13px;">
						<?php foreach ( $reg_sizes as $sname => $sdata ) : ?>
							<li>
								<strong><?php echo esc_html( $sname ); ?></strong>:
								<?php
								echo esc_html(
									sprintf(
										'%d×%d pixels (%s)',
										(int) $sdata['width'],
										(int) $sdata['height'],
										! empty( $sdata['crop'] ) ? __( 'cropped to fit', 'opinikoe-recovery-media-suite' ) : __( 'proportionally resized', 'opinikoe-recovery-media-suite' )
									)
								);
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>

			<!-- SUBTAB 3: BACKUP & RESTORE MEDIA (PARSIAL) -->
			<div id="opinikoe-mm-tab-backup" class="opinikoe-mm-tab-panel <?php echo 'backup' === $subtab ? 'active' : ''; ?>" <?php echo 'backup' !== $subtab ? 'style="display:none;"' : ''; ?>>
				<div class="opinikoe-mm-grid">
					<div class="opinikoe-mm-card">
						<h2><?php esc_html_e( 'Buat Backup Media Parsial (ZIP + Metadata Relasi)', 'opinikoe-recovery-media-suite' ); ?></h2>
						<p class="description">
							<?php esc_html_e( 'File ZIP berisi gambar asli, thumbnail, serta manifest.json (judul, alt text, caption, ID asli, daftar post yang memakai sebagai Featured Image atau di konten) agar saat di-restore otomatis tersambung kembali.', 'opinikoe-recovery-media-suite' ); ?>
						</p>
						<p>
							<label>
								<input type="radio" name="opinikoe_mm_backup_scope" value="unused" checked />
								<?php esc_html_e( 'Hanya gambar Unused (berdasarkan hasil audit terakhir)', 'opinikoe-recovery-media-suite' ); ?>
							</label><br/>
							<label>
								<input type="radio" name="opinikoe_mm_backup_scope" value="all" />
								<?php esc_html_e( 'Semua gambar di Media Library', 'opinikoe-recovery-media-suite' ); ?>
							</label>
						</p>
						<p>
							<button type="button" id="opinikoe-mm-create-backup" class="button button-primary" <?php disabled( ! $has_zip ); ?>>
								<?php esc_html_e( 'Generate & Download Backup ZIP', 'opinikoe-recovery-media-suite' ); ?>
							</button>
						</p>
						<div id="opinikoe-mm-backup-status" class="opinikoe-mm-status-box" style="display:none;"></div>
					</div>

					<div class="opinikoe-mm-card">
						<h2><?php esc_html_e( 'Restore Media Parsial dari Backup ZIP', 'opinikoe-recovery-media-suite' ); ?></h2>
						<p class="description">
							<?php esc_html_e( 'Upload file ZIP hasil backup media suite ini. Sistem akan mengembalikan file ke path aslinya, memulihkan alt text/caption/metadata, dan otomatis menyambungkan kembali ke post/featured image pemiliknya tanpa menimpa database penuh.', 'opinikoe-recovery-media-suite' ); ?>
						</p>
						<form id="opinikoe-mm-restore-form" enctype="multipart/form-data">
							<p>
								<input type="file" id="opinikoe-mm-restore-file" name="backup_zip" accept=".zip" required <?php disabled( ! $has_zip ); ?> />
							</p>
							<p>
								<button type="submit" id="opinikoe-mm-restore-btn" class="button button-primary" <?php disabled( ! $has_zip ); ?>>
									<?php esc_html_e( 'Upload & Restore Media Sekarang', 'opinikoe-recovery-media-suite' ); ?>
								</button>
							</p>
						</form>
						<div id="opinikoe-mm-restore-status" class="opinikoe-mm-status-box" style="display:none;"></div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
