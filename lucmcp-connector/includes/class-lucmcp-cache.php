<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Cache flushing (needs the full WordPress). */
class LucMCP_Cache {

    public static function flush( array $args ): string {
        $targets = array_map( 'strval', (array) ( $args['targets'] ?? [ 'all' ] ) );
        $all     = in_array( 'all', $targets, true ) || ! $targets;
        $want    = function ( $t ) use ( $all, $targets ) { return $all || in_array( $t, $targets, true ); };
        $out     = [];

        if ( $want( 'opcache' ) ) {
            $out[] = function_exists( 'opcache_reset' ) && @opcache_reset()
                ? 'OPcache: cleared'
                : 'OPcache: not available';
        }

        if ( $want( 'litespeed' ) ) {
            if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) {
                do_action( 'litespeed_purge_all' );
                $out[] = 'LiteSpeed Cache: purged';
            } else {
                $out[] = 'LiteSpeed Cache: plugin not active';
            }
        }

        if ( $want( 'elementor' ) ) {
            if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
                \Elementor\Plugin::$instance->files_manager->clear_cache();
                $out[] = 'Elementor CSS: regenerated on next view';
            } else {
                $out[] = 'Elementor: not active';
            }
        }

        if ( $want( 'object' ) ) {
            $out[] = function_exists( 'wp_cache_flush' ) && wp_cache_flush()
                ? 'Object cache: flushed'
                : 'Object cache: not flushed';
        }

        LucMCP_Auth::log( 'CACHE_FLUSH', [ 'targets' => $targets ] );
        return implode( "\n", $out );
    }
}
