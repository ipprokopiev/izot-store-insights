<?php
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../../includes/class-si-app.php';
function get_current_user_id() { return 1; }
function get_user_meta() { return $GLOBALS['countries']; }
function add_filter( $hook, $fn, $priority, $count ) { $GLOBALS['filter'] = $fn; }
function remove_filter( $hook, $fn, $priority ) { unset( $GLOBALS['filter'] ); }
function wc_get_orders( $args ) {
    global $filter, $calls, $fail;
    ++$calls;
    if ( $fail ) throw new RuntimeException();
    return $filter ? $filter( array( 'paged' => $args['paged'] ), $args ) : $args;
}
$calls = 0;
$args = array( 'limit' => 25, 'paged' => 20 );
$countries = array( 'BG', 'RO', '--' );
$result = SI_App::orders( $args );
assert( 1 === $calls && 20 === $result['paged'] );
assert( array( 'BG', 'RO' ) === $result['meta_query'][1]['value'] );
assert( !isset( $filter ) );
$fail = true;
try { SI_App::orders( $args ); } catch ( RuntimeException $e ) {}
assert( !isset( $filter ) );
$fail = false;
$countries = array( '--' );
assert( array() === SI_App::orders( $args ) );
$countries = array( 'BG' );
assert( 'BG' === SI_App::orders( $args )['billing_country'] );
$countries = array();
assert( $args === SI_App::orders( $args ) );
echo "Order tests passed\n";
