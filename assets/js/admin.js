(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var copyBtn = document.getElementById('odr-copy-redirect-uri');
        if (copyBtn) {
            copyBtn.addEventListener('click', function () {
                var uri = copyBtn.getAttribute('data-uri') || '';
                if (!uri) {
                    return;
                }
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(uri).then(function () {
                        var orig = copyBtn.textContent;
                        copyBtn.textContent = 'Copied!';
                        setTimeout(function () {
                            copyBtn.textContent = orig;
                        }, 1800);
                    });
                } else {
                    window.prompt('Copy Redirect URI:', uri);
                }
            });
        }

        var jsonFile = document.getElementById('odr-json-file');
        var cidInput = document.getElementById('odr-google-client-id');
        var secInput = document.getElementById('odr-google-client-secret');
        if (jsonFile && window.FileReader) {
            jsonFile.addEventListener('change', function () {
                var file = jsonFile.files && jsonFile.files[0];
                if (!file) {
                    return;
                }
                var reader = new FileReader();
                reader.onload = function (e) {
                    try {
                        var data = JSON.parse(String(e.target.result || ''));
                        var node = data.web || data.installed || data;
                        if (node && node.client_id && cidInput) {
                            cidInput.value = node.client_id;
                        }
                        if (node && node.client_secret && secInput) {
                            secInput.value = node.client_secret;
                        }
                    } catch (err) {
                        // Server-side parser will report detailed validation error on submit.
                    }
                };
                reader.readAsText(file);
            });
        }
    });
})();

