<?php
/** Ohio ACF options, language-specific widget instances and Slider Revolution 6. */
if (!defined('ABSPATH')) { exit; }
function safeshield_gc_hash($value) { return hash('sha256', serialize($value)); }
function safeshield_gc_error($message, $status=400) { return new WP_Error('global_content_bridge', $message, array('status'=>$status)); }
function safeshield_gc_guard($request, $value) {
    if (!$request->get_param('allow_published_updates')) return safeshield_gc_error('Profile blocks live settings changes.',403);
    if (!is_string($request['expected_hash']) || !hash_equals(safeshield_gc_hash($value),$request['expected_hash'])) return safeshield_gc_error('Settings changed since inspection. Read again.',409);
    return true;
}
function safeshield_gc_language($code) {
    return defined('ICL_SITEPRESS_VERSION') && safeshield_wpml_language($code);
}
function safeshield_gc_backup($kind,$value) {
    $id='safeshield_bridge_backup_'.wp_generate_uuid4();
    if (!add_option($id,array('kind'=>$kind,'created'=>time(),'before'=>$value),'','no')) return safeshield_gc_error('Cannot save backup.',500);
    return $id;
}
function safeshield_gc_storage($post_id) {
    global $wpdb;
    $prefix=$post_id.'_global_';$ref='_'.$prefix;
    $rows=$wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",$wpdb->esc_like($prefix).'%', $wpdb->esc_like($ref).'%'),ARRAY_A);
    $storage=array();foreach($rows as $row){
        $name=$row['option_name'];if(preg_match('/password|secret|token|api_key|license/i',$name))continue;
        $suffix=strpos($name,$ref)===0?substr($name,strlen($ref)):substr($name,strlen($prefix));
        $storage[(strpos($name,$ref)===0?'reference:':'value:').$suffix]=maybe_unserialize($row['option_value']);
    }ksort($storage);return $storage;
}
function safeshield_gc_replace_storage($post_id,$storage) {
    $before=safeshield_gc_storage($post_id);
    foreach(array_diff(array_keys($before),array_keys($storage)) as $key){$reference=strpos($key,'reference:')===0;$suffix=substr($key,$reference?10:6);delete_option(($reference?'_':'').$post_id.'_global_'.$suffix);}
    foreach($storage as $key=>$value){$reference=strpos($key,'reference:')===0;$suffix=substr($key,$reference?10:6);update_option(($reference?'_':'').$post_id.'_global_'.$suffix,$value,false);}
    if(function_exists('acf_get_store'))acf_get_store('values')->reset();
}
function safeshield_gc_equal($left,$right) {
    if(is_array($left)&&is_array($right)){
        if(count($left)!==count($right))return false;
        foreach($left as $key=>$value)if(!array_key_exists($key,$right)||!safeshield_gc_equal($value,$right[$key]))return false;
        return true;
    }
    if($left===$right)return true;
    if($left===null&&($right===false||$right===''))return true;
    if((is_int($left)&&is_string($right))||(is_string($left)&&is_int($right)))return is_numeric($left)&&is_numeric($right)&&(string)$left===(string)$right;
    return false;
}
function safeshield_gc_fields() {
    $fields=array();
    if (!function_exists('acf_get_field_groups')) return $fields;
    foreach (acf_get_field_groups() as $group) {
        foreach ((array)acf_get_fields($group) as $field) {
            $name=$field['name'];
            if (strpos($name,'global_')!==0 || preg_match('/password|secret|token|api_key|license/i',$name) || in_array($field['type'],array('tab','message','accordion'),true)) continue;
            $fields[$name]=array('key'=>$field['key'],'type'=>$field['type'],'label'=>$field['label']);
        }
    }
    ksort($fields); return $fields;
}
function safeshield_gc_global($language) {
    if (!safeshield_gc_language($language)) return safeshield_gc_error('Unknown WPML language.');
    global $sitepress;
    $old=$sitepress->get_current_language(); $acf_old=acf_get_setting('current_language');
    do_action('wpml_switch_language',$language); acf_update_setting('current_language',$language);
    try {
        $fields=safeshield_gc_fields();$values=array();
        foreach ($fields as $name=>$field) $values[$name]=get_field($field['key'],'option',false);
        return array('language'=>$language,'fields'=>$fields,'values'=>$values,'resolved_post_id'=>acf_get_valid_post_id('option'),'storage_hash'=>safeshield_gc_hash(safeshield_gc_storage(acf_get_valid_post_id('option'))));
    } finally { acf_update_setting('current_language',$acf_old);do_action('wpml_switch_language',$old); }
}
function safeshield_gc_save_global($language,$changes) {
    global $sitepress;
    $old=$sitepress->get_current_language();$acf_old=acf_get_setting('current_language');
    do_action('wpml_switch_language',$language);acf_update_setting('current_language',$language);
    try { $fields=safeshield_gc_fields();foreach($changes as $name=>$value)update_field($fields[$name]['key'],$value,'option'); }
    finally { acf_update_setting('current_language',$acf_old);do_action('wpml_switch_language',$old); }
}
function safeshield_gc_widgets($language) {
    if (!safeshield_gc_language($language))return safeshield_gc_error('Unknown WPML language.');
    global $wp_registered_widgets;
    $translations=get_option('safeshield_widget_translations',array());$items=array();
    foreach(wp_get_sidebars_widgets() as $sidebar=>$ids) {
        if (strpos($sidebar,'ohio-sidebar-footer-')!==0)continue;
        foreach($ids as $id) {
            if(empty($wp_registered_widgets[$id]['callback'][0]) || !($wp_registered_widgets[$id]['callback'][0] instanceof WP_Widget))continue;
            $widget=$wp_registered_widgets[$id]['callback'][0];$number=$wp_registered_widgets[$id]['params'][0]['number'];$all=$widget->get_settings();$instance=isset($all[$number])?$all[$number]:array();
            $override=isset($translations[$language][$id])?$translations[$language][$id]:array();
            $items[$id]=array('id'=>$id,'sidebar'=>$sidebar,'type'=>$widget->id_base,'base'=>$instance,'override'=>$override,'effective'=>array_replace($instance,$override));
        }
    }
    return array('language'=>$language,'items'=>$items);
}
add_filter('widget_display_callback',function($instance,$widget,$args){
    if($instance===false)return false;
    $lang=apply_filters('wpml_current_language',null);$all=get_option('safeshield_widget_translations',array());
    return isset($all[$lang][$widget->id])?array_replace($instance,$all[$lang][$widget->id]):$instance;
},999,3);
function safeshield_gc_revolution_bootstrap() {
    if(!defined('RS_PLUGIN_PATH'))return false;
    foreach(array('RevSliderSliderImport'=>'admin/includes/import.class.php','RevSliderPluginUpdate'=>'admin/includes/plugin-update.class.php') as $class=>$file){
        if(!class_exists($class)){ $path=RS_PLUGIN_PATH.$file;if(!is_file($path))return false;require_once $path; }
    }
    return class_exists('RevSliderSliderImport')&&class_exists('RevSliderPluginUpdate');
}
function safeshield_gc_sliders() {
    if(!class_exists('RevSliderSlider'))return safeshield_gc_error('Slider Revolution is not active.',501);
    $rs=new RevSliderSlider();return array_values((array)$rs->get_sliders_short_list());
}
function safeshield_gc_slider($id) {
    $list=safeshield_gc_sliders();if(is_wp_error($list))return $list;
    if(!in_array((int)$id,array_map('intval',array_column($list,'id')),true))return safeshield_gc_error('Unknown slider.',404);
    $slider=new RevSliderSlider();$slider->init_by_id((int)$id);
    $slides=array();foreach($slider->get_slides(false,true) as $slide)$slides[$slide->get_id()]=array('id'=>$slide->get_id(),'params'=>$slide->get_params(),'layers'=>$slide->get_layers(),'settings'=>$slide->get_settings());
    return array('id'=>(int)$id,'title'=>$slider->get_title(),'alias'=>$slider->get_alias(),'params'=>$slider->get_params(),'slides'=>$slides);
}
function safeshield_gc_route($request) {
    $op=$request['operation'];$write=$request->get_method()==='POST';
    $reads=array('bridge_checks','get_ohio_global','get_footer_widgets','list_sliders','get_slider');$writes=array('update_ohio_global','copy_ohio_global','update_footer_widget','copy_slider','update_slide_texts');
    if(!in_array($op,$write?$writes:$reads,true))return safeshield_gc_error('Operation and HTTP method do not match.');
    if($op==='bridge_checks'){safeshield_gc_revolution_bootstrap();return array('public_duplication'=>class_exists('RevSliderSlider')&&(new ReflectionMethod('RevSliderSlider','duplicate_slider_by_id'))->isPublic(),'import_class_loaded'=>class_exists('RevSliderSliderImport'),'complex_values_order'=>safeshield_gc_equal(array('a'=>1,'b'=>array('x'=>'2')),array('b'=>array('x'=>2),'a'=>'1')),'reject_changed_css'=>!safeshield_gc_equal('body{color:red}','body{color:blue}'),'reject_changed_array'=>!safeshield_gc_equal(array('x'=>1),array('x'=>2)));}
    if($write&&!$request['allow_published_updates'])return safeshield_gc_error('Profile blocks live settings changes.',403);
    if(in_array($op,array('get_ohio_global','update_ohio_global','copy_ohio_global'),true)) {
        if(!function_exists('get_field'))return safeshield_gc_error('ACF is not active.',501);
        $before=safeshield_gc_global($request['language']);if(is_wp_error($before))return $before;
        if(!$write)return array('document'=>$before,'hash'=>safeshield_gc_hash($before));
        $guard=safeshield_gc_guard($request,$before);if(is_wp_error($guard))return $guard;
        $changes=$request['changes'];
        if($op==='copy_ohio_global'){
            if($request['source_language']===$request['language'])return safeshield_gc_error('Source and destination must differ.');
            $source=safeshield_gc_global($request['source_language']);if(is_wp_error($source))return $source;
            if(!is_string($request['source_hash'])||!hash_equals(safeshield_gc_hash($source),$request['source_hash']))return safeshield_gc_error('Source changed since inspection.',409);
            $changes=$source['values'];
        }
        if(!is_array($changes)||!$changes||array_diff(array_keys($changes),array_keys($before['fields'])))return safeshield_gc_error('Only exposed Ohio global fields may be changed.');
        $storage=safeshield_gc_storage($before['resolved_post_id']);
        if($op==='copy_ohio_global' && $before['resolved_post_id']===$source['resolved_post_id'])return safeshield_gc_error('These languages share an options store; refuse to overwrite it.',409);
        $backup=safeshield_gc_backup('ohio_global',array('document'=>$before,'storage'=>$storage));if(is_wp_error($backup))return $backup;
        if($op==='copy_ohio_global'){
            $source_storage=safeshield_gc_storage($source['resolved_post_id']);
            safeshield_gc_replace_storage($before['resolved_post_id'],$source_storage);
            if(safeshield_gc_storage($before['resolved_post_id'])!==$source_storage){safeshield_gc_replace_storage($before['resolved_post_id'],$storage);return safeshield_gc_error('Storage readback mismatch; prior storage restored.',500);}
        }else{
            safeshield_gc_save_global($request['language'],$changes);
            if(function_exists('acf_get_store'))acf_get_store('values')->reset();
        }
        $after=safeshield_gc_global($request['language']);
        foreach($changes as $key=>$value)if(!safeshield_gc_equal($value,$after['values'][$key])){safeshield_gc_replace_storage($before['resolved_post_id'],$storage);return safeshield_gc_error('Readback mismatch in '.$key.'; prior storage restored.',500);}
        return array('backup_id'=>$backup,'document'=>$after,'hash'=>safeshield_gc_hash($after));
    }
    if(in_array($op,array('get_footer_widgets','update_footer_widget'),true)) {
        $before=safeshield_gc_widgets($request['language']);if(is_wp_error($before))return $before;
        if(!$write)return array('document'=>$before,'hash'=>safeshield_gc_hash($before));
        $guard=safeshield_gc_guard($request,$before);if(is_wp_error($guard))return $guard;
        $id=$request['widget_id'];$changes=$request['changes'];
        if(!isset($before['items'][$id])||!is_array($changes)||!$changes||array_diff(array_keys($changes),array_keys($before['items'][$id]['base'])))return safeshield_gc_error('Unknown footer widget or instance keys.');
        foreach($changes as $key=>$value){if(!is_string($value))return safeshield_gc_error('Only text and HTML instance values are supported.');$changes[$key]=wp_kses_post($value);}
        $all=get_option('safeshield_widget_translations',array());$backup=safeshield_gc_backup('footer_widgets',$all);if(is_wp_error($backup))return $backup;
        $all[$request['language']][$id]=array_replace(isset($all[$request['language']][$id])?$all[$request['language']][$id]:array(),$changes);update_option('safeshield_widget_translations',$all,false);
        $after=safeshield_gc_widgets($request['language']);foreach($changes as $key=>$value)if($after['items'][$id]['effective'][$key]!==$value)return safeshield_gc_error('Widget readback failed.',500);
        return array('backup_id'=>$backup,'document'=>$after,'hash'=>safeshield_gc_hash($after));
    }
    if($op==='list_sliders'){$items=safeshield_gc_sliders();return is_wp_error($items)?$items:array('items'=>$items);}
    if(in_array($op,array('get_slider','copy_slider','update_slide_texts'),true)) {
        $before=safeshield_gc_slider(absint($request['slider_id']));if(is_wp_error($before))return $before;
        if(!$write)return array('document'=>$before,'hash'=>safeshield_gc_hash($before));
        $guard=safeshield_gc_guard($request,$before);if(is_wp_error($guard))return $guard;
        if($op==='copy_slider') {
            if(!safeshield_gc_revolution_bootstrap())return safeshield_gc_error('Required native Revolution classes are unavailable; no duplication attempted.',501);
            $title=sanitize_text_field($request['title']);if(!$title)return safeshield_gc_error('New slider title is required.');
            $slider=new RevSliderSlider();$slider->init_by_id($before['id']);$created=$slider->duplicate_slider_by_id($before['id']);
            if(!$created)return safeshield_gc_error('Slider duplication failed; inspect modules before retrying.',500);
            $renamed=new RevSliderSlider();$renamed->init_by_id($created);$renamed->update_title($title);
            $after=safeshield_gc_slider($created);return array('document'=>$after,'hash'=>safeshield_gc_hash($after));
        }
        $id=absint($request['slide_id']);if(!isset($before['slides'][$id]))return safeshield_gc_error('Slide does not belong to the selected slider.');
        $layers=$before['slides'][$id]['layers'];$texts=$request['texts'];if(!is_array($texts)||!$texts)return safeshield_gc_error('Provide layer keys and replacement text.');
        foreach($texts as $key=>$value){if(!isset($layers[$key])||!is_string($value))return safeshield_gc_error('Unknown layer key or invalid text.');if(isset($layers[$key]['text']))$layers[$key]['text']=wp_kses_post($value);elseif(isset($layers[$key]['content']['text']))$layers[$key]['content']['text']=wp_kses_post($value);else return safeshield_gc_error('Layer has no editable text.');}
        $backup=safeshield_gc_backup('revolution_slide',$before['slides'][$id]);if(is_wp_error($backup))return $backup;
        $slide=new RevSliderSlide();$slide->init_by_id($id);$slide->set_layers_raw($layers);$slide->save_layers();
        $verify=new RevSliderSlide();$verify->init_by_id($id);if($verify->get_layers()!==$layers){$slide->set_layers_raw($before['slides'][$id]['layers']);$slide->save_layers();return safeshield_gc_error('Slide readback mismatch; original layers restored.',500);}
        $payload=array('slider_id'=>$before['id'],'slide_id'=>$id,'params'=>wp_json_encode($before['slides'][$id]['params']),'layers'=>wp_json_encode($layers),'settings'=>wp_json_encode($before['slides'][$id]['settings']));
        do_action('revslider_slide_updateSlideFromData_post',false,$payload,$slide);
        $cache=RevSliderGlobals::instance()->get('RevSliderCache');if(is_object($cache))$cache->clear_transients_by_slider($before['id']);
        wp_cache_flush();$after=safeshield_gc_slider($before['id']);return array('backup_id'=>$backup,'document'=>$after,'hash'=>safeshield_gc_hash($after));
    }
    return safeshield_gc_error('Unknown operation.');
}
add_action('rest_api_init',function(){
    register_rest_route('safeshield/v1','/global-content',array('methods'=>array('GET','POST'),'callback'=>'safeshield_gc_route','permission_callback'=>function(){return current_user_can('manage_options');}));
});
