<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Plugins and themes: list, update with backup and auto-rollback,
 * activate / deactivate with health check. Needs the full WordPress.
 */
class LucMCP_Extensions {

    const KEEP_BACKUPS = 3;

    // ── List ──────────────────────────────────────────────────────────────────

    public static function list( array $args ): array {
        self::load_admin();
        if ( ! empty( $args['refresh'] ) ) {
            wp_update_plugins();
            wp_update_themes();
        }

        $type = (string) ( $args['type'] ?? 'all' );
        $out  = [];

        if ( $type !== 'themes' ) {
            $updates = get_site_transient( 'update_plugins' );
            $active  = (array) get_option( 'active_plugins', [] );
            $auto    = (array) get_site_option( 'auto_update_plugins', [] );
            foreach ( get_plugins() as $file => $p ) {
                $new = $updates->response[ $file ]->new_version ?? null;
                $out['plugins'][] = [
                    'file'        => $file,
                    'name'        => $p['Name'],
                    'version'     => $p['Version'],
                    'active'      => in_array( $file, $active, true ),
                    'update'      => $new,
                    'auto_update' => in_array( $file, $auto, true ),
                ];
            }
        }

        if ( $type !== 'plugins' ) {
            $updates = get_site_transient( 'update_themes' );
            $current = get_stylesheet();
            $parent  = get_template();
            foreach ( wp_get_themes() as $slug => $t ) {
                $out['themes'][] = [
                    'slug'    => $slug,
                    'name'    => $t->get( 'Name' ),
                    'version' => $t->get( 'Version' ),
                    'active'  => $slug === $current ? 'yes' : ( $slug === $parent ? 'parent' : 'no' ),
                    'update'  => $updates->response[ $slug ]['new_version'] ?? null,
                ];
            }
        }

        $u = LucMCP_Site::pending_updates();
        $out['summary'] = sprintf( '%d plugin update(s), %d theme update(s)%s. Last check: %s.',
            $u['plugins'], $u['themes'], $u['core'] ? ', WordPress ' . $u['core'] . ' available' : '', $u['checked_at'] ?? 'never' );
        return $out;
    }

    // ── Update ────────────────────────────────────────────────────────────────

    public static function update( array $args ): string {
        LucMCP_Tools::check_write_enabled();
        self::load_admin();
        self::require_direct_fs();

        $type  = ( $args['type'] ?? 'plugin' ) === 'theme' ? 'theme' : 'plugin';
        $items = (array) ( $args['items'] ?? [] );

        if ( $items === [ 'all' ] || ( $args['all'] ?? false ) ) {
            $t     = get_site_transient( $type === 'plugin' ? 'update_plugins' : 'update_themes' );
            $items = array_keys( (array) ( $t->response ?? [] ) );
        }
        $items = array_values( array_filter( array_map( 'strval', $items ) ) );
        if ( ! $items ) return "No {$type} updates to install.";

        $own = basename( LUCMCP_DIR ) . '/lucmcp-connector.php';
        $out = [];
        foreach ( $items as $item ) {
            if ( $type === 'plugin' && $item === $own ) {
                $out[] = "– $item: skipped (WP MCP Tunnel cannot update itself while running).";
                continue;
            }
            try {
                $out[] = '✔ ' . self::update_one( $type, $item );
            } catch ( \Throwable $e ) {
                $out[] = "✖ $item: " . $e->getMessage();
            }
        }
        LucMCP_Auth::log( 'EXT_UPDATE', [ 'type' => $type, 'items' => $items ] );
        return implode( "\n", $out );
    }

    private static function update_one( string $type, string $item ): string {
        if ( $type === 'plugin' ) {
            $all = get_plugins();
            if ( ! isset( $all[ $item ] ) ) throw new \Exception( 'not installed. Use the plugin file, e.g. akismet/akismet.php.' );
            $dir     = WP_PLUGIN_DIR . '/' . dirname( $item );
            $old_ver = $all[ $item ]['Version'];
            if ( dirname( $item ) === '.' ) throw new \Exception( 'single-file plugins are not supported.' );
        } else {
            $theme = wp_get_theme( $item );
            if ( ! $theme->exists() ) throw new \Exception( 'theme not installed.' );
            $dir     = $theme->get_stylesheet_directory();
            $old_ver = $theme->get( 'Version' );
        }

        // Skip the (possibly large) backup copy when there is nothing to install.
        $pending = get_site_transient( $type === 'plugin' ? 'update_plugins' : 'update_themes' );
        if ( empty( $pending->response[ $item ] ) ) {
            return "$item: already up to date ($old_ver). Run wpmcp_extensions_list with refresh to check again.";
        }

        $bak = self::backup_dir_copy( $type, $item, $dir, $old_ver );

        $skin     = new WP_Ajax_Upgrader_Skin();
        $upgrader = $type === 'plugin' ? new Plugin_Upgrader( $skin ) : new Theme_Upgrader( $skin );
        $result   = $upgrader->bulk_upgrade( [ $item ] );
        $res      = is_array( $result ) ? ( $result[ $item ] ?? null ) : null;

        $errors = $skin->get_errors();
        if ( is_wp_error( $res ) || ( is_wp_error( $errors ) && $errors->has_errors() ) || $res === false ) {
            $msg = is_wp_error( $res ) ? $res->get_error_message() : ( is_wp_error( $errors ) && $errors->has_errors() ? $errors->get_error_message() : 'update failed' );
            self::restore_dir( $bak, $dir );
            throw new \Exception( "$msg. Previous version restored." );
        }
        // bulk_upgrade() returns true for items without an available update.
        if ( $res === null || $res === true ) {
            self::delete_dir( $bak );
            return "$item: already up to date ($old_ver).";
        }

        wp_clean_plugins_cache( true );
        $new_ver = $type === 'plugin'
            ? ( get_plugins()[ $item ]['Version'] ?? '?' )
            : wp_get_theme( $item )->get( 'Version' );

        $health = LucMCP_Edit::health_check();
        if ( ! $health['ok'] ) {
            self::restore_dir( $bak, $dir );
            wp_clean_plugins_cache( true );
            $again = LucMCP_Edit::health_check();
            LucMCP_Auth::log( 'AUTO_ROLLBACK', [ 'item' => $item, 'reason' => $health['reason'] ] );
            throw new \Exception( "updated to $new_ver but the site broke ({$health['reason']}); rolled back to $old_ver automatically."
                . ( $again['ok'] ? ' Site is OK again.' : " Site still failing ({$again['reason']})." ) );
        }

        return "$item: $old_ver → $new_ver." . ( ! empty( $health['skipped'] ) ? " Health check skipped ({$health['reason']})." : ' Health check OK.' );
    }