/* === Media Auditor & Backup Scripts === */
(function ($) {
	'use strict';

	const state = {
		items: [],
		totalImages: 0,
		offset: 0,
		batchSize: 25,
		scanning: false
	};

	function formatBytes(bytes) {
		if (!bytes || bytes <= 0) return '0 B';
		const units = ['B', 'KB', 'MB', 'GB'];
		let i = 0;
		let val = bytes;
		while (val >= 1024 && i < units.length - 1) {
			val /= 1024;
			i++;
		}
		return val.toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
	}

	function escHtml(str) {
		if (str == null) return '';
		return String(str).replace(/[&<>"']/g, function (m) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
		});
	}

	// Tabs.
	$('.opinikoe-mm-tabs .nav-tab').on('click', function (e) {
		e.preventDefault();
		const target = $(this).data('tab');
		$('.opinikoe-mm-tabs .nav-tab').removeClass('nav-tab-active');
		$(this).addClass('nav-tab-active');
		$('.opinikoe-mm-tab-panel').hide();
		$('#opinikoe-mm-tab-' + target).show();
	});

	// Start Audit.
	$('#opinikoe-mm-start-scan').on('click', function () {
		if (state.scanning) return;

		state.scanning = true;
		state.items = [];
		state.offset = 0;

		$('#opinikoe-mm-start-scan').prop('disabled', true);
		$('#opinikoe-mm-export-csv').prop('disabled', true);
		$('#opinikoe-mm-progress-wrap').show();
		$('#opinikoe-mm-progress-fill').css('width', '5%');
		$('#opinikoe-mm-progress-text').text(opinikoeMM.i18n.scanningIndex);
		$('#opinikoe-mm-results-body').empty();

		$.post(opinikoeMM.ajaxUrl, {
			action: 'opinikoe_mm_build_index',
			nonce: opinikoeMM.nonce
		})
			.done(function (res) {
				if (!res || !res.success) {
					finishScan(res && res.data && res.data.message ? res.data.message : opinikoeMM.i18n.errorGeneric);
					return;
				}
				state.totalImages = res.data.total_images || 0;
				$('#opinikoe-mm-total-count').text(state.totalImages);
				if (state.totalImages === 0) {
					finishScan(opinikoeMM.i18n.scanDone);
					return;
				}
				runBatch();
			})
			.fail(function () {
				finishScan(opinikoeMM.i18n.errorGeneric);
			});
	});

	function runBatch() {
		$.post(opinikoeMM.ajaxUrl, {
			action: 'opinikoe_mm_scan_batch',
			nonce: opinikoeMM.nonce,
			offset: state.offset,
			limit: state.batchSize
		})
			.done(function (res) {
				if (!res || !res.success) {
					finishScan(res && res.data && res.data.message ? res.data.message : opinikoeMM.i18n.errorGeneric);
					return;
				}

				const batch = res.data.items || [];
				if (batch.length > 0) {
					state.items = state.items.concat(batch);
					state.offset += batch.length;
				}

				const pct = Math.min(100, Math.round((state.offset / Math.max(1, state.totalImages)) * 100));
				$('#opinikoe-mm-progress-fill').css('width', pct + '%');
				$('#opinikoe-mm-progress-text').text(
					opinikoeMM.i18n.scanningBatch + ' ' + state.offset + ' / ' + state.totalImages + ' (' + pct + '%)'
				);

				renderSummaryAndTable();

				if (batch.length === state.batchSize && state.offset < state.totalImages) {
					runBatch();
				} else {
					finishScan(opinikoeMM.i18n.scanDone);
				}
			})
			.fail(function () {
				finishScan(opinikoeMM.i18n.errorGeneric);
			});
	}

	function finishScan(message) {
		state.scanning = false;
		$('#opinikoe-mm-start-scan').prop('disabled', false);
		$('#opinikoe-mm-export-csv').prop('disabled', state.items.length === 0);
		$('#opinikoe-mm-progress-fill').css('width', '100%');
		$('#opinikoe-mm-progress-text').text(message);
		renderSummaryAndTable();
	}

	function renderSummaryAndTable() {
		const unusedItems = state.items.filter(function (it) { return !it.used; });
		const unusedBytes = unusedItems.reduce(function (acc, it) { return acc + (it.size_bytes || 0); }, 0);

		$('#stat-scanned').text(state.items.length);
		$('#stat-unused').text(unusedItems.length);
		$('#stat-unused-size').text(formatBytes(unusedBytes));
		$('#opinikoe-mm-summary-bar').show();
		$('#opinikoe-mm-results-table').show();

		const filter = $('#opinikoe-mm-filter').val();
		const filtered = state.items.filter(function (it) {
			if (filter === 'unused') return !it.used;
			if (filter === 'used') return it.used;
			return true;
		});

		const $tbody = $('#opinikoe-mm-results-body').empty();
		if (filtered.length === 0) {
			$tbody.append('<tr><td colspan="6">Tidak ada item untuk filter ini.</td></tr>');
			return;
		}

		filtered.forEach(function (item) {
			const badge = item.used
				? '<span class="opinikoe-mm-badge opinikoe-mm-badge-used">Terpakai</span>'
				: '<span class="opinikoe-mm-badge opinikoe-mm-badge-unused">Tidak Terpakai</span>';

			let usageHtml = '';
			if (item.usages && item.usages.length > 0) {
				usageHtml = '<ul class="opinikoe-mm-usage-list">' +
					item.usages.map(function (u) { return '<li>' + escHtml(u) + '</li>'; }).join('') +
					'</ul>';
			}

			const thumb = item.thumb_url
				? '<img class="opinikoe-mm-thumb" src="' + escHtml(item.thumb_url) + '" alt="" loading="lazy" />'
				: '<div class="opinikoe-mm-thumb"></div>';

			const rowHtml =
				'<tr data-id="' + item.id + '">' +
				'<th scope="row" class="check-column"><input type="checkbox" class="opinikoe-mm-row-cb" value="' + item.id + '" /></th>' +
				'<td>' + thumb + '</td>' +
				'<td><strong>' + escHtml(item.title) + '</strong><br/><code>' + escHtml(item.file) + '</code><br/><small>ID: ' + item.id + ' &bull; ' + escHtml(item.date) + '</small></td>' +
				'<td>' + escHtml(item.size_human) + '</td>' +
				'<td>' + badge + usageHtml + '</td>' +
				'<td>' +
				'<a class="button button-small" href="' + escHtml(item.edit_url || '#') + '" target="_blank" rel="noopener noreferrer">Edit</a> ' +
				'<button type="button" class="button button-small button-link-delete opinikoe-mm-delete-btn" data-id="' + item.id + '">Hapus</button>' +
				'</td>' +
				'</tr>';

			$tbody.append(rowHtml);
		});
	}

	$('#opinikoe-mm-filter').on('change', renderSummaryAndTable);

	$('#opinikoe-mm-select-all').on('change', function () {
		$('.opinikoe-mm-row-cb').prop('checked', $(this).is(':checked'));
	});

	// Manual Delete Single.
	$(document).on('click', '.opinikoe-mm-delete-btn', function () {
		const id = parseInt($(this).data('id'), 10);
		if (!id || !window.confirm(opinikoeMM.i18n.confirmDelete)) {
			return;
		}
		const $btn = $(this).prop('disabled', true);
		$.post(opinikoeMM.ajaxUrl, {
			action: 'opinikoe_mm_delete_single',
			nonce: opinikoeMM.nonce,
			attachment_id: id
		})
			.done(function (res) {
				if (res && res.success) {
					state.items = state.items.filter(function (it) { return it.id !== id; });
					renderSummaryAndTable();
				} else {
					alert(res && res.data && res.data.message ? res.data.message : opinikoeMM.i18n.errorGeneric);
					$btn.prop('disabled', false);
				}
			})
			.fail(function () {
				alert(opinikoeMM.i18n.errorGeneric);
				$btn.prop('disabled', false);
			});
	});

	// Export CSV.
	$('#opinikoe-mm-export-csv').on('click', function () {
		if (!state.items.length) return;
		const rows = [['ID', 'Title', 'File', 'SizeBytes', 'SizeHuman', 'Date', 'Status', 'Usages']];
		state.items.forEach(function (it) {
			rows.push([
				it.id,
				'"' + String(it.title || '').replace(/"/g, '""') + '"',
				'"' + String(it.file || '').replace(/"/g, '""') + '"',
				it.size_bytes,
				'"' + String(it.size_human || '') + '"',
				'"' + String(it.date || '') + '"',
				it.used ? 'Used' : 'Unused',
				'"' + (it.usages || []).join('; ').replace(/"/g, '""') + '"'
			]);
		});
		const csv = rows.map(function (r) { return r.join(','); }).join('\n');
		const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
		const url = URL.createObjectURL(blob);
		const a = document.createElement('a');
		a.href = url;
		a.download = 'opinikoe-media-audit.csv';
		document.body.appendChild(a);
		a.click();
		document.body.removeChild(a);
		URL.revokeObjectURL(url);
	});

	// Backup Selected from Audit Table.
	$('#opinikoe-mm-backup-selected').on('click', function () {
		const ids = $('.opinikoe-mm-row-cb:checked').map(function () {
			return parseInt($(this).val(), 10);
		}).get();

		if (!ids.length) {
			alert(opinikoeMM.i18n.noSelection);
			return;
		}
		triggerBackup('selected', ids, $(this), null);
	});

	// Backup from Tab 2.
	$('#opinikoe-mm-create-backup').on('click', function () {
		const scope = $('input[name="opinikoe_mm_backup_scope"]:checked').val() || 'unused';
		triggerBackup(scope, [], $(this), $('#opinikoe-mm-backup-status'));
	});

	function triggerBackup(scope, ids, $btn, $statusBox) {
		$btn.prop('disabled', true);
		if ($statusBox) {
			$statusBox.removeClass('is-error is-success').text('Membuat file ZIP backup...').show();
		}

		$.post(opinikoeMM.ajaxUrl, {
			action: 'opinikoe_mm_create_backup',
			nonce: opinikoeMM.nonce,
			scope: scope,
			ids: ids
		})
			.done(function (res) {
				$btn.prop('disabled', false);
				if (res && res.success) {
					const d = res.data;
					if ($statusBox) {
						$statusBox.addClass('is-success').html(
							'Backup siap: <strong>' + escHtml(d.filename) + '</strong> (' + d.count + ' gambar, ' + escHtml(d.size_human) + '). ' +
							'<a href="' + escHtml(d.download_url) + '">Download lagi jika belum otomatis</a>'
						);
					}
					window.location.href = d.download_url;
				} else {
					const msg = res && res.data && res.data.message ? res.data.message : opinikoeMM.i18n.errorGeneric;
					if ($statusBox) {
						$statusBox.addClass('is-error').text(msg);
					} else {
						alert(msg);
					}
				}
			})
			.fail(function () {
				$btn.prop('disabled', false);
				if ($statusBox) {
					$statusBox.addClass('is-error').text(opinikoeMM.i18n.errorGeneric);
				} else {
					alert(opinikoeMM.i18n.errorGeneric);
				}
			});
	}

	// Restore ZIP.
	$('#opinikoe-mm-restore-form').on('submit', function (e) {
		e.preventDefault();
		const fileInput = $('#opinikoe-mm-restore-file')[0];
		if (!fileInput.files.length) return;
		if (!window.confirm(opinikoeMM.i18n.confirmRestore)) return;

		const fd = new FormData();
		fd.append('action', 'opinikoe_mm_restore_backup');
		fd.append('nonce', opinikoeMM.nonce);
		fd.append('backup_zip', fileInput.files[0]);

		const $btn = $('#opinikoe-mm-restore-btn').prop('disabled', true);
		const $box = $('#opinikoe-mm-restore-status').removeClass('is-error is-success').text('Mengupload & memulihkan media + relasi...').show();

		$.ajax({
			url: opinikoeMM.ajaxUrl,
			type: 'POST',
			data: fd,
			processData: false,
			contentType: false
		})
			.done(function (res) {
				$btn.prop('disabled', false);
				if (res && res.success) {
					const s = res.data;
					$box.addClass('is-success').html(
						'<strong>Restore Selesai!</strong><br/>' +
						'Media dipulihkan: <strong>' + s.restored_count + '</strong> | ' +
						'File ditulis: <strong>' + s.files_written + '</strong><br/>' +
						'ID Asli dipertahankan: <strong>' + s.id_preserved + '</strong> | ' +
						'ID di-remap: <strong>' + s.id_remapped + '</strong> | ' +
						'Relasi post/option tersambung kembali: <strong>' + s.relations_reconnected + '</strong>'
					);
				} else {
					$box.addClass('is-error').text(res && res.data && res.data.message ? res.data.message : opinikoeMM.i18n.errorGeneric);
				}
			})
			.fail(function () {
				$btn.prop('disabled', false);
				$box.addClass('is-error').text(opinikoeMM.i18n.errorGeneric);
			});
	});

	// Regenerate Thumbnails (All / Featured / Selected).
	const regenState = {
		running: false,
		scope: 'all',
		total: 0,
		offset: 0,
		batchSize: 5,
		selectedIds: [],
		counts: { regenerated: 0, skipped: 0, deleted: 0, error: 0 }
	};

	$(document).on('click', '.opinikoe-mm-regen-trigger', function () {
		if (regenState.running) return;
		const total = parseInt($(this).data('total'), 10) || 0;
		if (total === 0) {
			alert('Tidak ada gambar untuk diproses.');
			return;
		}
		startRegen($(this).data('scope'), total, []);
	});

	$(document).on('click', '#opinikoe-mm-regen-selected', function () {
		if (regenState.running) return;
		const ids = $('.opinikoe-mm-row-cb:checked').map(function () {
			return parseInt($(this).val(), 10);
		}).get();

		if (!ids.length) {
			alert(opinikoeMM.i18n.noSelection);
			return;
		}

		// Switch to Regenerate tab to show live progress.
		$('.opinikoe-mm-tabs .nav-tab[data-tab="regenerate"]').trigger('click');
		startRegen('selected', ids.length, ids);
	});

	function updateRegenStats() {
		$('#regen-stat-processed').text(regenState.offset + ' / ' + regenState.total);
		$('#regen-stat-regenerated').text(regenState.counts.regenerated);
		$('#regen-stat-skipped').text(regenState.counts.skipped);
		$('#regen-stat-deleted').text(regenState.counts.deleted);
		$('#regen-stat-error').text(regenState.counts.error);
	}

	function startRegen(scope, total, selectedIds) {
		regenState.running = true;
		regenState.scope = scope;
		regenState.total = total;
		regenState.offset = 0;
		regenState.selectedIds = selectedIds;
		regenState.counts = { regenerated: 0, skipped: 0, deleted: 0, error: 0 };

		$('.opinikoe-mm-regen-trigger').prop('disabled', true);
		$('#opinikoe-mm-regen-progress-wrap').show();
		$('#opinikoe-mm-regen-spinner').addClass('is-active').show();
		$('#opinikoe-mm-regen-progress-fill').addClass('is-animated').css('width', '0%');
		$('#opinikoe-mm-regen-pct').text('0%');
		$('#opinikoe-mm-regen-progress-text').text(opinikoeMM.i18n.regenRunning);
		$('#opinikoe-mm-regen-log').removeClass('is-error is-success').empty().show();
		updateRegenStats();

		runRegenBatch();
	}

	function runRegenBatch() {
		const payload = {
			action: 'opinikoe_mm_regen_batch',
			nonce: opinikoeMM.nonce,
			scope: regenState.scope,
			offset: regenState.offset,
			limit: regenState.batchSize,
			skip_existing: $('#opinikoe-mm-regen-skip').is(':checked') ? '1' : '0',
			delete_unregistered: $('#opinikoe-mm-regen-delete-old').is(':checked') ? '1' : '0'
		};

		if (regenState.scope === 'selected') {
			payload.ids = regenState.selectedIds.slice(regenState.offset, regenState.offset + regenState.batchSize);
		}

		$.ajax({
			url: opinikoeMM.ajaxUrl,
			type: 'POST',
			data: payload,
			cache: false
		})
			.done(function (res) {
				if (!res || !res.success) {
					finishRegen(res && res.data && res.data.message ? res.data.message : opinikoeMM.i18n.errorGeneric, true);
					return;
				}

				const items = res.data.items || [];
				items.forEach(function (it) {
					let badge = '';
					let detail = '';
					if (it.status === 'error') {
						regenState.counts.error++;
						badge = '<span class="opinikoe-mm-badge opinikoe-mm-badge-unused">ERROR</span>';
						detail = escHtml(it.error);
					} else if (it.status === 'skipped') {
						regenState.counts.skipped++;
						badge = '<span class="opinikoe-mm-badge" style="background:#f0f0f1;color:#50575e;border:1px solid #dcdcde;">SKIPPED</span>';
						detail = 'Ukuran thumbnail sudah sesuai';
					} else {
						regenState.counts.regenerated++;
						badge = '<span class="opinikoe-mm-badge opinikoe-mm-badge-used">SUKSES</span>';
						detail = it.generated_count + ' ukuran dibuat';
						if (it.deleted_files > 0) {
							regenState.counts.deleted += it.deleted_files;
							detail += ' &bull; ' + it.deleted_files + ' file lama dihapus';
						}
					}
					$('#opinikoe-mm-regen-log').prepend(
						'<div class="opinikoe-mm-log-row">' +
						badge +
						'<strong>#' + it.id + '</strong> ' +
						'<span>' + escHtml(it.title || '') + '</span> ' +
						'<small style="margin-left:auto;color:#50575e;">' + detail + '</small>' +
						'</div>'
					);
				});

				regenState.offset += items.length;
				const pct = Math.min(100, Math.round((regenState.offset / Math.max(1, regenState.total)) * 100));
				$('#opinikoe-mm-regen-progress-fill').css('width', pct + '%');
				$('#opinikoe-mm-regen-pct').text(pct + '%');
				$('#opinikoe-mm-regen-progress-text').text(
					opinikoeMM.i18n.regenRunning + ' (' + regenState.offset + ' / ' + regenState.total + ')'
				);
				updateRegenStats();

				if (items.length > 0 && regenState.offset < regenState.total) {
					runRegenBatch();
				} else {
					finishRegen(opinikoeMM.i18n.regenDone, false);
				}
			})
			.fail(function (xhr) {
				finishRegen(opinikoeMM.i18n.errorGeneric + ' (HTTP ' + (xhr.status || 0) + ')', true);
			});
	}

	function finishRegen(msg, isErr) {
		regenState.running = false;
		$('.opinikoe-mm-regen-trigger').prop('disabled', false);
		$('#opinikoe-mm-regen-spinner').removeClass('is-active').hide();
		$('#opinikoe-mm-regen-progress-fill').removeClass('is-animated').css('width', '100%');
		$('#opinikoe-mm-regen-pct').text('100%');
		$('#opinikoe-mm-regen-progress-text').text(msg);
		$('#opinikoe-mm-regen-log').addClass(isErr ? 'is-error' : 'is-success');
	}
})(jQuery);
