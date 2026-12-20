<?php
// Run with php -d zend.assertions=1 and SQLite3 enabled.
define( 'ABSPATH', __DIR__ );
define( 'SI_VERSION', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 1 );
require __DIR__ . '/../../includes/class-si-app.php';
class SI_Cache { const GEN = 'gen'; }
class WidgetStorage { public static $hpos; static function custom_orders_table_usage_is_enabled(){ return self::$hpos; } }
class_alias( 'WidgetStorage', 'Automattic\WooCommerce\Utilities\OrderUtil' );
function wp_timezone(){ return new DateTimeZone('Europe/Sofia'); }
function get_current_user_id(){ return 1; }
function get_user_meta(){ return ['BG']; }
function get_user_locale(){ return 'bg_BG'; }
function get_option(){ return '1'; }
function get_woocommerce_currency(){ return 'EUR'; }
function wp_json_encode($v){ return json_encode($v); }
function get_transient(){ return false; }
function set_transient(){}
function wc_price($n){ return (string)$n; }
function wp_strip_all_tags($v){ return $v; }
$wpdb = new class {
    public $db;
    public $prefix = '', $posts = 'posts', $postmeta = 'postmeta';
    function prepare($sql, $args ) {
        $stmt = $this->db->prepare(str_replace('%s','?',$sql));
        foreach ($args as $i=>$arg) $stmt->bindValue($i+1,$arg,SQLITE3_TEXT);
        return $stmt;
    }
    function get_row($stmt){ return $stmt->execute()->fetchArray(SQLITE3_ASSOC); }
};
$db = $wpdb->db = new SQLite3(':memory:');
$db->enableExceptions(true);
$db->createFunction('GREATEST', 'max', 2);
$db->exec("CREATE TABLE wc_orders(id, parent_order_id, type, status, date_created_gmt, total_amount);
INSERT INTO wc_orders VALUES
(1,0,'shop_order','wc-processing','2026-03-02 07:00:00',100),
(2,0,'shop_order','wc-on-hold','2025-12-31 22:00:00',50),
(3,0,'shop_order','wc-completed','2025-12-31 21:59:59',400),
(4,0,'shop_order','wc-cancelled','2026-03-02 06:00:00',300),
(5,1,'shop_order_refund','wc-completed','2026-03-02 08:00:00',-20),
(6,0,'shop_order','wc-completed','2026-03-02 09:00:00',600);
CREATE TABLE wc_order_addresses AS SELECT id AS order_id,'billing' AS address_type,CASE WHEN id=6 THEN 'RO' ELSE 'BG' END AS country FROM wc_orders;
CREATE TABLE posts AS SELECT id,parent_order_id AS post_parent,type AS post_type,status AS post_status,date_created_gmt AS post_date_gmt FROM wc_orders;
CREATE TABLE postmeta AS SELECT id AS post_id,CASE WHEN id=5 THEN '_refund_amount' ELSE '_order_total' END AS meta_key, ABS(total_amount) AS meta_value FROM wc_orders
UNION ALL SELECT order_id,'_billing_country',country FROM wc_order_addresses;");
$method = new ReflectionMethod('SI_App','widget_totals');
$method->setAccessible(true);
foreach ([true,false] as $hpos) {
    WidgetStorage::$hpos = $hpos;
    $result = $method->invoke(null,'today,month,year,invalid',['period'=>'7'],strtotime('2026-03-02 10:00 UTC'));
    assert(count($result)===3);
    assert($result['year']===['orders'=>2,'revenue'=>'130','avg'=>'65']);
    assert($result['today']['orders']===1 && $result['today']['revenue']==='80');
    assert($result['month']===$result['today']);
}
echo "Widget totals passed\n";
