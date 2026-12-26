<?php
define('ABSPATH', __DIR__);
define('SI_VERSION','3.6.9');
define('SI_FILE','store-insights/store-insights.php');
require __DIR__.'/../../includes/admin/trait-si-admin-settings.php';
function current_user_can($permission){return $permission==='update_plugins' && $GLOBALS['allowed'];}
function get_user_locale(){return 'bg_BG';}
function si_update_url(){return 'https://example.test/manifest';}
function plugin_basename($file){return $file;}
function get_transient($key){return ['version'=>$GLOBALS['latest'],'checked'=>time()];}
function get_site_option($key,$fallback){return [SI_FILE];}
function admin_url($path){return '/wp-admin/'.$path;}
function self_admin_url($path){return admin_url($path);}
function wp_nonce_url($url,$action){return $url;}
function wp_create_nonce($action){return 'test-'.$action;}
function wp_nonce_field($key){}
function submit_button($label){echo '<button>'.$label.'</button>';}
function human_time_diff($time){return '1 min';}
function __($s){return $s;}
function _x($s){return $s;}
function esc_html__($s){return htmlspecialchars($s);}
function esc_html_e($s){echo esc_html__($s);}
function esc_html($s){return esc_html__($s);}
function esc_url($s){return esc_html__($s);}
function esc_attr($s){return esc_html__($s);}
class SI_Changelog {
    static function labels(){return [];}
    static function entries(){return [];}
}
class TestPanel {
    use SI_Admin_Settings;
    static function url($args){return '/admin?'.http_build_query($args);}
    static function show(){ob_start();self::section_changelog();return ob_get_clean();}
}
$si_updater=new class {function last_error(){return null;}};
$allowed=true;
$latest='3.7.0';
$html=TestPanel::show();
assert(strpos($html,'si-install-update')!==false);
assert(strpos($html,'si-upd')<strpos($html,'si-changelog'));
assert(strpos($html,'name="si_return" value="changelog"')!==false);
$allowed=false;
assert(strpos(TestPanel::show(),'si-install-update')===false);
$allowed=true;
$latest=SI_VERSION;
assert(strpos(TestPanel::show(),'si-install-update')===false);
if(in_array('--html',$argv,true))echo $html;
else echo "Update panel tests passed\n";
