# Changelog

## 2.0.0 — Opinikoe Disaster Recovery
Rebuilt and perfected via Reverse Engineering Analysis (REA) of `wp-disaster-recovery` v1.3.1:

### Bug Fixes & Reliability
- **Fixed composite primary key data loss** in `dump_database()` (e.g., `wp_term_relationships`) by using keyset pagination only on single-column PKs and deterministic `ORDER BY` + `LIMIT/OFFSET` otherwise.
- **Fixed chunk-boundary comment bug** in `execute_sql_stream()` where `--` or `/*` split across 1 MiB `fread` boundaries could be misparsed.
- **Fixed orphaned `.sha256` sidecar files** on backup deletion (`ODR_Storage_Local::delete_backup()`).
- **Fixed cloud restore double-download**: cloud archives are now downloaded once to `.staging/`, validated via the shared `ODR_Restore::validate_archive_file()`, and reused during execution.
- **Fixed cloud path-traversal gap**: cloud archives now undergo the exact same Zip-Slip, NUL-byte, and Windows drive-prefix validation as local archives.
- **Fixed hardcoded `wdr-` Drive query**: Drive listing now queries `.wbr` files cleanly.
- **Eliminated redundant OAuth token refreshes** by caching short-lived access tokens in a transient.

### New Features & Security Hardening
- **Domain Migration Mode**: Serialized-aware URL search & replace and automatic table prefix remapping.
- **Scheduled Backups & Retention**: WP-Cron (`hourly`, `twicedaily`, `daily`, `weekly`) with automatic local & cloud pruning.
- **Backup Scopes & Exclusions**: Full, DB-only, and Files-only modes with configurable exclusion patterns.
- **At-Rest Credential Encryption**: Google OAuth `client_secret` and `refresh_token` are encrypted with AES-256-CBC + HMAC-SHA256 using WordPress salts.
- **Repository Hardening**: `.htaccess` (Apache 2.2/2.4), `web.config` (IIS), and `index.php` in `odr-backups/` and `.staging/`.
- **Activity & Audit Log** + **Tabbed Admin UI** + **WP-CLI (`wp odr ...`)**.
