<?php
define('ABSPATH', __DIR__);
require __DIR__.'/../../includes/class-si-app-api.php';
class SI_App {
    static $filter = '';
    static function cc_sql($column){return self::$filter ? " AND $column='BG'" : '';}
}
class SI_Sales {
    static $modern=true;
    static function hpos(){return self::$modern;}
    static function statuses(){return ['processing','completed'];}
}
class SI_Install {static function tables(){return ['events'=>'events','pageviews'=>'hits','sessions'=>'sessions'];}}
class WP_REST_Request {
    public $data = ['ids'=>'1,2,3','from'=>'2026-02-01','to'=>'2026-02-01'];
    function get_param($k){return $this->data[$k]??null;}
}
class WP_Error {}
function wp_parse_id_list($ids){return explode(',',$ids);}
function wp_timezone(){return new DateTimeZone('Europe/Sofia');}
function wc_get_product($id){
    return new class($id){
        private $id;
        function __construct($id){$this->id=(int)$id;}
        function get_id(){return $this->id;}
        function is_type($t){return false;}
        function get_status(){return 'publish';}
        function get_name(){return 'Product '.$this->id;}
        function get_sku(){return '';}
    };
}
$wpdb=new class {
    public $prefix='', $db, $last_error='';
    function prepare($sql,$args){
        $q=$this->db->prepare(str_replace(['%d','%s'],'?',$sql));
        foreach($args as $i=>$arg)$q->bindValue($i+1,$arg);
        return $q;
    }
    function get_results($stmt){
        $r=$stmt->execute(); $rows=[];
        while($row=$r->fetchArray(SQLITE3_ASSOC))$rows[]=(object)$row;
        return $rows;
    }
};
$db=$wpdb->db=new SQLite3(':memory:');
$db->enableExceptions(true);
$db->exec("CREATE TABLE hits(id INTEGER PRIMARY KEY,object_id,session_id,page_type,path,created_at);
CREATE TABLE sessions(session_id,medium,landing_page,country);
INSERT INTO sessions VALUES (1,'organic','a','BG'),(2,'cpc','b','BG'),(3,'organic','b','RO'),(4,'organic','a','BG');
INSERT INTO hits VALUES
(1,1,1,'product','a','2026-01-31 22:00:00'),
(2,1,1,'product','a','2026-02-01 09:00:00'),
(3,2,1,'product','b','2026-02-01 10:00:00'),
(4,2,2,'product','b','2026-02-01 10:00:00'),
(5,2,3,'product','b','2026-02-01 21:59:59'),
(6,1,4,'product','a','2026-01-31 21:59:59'),
(7,1,4,'product','a','2026-02-01 11:00:00'),
(8,1,4,'product','a','2026-02-01 22:00:00')");
$db->exec("CREATE TABLE events(object_id,type,created_at,session_id,qty);
INSERT INTO events VALUES (1,'cart','2026-02-01 10:00:00',1,3),(1,'cart','2026-02-01 11:00:00',1,1),
(2,'cart','2026-02-01 10:00:00',3,2),(2,'cart','2026-02-01 11:00:00',99,1),
(3,'cart','2026-02-01 22:00:00',1,1),(3,'error','2026-02-01 10:00:00',1,1);
CREATE TABLE wc_orders(id,type,date_created_gmt,status);
INSERT INTO wc_orders VALUES (1,'shop_order','2026-02-01 09:00:00','wc-processing'),
(2,'shop_order','2026-02-01 10:00:00','wc-completed'),(3,'shop_order','2026-02-01 11:00:00','wc-cancelled'),
(4,'shop_order','2026-02-01 22:00:00','wc-processing');
CREATE TABLE wc_order_addresses(order_id,address_type,country);
INSERT INTO wc_order_addresses VALUES (1,'billing','BG'),(2,'billing','RO');
CREATE TABLE posts AS SELECT id,type AS post_type,date_created_gmt AS post_date_gmt,status AS post_status FROM wc_orders;
CREATE TABLE postmeta AS SELECT order_id AS post_id,'_billing_country' AS meta_key,country AS meta_value FROM wc_order_addresses;
CREATE TABLE woocommerce_order_items(order_item_id,order_id,order_item_type);
INSERT INTO woocommerce_order_items VALUES (1,1,'line_item'),(2,1,'line_item'),(3,1,'line_item'),(4,2,'line_item'),(5,3,'line_item'),(6,4,'line_item');
CREATE TABLE woocommerce_order_itemmeta(order_item_id,meta_key,meta_value TEXT);
INSERT INTO woocommerce_order_itemmeta VALUES (1,'_product_id','1'),(2,'_product_id','1'),(3,'_product_id','2'),(4,'_product_id','2'),(5,'_product_id','3'),(6,'_product_id','3')");
$r=new WP_REST_Request();
foreach ([true,false] as $modern) {
SI_Sales::$modern=$modern;
SI_App::$filter='';
$rows=SI_App_API::product_traffic($r);
assert(array_column($rows,'views')===[3,3,0]);
assert(array_column($rows,'entries')===[1,1,0]);
assert(array_column($rows,'adds')===[2,2,0]);
assert(array_column($rows,'orders')===[1,2,0]);
SI_App::$filter='BG';
$filtered=SI_App_API::product_traffic($r);
assert(array_column($filtered,'adds')===[2,0,0]);
assert(array_column($filtered,'orders')===[1,1,0]);
assert(array_column(SI_App_API::product_traffic($r),'entries')===[1,0,0]);
}
$r->data['from']='2026-02-02';
assert(SI_App_API::product_traffic($r) instanceof WP_Error);
echo "Traffic report tests passed\n";
