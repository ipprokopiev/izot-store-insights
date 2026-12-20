<?php
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../../includes/class-si-graphs.php';
class WP_REST_Request {
    public $data;
    public function get_json_params() { return $this->data; }
}
class WP_Error {}
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id() { return $GLOBALS['user']; }
function get_user_option( $key ) { return $GLOBALS['options'][get_current_user_id()][$key] ?? false; }
function update_user_option( $id, $key, $value ) {
    $GLOBALS['options'][$id][$key] = $value;
    return true;
}
$user = 1;
$request = new WP_REST_Request();
$request->data = array( 'style'=>'area', 'views'=>[0,1], 'sales'=>[0], 'summary'=>[], 'traffic'=>[1,2], 'audience'=>[0], 'funnel'=>[1], 'seo'=>[0] );
$expected = $request->data;
assert( SI_Graphs::save_preferences( $request ) === $expected );
assert( SI_Graphs::preferences() === $expected );
$user = 2;
assert( SI_Graphs::preferences() === null );
$user = 1;
foreach ( array( 'views'=>[], 'style'=>'x', 'seo'=>[2], 'sales'=>['0'] ) as $key=>$bad ) {
    $request->data = array( $key=>$bad ) + $expected;
    assert( SI_Graphs::save_preferences( $request ) instanceof WP_Error );
    assert( SI_Graphs::preferences() === $expected );
}
echo "Profile tests passed\n";