    // ── Activate / deactivate ────────────────────────────────────────────────

    public static function toggle( array $args ): string {
        LucMCP_Tools::check_write_enabled();
        self::load_admin();

        $file   = (string) ( $args['plugin'] ?? '' );
        $active = ! empty( $args['active'] );
        if ( ! isset( get_plugins()[ $file ] ) ) throw new \Exception( "Plugin not installed: $file" );
        if ( $file === basename( LUCMCP_DIR ) . '/lucmcp-connector.php' ) throw new \Exception( 'WP MCP Tunnel cannot deactivate itself.' );

        $was = is_plugin_active( $file );
        if ( $was === $active ) return "$file is already " . ( $active ? 'active' : 'inactive' ) . '.';

        if ( $active ) {
            $r = activate_plugin( $file );
            if ( is_wp_error( $r ) ) throw new \Exception( $r->get_error_message() );
        } else {
            deactivate_plugins( $file );
        }

        $health = LucMCP_Edit::health_check();
        if ( ! $health['ok'] ) {
            $active ? deactivate_plugins( $file ) : activate_plugin( $file );
            throw new \Exception( "Site broke after " . ( $active ? 'activating' : 'deactivating' ) . " $file ({$health['reason']}); change reverted." );
        }

        LucMCP_Auth::log( $active ? 'PLUGIN_ON' : 'PLUGIN_OFF', [ 'plugin' => $file ] );
        return "$file " . ( $active ? 'activated' : 'deactivated' ) . '. ' . ( ! empty( $health['skipped'] ) ? "Health check skipped ({$health['reason']})." : 'Health check OK.' );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static function load_admin(): void {
        foreach ( [ 'plugin.php', 'theme.php', 'file.php', 'misc.php', 'update.php', 'class-wp-upgrader.php' ] as $f ) {
            require_once ABSPATH . 'wp-admin/includes/' . $f;
        }
    }

    private static function require_direct_fs(): void {
        if ( get_filesystem_method() !== 'direct' ) {
            throw new \Exception( 'WordPress cannot write files directly on this host (FTP credentials needed). Update from wp-admin instead.' );
        }
        WP_Filesystem();
    }

    /** Copy the extension folder into the backup area; keep the last few per item. */
    private static function backup_dir_copy( string $type, string $item, string $src, string $ver ): string {
        $slug = preg_replace( '/[^A-Za-z0-9._-]/', '_', $type === 'plugin' ? dirname( $item ) : $item );
        $base = LucMCP_Tools::backup_dir() . '/extensions';
        $dest = "$base/$type-$slug-$ver-" . date( 'Ymd-His' );
        if ( ! self::copy_dir( $src, $dest ) ) {
            self::delete_dir( $dest );
            throw new \Exception( 'backup failed (disk space or permissions); nothing was changed.' );
        }

        $old = glob( "$base/$type-$slug-*", GLOB_ONLYDIR ) ?: [];
        sort( $old );
        foreach ( array_slice( $old, 0, max( 0, count( $old ) - self::KEEP_BACKUPS ) ) as $o ) {
            self::delete_dir( $o );
        }
        return $dest;
    }

    private static function restore_dir( string $bak, string $dir ): void {
        self::delete_dir( $dir );
        self::copy_dir( $bak, $dir );
        if ( function_exists( 'opcache_reset' ) ) @opcache_reset();
    }

    private static function copy_dir( string $src, string $dst ): bool {
        if ( ! is_dir( $src ) ) return false;
        if ( ! is_dir( $dst ) && ! wp_mkdir_p( $dst ) ) return false;
        $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
        foreach ( $it as $f ) {
            $target = $dst . '/' . substr( $f->getPathname(), strlen( $src ) + 1 );
            if ( $f->isDir() ) {
                if ( ! is_dir( $target ) && ! @mkdir( $target, 0755, true ) ) return false;
            } elseif ( ! @copy( $f->getPathname(), $target ) ) {
                return false;
            }
        }
        return true;
    }

    private static function delete_dir( string $dir ): void {
        if ( ! is_dir( $dir ) ) return;
        $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $it as $f ) {
            $f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
        }
        @rmdir( $dir );
    }
}
