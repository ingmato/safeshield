<?php
/** Narrow frontend gettext inspection and language-specific WPML registration. */
if(!defined('ABSPATH'))exit;
function safeshield_lui_error($message,$status=400){return new WP_Error('language_ui_bridge',$message,array('status'=>$status));}
function safeshield_lui_hash($value){return hash('sha256',serialize($value));}
function safeshield_lui_targets(){return array('de','fr','es','pt-pt');}
function safeshield_lui_readabler(){
    $settings='\\Merkulove\\Readabler\\Unity\\Settings';$plugin='\\Merkulove\\Readabler\\Unity\\Plugin';
    if(!class_exists($settings)||!class_exists($plugin))return array('active'=>false,'text_fields'=>array(),'native_language_overrides'=>false);
    $obj=$settings::get_instance();$fields=array();$raw=array();
    foreach((array)$plugin::get_tabs() as $tab=>$config){
        $raw[$tab]=get_option('mdp_readabler_'.$tab.'_settings',array());
        foreach((array)(isset($config['fields'])?$config['fields']:array()) as $key=>$field){
            if(preg_match('/password|token|secret|key|license|css|selector|class|url|color|font|voice|language|capability/i',$key))continue;
            $value=isset($obj->options[$key])?$obj->options[$key]:null;
            if(!is_string($value)||in_array($value,array('on','off','yes','no','true','false'),true))continue;
            if(!in_array(isset($field['type'])?$field['type']:'',array('text','textarea','editor','wp_editor','tinymce'),true))continue;
            if(!preg_match('/title|label|description|text|heading|placeholder|statement|content|caption/i',$key))continue;
            $fields[$key]=array('tab'=>$tab,'type'=>isset($field['type'])?$field['type']:'','label'=>isset($field['label'])?$field['label']:'','value'=>$value,'storage'=>'shared_option','frontend_use'=>'verify_in_preview');
        }
    }
    $ref=new ReflectionClass($settings);$file=$ref->getFileName();
    return array('active'=>true,'text_fields'=>$fields,'shared_configuration_hash'=>safeshield_lui_hash($raw),'settings_implementation_sha256'=>is_readable($file)?hash_file('sha256',$file):null,'native_language_overrides'=>false,'write_block_reason'=>'No verified native per-language option adapter for this Readabler implementation. Settings::get_options() merges shared mdp_readabler_{tab}_settings. Global option writes and JavaScript replacements are refused.','raw'=>$raw);
}
function safeshield_lui_state(){
    global $sitepress;
    $read=safeshield_lui_readabler();$theme=wp_get_theme();
    return array('default_language'=>is_object($sitepress)?$sitepress->get_default_language():null,'hidden_languages'=>is_object($sitepress)?$sitepress->get_setting('hidden_languages'):null,'theme'=>$theme->get('Version'),'parent_theme'=>$theme->parent()?$theme->parent()->get('Version'):null,'wpml'=>defined('ICL_SITEPRESS_VERSION')?ICL_SITEPRESS_VERSION:null,'readabler'=>isset($read['raw'])?$read['raw']:null,'readabler_implementation'=>isset($read['settings_implementation_sha256'])?$read['settings_implementation_sha256']:null,'adapter_sha256'=>hash_file('sha256',__FILE__),'registrations'=>get_option('safeshield_lui_registrations',array()));
}
function safeshield_lui_id($domain,$context,$text){return hash('sha256',$domain."\0".$context."\0".$text);}
function safeshield_lui_translate($translated,$text,$domain,$context=''){
    if(is_admin()||!in_array($domain,array('ohio','ohio-extra','ohio-portfolio','readabler'),true))return $translated;
    $language=apply_filters('wpml_current_language',null);if(!in_array($language,safeshield_lui_targets(),true))return $translated;
    $map=get_option('safeshield_lui_registrations',array());$id=safeshield_lui_id($domain,$context,$text);
    if(!isset($map[$id])||!in_array($language,$map[$id]['languages'],true))return $translated;
    $r=$map[$id];
    static $available=array();$key=$id.':'.$language;
    if(!array_key_exists($key,$available)){ $row=safeshield_lui_snapshot_row($r['context'],$r['name']);$available[$key]=false;foreach($row?(array)$row['translations']:array() as $t)if($t['language']===$language&&(int)$t['status']===(defined('ICL_STRING_TRANSLATION_COMPLETE')?ICL_STRING_TRANSLATION_COMPLETE:10)&&$t['value']!=='')$available[$key]=true; }
    if(!$available[$key])return $translated;
    $value=apply_filters('wpml_translate_single_string',$text,$r['context'],$r['name'],$language);
    // Preserve the plugin/theme's existing catalog translation when WPML has no override.
    return is_string($value)&&$value!==''?$value:$translated;
}
add_filter('gettext',function($translated,$text,$domain){return safeshield_lui_translate($translated,$text,$domain);},9998,3);
add_filter('gettext_with_context',function($translated,$text,$context,$domain){return safeshield_lui_translate($translated,$text,$domain,$context);},9998,4);
function safeshield_lui_source_allowed($file){
    return (strpos($file,'/themes/ohio')!==false||strpos($file,'/plugins/readabler/')!==false||strpos($file,'/plugins/ohio-')!==false)&&!preg_match('~/inc/tgmpa/|/acf(?:/|[_-])|/acf-|/admin/|/framework/options|admin-class|/(?:Settings|Tab[A-Za-z]+)\.php$~i',$file);
}
function safeshield_lui_dom_texts($html){
    if(!class_exists('DOMDocument'))return safeshield_lui_error('DOM parser unavailable; cannot distinguish frontend text from scripts/configuration.',501);
    $doc=new DOMDocument();$old=libxml_use_internal_errors(true);$ok=$doc->loadHTML('<?xml encoding="UTF-8">'.$html);libxml_clear_errors();libxml_use_internal_errors($old);
    if(!$ok)return safeshield_lui_error('Cannot parse frontend HTML.',502);
    $xpath=new DOMXPath($doc);$texts=array();
    foreach($xpath->query('//text()[not(ancestor::script) and not(ancestor::style)] | //@aria-label | //@title | //@placeholder | //@alt') as $node){$v=safeshield_lui_normalize($node->nodeValue);if($v!=='')$texts[$v]=true;}
    return $texts;
}
function safeshield_lui_normalize($value){$value=trim(preg_replace('/\s+/u',' ',html_entity_decode(wp_strip_all_tags($value),ENT_QUOTES,'UTF-8')));return function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);}
function safeshield_lui_capture($translated,$text,$domain,$context=''){
    if(empty($GLOBALS['safeshield_lui_rendering_started'])||!in_array($domain,array('ohio','ohio-extra','ohio-portfolio','readabler'),true)||strlen($text)>2000)return $translated;
    $source=null;
    foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,20) as $frame){
        $file=isset($frame['file'])?$frame['file']:'';
        $owned=strpos($file,'/themes/ohio')!==false||strpos($file,'/plugins/readabler/')!==false||strpos($file,'/plugins/ohio-')!==false;
        if($owned&&!safeshield_lui_source_allowed($file))return $translated;
        if($owned){$source=array('file'=>str_replace(ABSPATH,'',$file),'line'=>isset($frame['line'])?$frame['line']:0,'sha256'=>hash_file('sha256',$file));break;}
    }
    if(!$source)return $translated;
    $id=safeshield_lui_id($domain,$context,$text);
    if(count($GLOBALS['safeshield_lui_strings'])<1000)$GLOBALS['safeshield_lui_strings'][$id]=array('id'=>$id,'original'=>$text,'rendered'=>$translated,'gettext_domain'=>$domain,'gettext_context'=>$context,'component'=>$domain==='readabler'?'Readabler':'Ohio','source'=>$source);
    return $translated;
}
function safeshield_lui_probe_boot(){
    if(empty($_GET['safeshield_ui_probe']))return;
    $parts=array('uid'=>absint(isset($_GET['uid'])?$_GET['uid']:0),'page_id'=>absint(isset($_GET['page_id_probe'])?$_GET['page_id_probe']:0),'language'=>isset($_GET['probe_language'])?(string)$_GET['probe_language']:'','expires'=>absint(isset($_GET['probe_expires'])?$_GET['probe_expires']:0),'nonce'=>isset($_GET['probe_nonce'])?(string)$_GET['probe_nonce']:'');
    $sig=isset($_GET['probe_signature'])?(string)$_GET['probe_signature']:'';
    if($parts['expires']<time()||$parts['expires']>time()+120||!hash_equals(hash_hmac('sha256',wp_json_encode($parts),wp_salt('auth')),$sig))return;
    if(!user_can($parts['uid'],'manage_options')||!user_can($parts['uid'],'edit_post',$parts['page_id']))return;
    if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true);
    // Request-local diagnostics only: preserve stored visibility and user preferences.
    add_filter('redirect_canonical','__return_false',PHP_INT_MAX);
    add_filter('get_user_metadata',function($value,$object_id,$key,$single)use($parts){if((int)$object_id===$parts['uid']&&$key==='icl_show_hidden_languages')return 1;return $value;},9999,4);
    $GLOBALS['safeshield_lui_probe']=$parts;$GLOBALS['safeshield_lui_strings']=array();
    add_action('wp',function(){$GLOBALS['safeshield_lui_rendering_started']=true;},-999);
    add_filter('gettext',function($v,$t,$d){return safeshield_lui_capture($v,$t,$d);},9999,3);
    add_filter('gettext_with_context',function($v,$t,$c,$d){return safeshield_lui_capture($v,$t,$d,$c);},9999,4);
    add_action('plugins_loaded',function()use($parts){wp_set_current_user($parts['uid']);show_admin_bar(false);},1000);
    add_action('init',function()use($parts){
        if(safeshield_wpml_language($parts['language']))do_action('wpml_switch_language',$parts['language']);
    },9);
    add_action('template_redirect',function(){nocache_headers();header('Cache-Control: private, no-store, max-age=0');},-999);
    // Observe without wrapping/replacing theme buffers: output plugins may clean them.
    $save_capture=function(){
        $p=$GLOBALS['safeshield_lui_probe'];
        set_transient('safeshield_ui_capture_'.$p['nonce'],array('nonce'=>$p['nonce'],'requested_page_id'=>$p['page_id'],'rendered_page_id'=>get_queried_object_id(),'requested_language'=>$p['language'],'effective_language'=>apply_filters('wpml_current_language',null),'effective_locale'=>get_locale(),'is_404'=>is_404(),'strings'=>array_values($GLOBALS['safeshield_lui_strings'])),MINUTE_IN_SECONDS);
    };
    add_action('wp_footer',$save_capture,PHP_INT_MAX);
    add_action('shutdown',$save_capture,PHP_INT_MAX);

}
// Pluggable authentication/hash functions exist only after active plugins load.
add_action('plugins_loaded','safeshield_lui_probe_boot',-1000);
function safeshield_lui_probe($page_id,$language){
    if(!safeshield_wpml_language($language))return safeshield_lui_error('Unknown WPML language.');
    $post=get_post($page_id);if(!$post||$post->post_status!=='publish'||!current_user_can('edit_post',$page_id))return safeshield_lui_error('Select an existing published page editable by this user.');
    $id=apply_filters('wpml_object_id',$page_id,$post->post_type,false,$language);if(!$id)return safeshield_lui_error('No matching page translation.');
    $url=get_permalink($id);if(wp_parse_url($url,PHP_URL_HOST)!==wp_parse_url(home_url(),PHP_URL_HOST)||wp_parse_url($url,PHP_URL_SCHEME)!=='https')return safeshield_lui_error('Only same-origin HTTPS frontend previews are allowed.');
    $p=array('uid'=>get_current_user_id(),'page_id'=>(int)$id,'language'=>$language,'expires'=>time()+90,'nonce'=>wp_generate_uuid4());
    $args=array('safeshield_ui_probe'=>'1','uid'=>$p['uid'],'page_id_probe'=>$p['page_id'],'probe_language'=>$language,'probe_expires'=>$p['expires'],'probe_nonce'=>$p['nonce'],'probe_signature'=>hash_hmac('sha256',wp_json_encode($p),wp_salt('auth')));
    $request_url=add_query_arg($args,$url);$redirects=0;
    for($hop=0;$hop<4;$hop++){
        delete_transient('safeshield_ui_capture_'.$p['nonce']);
        $response=wp_remote_get($request_url,array('timeout'=>20,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>6000000,'headers'=>array('Cache-Control'=>'no-cache, no-store','Accept'=>'text/html')));
        if(is_wp_error($response))return safeshield_lui_error('Frontend loopback failed: '.$response->get_error_message(),502);
        $code=(int)wp_remote_retrieve_response_code($response);
        if(!in_array($code,array(301,302,303,307,308),true))break;
        $next=wp_remote_retrieve_header($response,'location');
        if(!is_string($next)||$next==='')break;
        if(substr($next,0,1)==='/'&&substr($next,0,2)!=='//')$next='https://'.wp_parse_url(home_url(),PHP_URL_HOST).$next;
        if(wp_parse_url($next,PHP_URL_SCHEME)!=='https'||wp_parse_url($next,PHP_URL_HOST)!==wp_parse_url(home_url(),PHP_URL_HOST)||preg_match('~/(?:wp-admin|wp-login|wp-json)(?:/|\.|$)~',(string)wp_parse_url($next,PHP_URL_PATH)))return safeshield_lui_error('Frontend redirect left the allowed public origin/path; no diagnostic token forwarded.',502);
        $request_url=add_query_arg($args,$next);$redirects++;
    }
    $data=get_transient('safeshield_ui_capture_'.$p['nonce']);
    delete_transient('safeshield_ui_capture_'.$p['nonce']);
    if((int)wp_remote_retrieve_response_code($response)!==200||!is_array($data)||$data['nonce']!==$p['nonce']||$data['rendered_page_id']!==(int)$id||$data['effective_language']!==$language||$data['is_404'])return safeshield_lui_error('Frontend probe not verified. HTTP='.(int)wp_remote_retrieve_response_code($response).'; capture='.(is_array($data)?'present':'missing').'; page='.(isset($data['rendered_page_id'])?$data['rendered_page_id']:'none').'; language='.(isset($data['effective_language'])?$data['effective_language']:'none').'. No settings changed.',502);
    $html=wp_remote_retrieve_body($response);if(strlen($html)<1000)return safeshield_lui_error('Frontend output was empty/incomplete; no rendered verification possible.',502);
    $strings=array();$texts=safeshield_lui_dom_texts($html);if(is_wp_error($texts))return $texts;
    foreach($data['strings'] as $record){$needle=safeshield_lui_normalize($record['rendered']);$record['observed_in_output']=$needle!==''&&isset($texts[$needle]);$record['evidence']='frontend_dom_text_or_accessibility_attribute';if($record['observed_in_output'])$strings[]=$record;}
    unset($data['nonce']);$data['same_origin_redirects']=$redirects;$data['strings']=$strings;$data['html']=$html;$data['render_mode']='server_template_output';$data['javascript_executed']=false;
    $data['components']=array('readabler'=>strpos($html,'mdp-readabler')!==false,'ohio'=>strpos($html,'scroll-top')!==false||strpos($html,'scroll-to-top')!==false||strpos($html,'clb-scroll-top')!==false);

    return $data;
}
function safeshield_lui_snapshot_row($context,$name){
    global $wpdb;$row=$wpdb->get_row($wpdb->prepare("SELECT id,language,context,name,value,status FROM {$wpdb->prefix}icl_strings WHERE context=%s AND name=%s",$context,$name),ARRAY_A);
    if($row)$row['translations']=$wpdb->get_results($wpdb->prepare("SELECT id,string_id,language,status,value FROM {$wpdb->prefix}icl_string_translations WHERE string_id=%d ORDER BY id",$row['id']),ARRAY_A);
    return $row;
}
function safeshield_lui_dispatch($r){try{return safeshield_lui_route($r);}catch(Throwable $e){return safeshield_lui_error('Language UI operation failed: '.$e->getMessage(),500);}}
function safeshield_lui_route($r){
    global $sitepress;
    if(!is_object($sitepress))return safeshield_lui_error('WPML is required.',501);
    $op=(string)$r['operation'];$lang=(string)$r['language'];if(!safeshield_wpml_language($lang))return safeshield_lui_error('Unknown WPML language.');
    $state=safeshield_lui_state();$state_hash=safeshield_lui_hash($state);
    if($op==='readabler_settings'){$s=safeshield_lui_readabler();unset($s['raw']);return array('language'=>$lang,'settings'=>$s,'hash'=>$state_hash,'hidden_languages'=>$state['hidden_languages'],'note'=>'Text candidates from shared configuration; effective frontend values require preview. No language-specific storage has been verified.');}
    if($op==='inspect'||$op==='preview'){
        $probe=safeshield_lui_probe(absint($r['page_id']),$lang);if(is_wp_error($probe))return $probe;
        // Never return cookies, script nonces or complete frontend source to the connector.
        $html=$probe['html'];unset($probe['html']);
        $probe['output_sha256']=hash('sha256',$html);
        $fragment='';if(preg_match('~<div[^>]+id=["\']mdp-readabler[^"\']*["\'][\s\S]*~i',$html,$m))$fragment=substr($m[0],0,120000);
        $probe['readabler_text_excerpt']=wp_strip_all_tags(preg_replace('~<(script|style)\b[^>]*>[\s\S]*?</\1>~i','',$fragment));
        $records=$probe['strings'];foreach($records as &$record){unset($record['rendered']);}unset($record);
        $id=wp_generate_uuid4();$hash=safeshield_lui_hash(array($state_hash,$lang,$probe['rendered_page_id'],$records));
        $inspection=array('user'=>get_current_user_id(),'language'=>$lang,'state_hash'=>$state_hash,'hash'=>$hash,'strings'=>$probe['strings'],'page_id'=>$probe['rendered_page_id']);
        set_transient('safeshield_ui_inspection_'.$id,$inspection,20*MINUTE_IN_SECONDS);
        return array('inspection_id'=>$id,'hash'=>$hash,'state_hash'=>$state_hash,'result'=>$probe,'hidden_languages'=>$state['hidden_languages'],'note'=>'Actual server template output; dynamic JavaScript interactions still require browser verification. Registered values alone do not prove frontend translation.');
    }
    if(!in_array($lang,safeshield_lui_targets(),true))return safeshield_lui_error('Writes are limited to de, fr, es, pt-pt.',403);
    if($r->get_method()!=='POST')return safeshield_lui_error('POST required.',405);
    $dry=$r->get_param('dry_run')!==false;
    if(!$dry&&!$r['allow_published_updates'])return safeshield_lui_error('Profile blocks live UI maintenance.',403);
    if($op==='update_readabler'||$op==='clear_cache'){
        if(!is_string($r['expected_hash'])||!hash_equals($state_hash,$r['expected_hash']))return safeshield_lui_error('State changed; inspect Readabler settings again.',409);
        return array('dry_run'=>$dry,'blocked'=>true,'changed'=>false,'language'=>$lang,'reason'=>$op==='update_readabler'?'Readabler uses shared settings. No verified isolated native language override adapter; no global replacement or JavaScript workaround performed.':'No isolated frontend/WPML/Readabler cache invalidation API verified. No global cache purge performed. Frontend probe requests bypass page caching.');
    }
    if($op!=='register')return safeshield_lui_error('Unknown operation.');
    if(!function_exists('icl_register_string'))return safeshield_lui_error('WPML String Translation is required.',501);
    $inspection_id=(string)$r['inspection_id'];if(!preg_match('/^[a-f0-9-]{36}$/D',$inspection_id))return safeshield_lui_error('Invalid inspection ID.');
    $inspection=get_transient('safeshield_ui_inspection_'.$inspection_id);
    if(!$inspection||$inspection['user']!==get_current_user_id()||$inspection['language']!==$lang||!is_string($r['expected_hash'])||!hash_equals($inspection['hash'],$r['expected_hash'])||!hash_equals($inspection['state_hash'],$state_hash))return safeshield_lui_error('Inspection expired or state changed; inspect frontend again.',409);
    $ids=$r['string_ids'];if(!is_array($ids)||!count($ids)||count($ids)>30||count($ids)!==count(array_unique($ids)))return safeshield_lui_error('Select 1-30 unique observed string IDs.');
    $found=array();foreach($inspection['strings'] as $s)$found[$s['id']]=$s;
    $map=get_option('safeshield_lui_registrations',array());$before=array();$plan=array();$source_language=null;
    foreach(safeshield_wpml_languages() as $code=>$l)if(strpos($l['default_locale'],'en_')===0){$source_language=$code;break;}
    if(!$source_language)return safeshield_lui_error('Configured English source language is required for these gettext msgids.');
    foreach($ids as $id){
        if(!isset($found[$id])||!$found[$id]['observed_in_output'])return safeshield_lui_error('Only strings actually observed in the inspected frontend may be registered.');
        $s=$found[$id];$source_file=realpath(ABSPATH.$s['source']['file']);if(!$source_file||!safeshield_lui_source_allowed($source_file)||!is_readable($source_file)||hash_file('sha256',$source_file)!==$s['source']['sha256'])return safeshield_lui_error('Observed frontend source changed; inspect again.',409);$context='wordpress_local_frontend:'.$s['gettext_domain'];$name=$id;
        $row=safeshield_lui_snapshot_row($context,$name);if($row&&($row['value']!==$s['original']||$row['language']!==$source_language))return safeshield_lui_error('Existing WPML original differs; refusing to overwrite.',409);
        $before[$id]=$row;$plan[$id]=array('original'=>$s['original'],'context'=>$context,'name'=>$name,'source_language'=>$source_language,'existing_string_id'=>$row?(int)$row['id']:null);
    }
    if($dry)return array('dry_run'=>true,'language'=>$lang,'strings'=>$plan,'hash'=>$inspection['hash'],'changes'=>'Register missing originals and connect only this target language to frontend gettext; preserve all existing translations.');
    $backup=safeshield_gc_backup('frontend_string_registration',array('rows'=>$before,'registrations'=>$map));if(is_wp_error($backup))return $backup;
    $after=array();
    foreach($ids as $id){$p=$plan[$id];if(!$before[$id])icl_register_string($p['context'],$p['name'],$p['original'],false,$source_language);
        $row=safeshield_lui_snapshot_row($p['context'],$p['name']);
        if(!$row||$row['value']!==$p['original']||$row['language']!==$p['source_language']||($before[$id]&&$before[$id]!==$row))return safeshield_lui_error('Registration readback failed or changed an existing string; inspect backup before retrying.',500);
        $entry=isset($map[$id])?$map[$id]:array('context'=>$p['context'],'name'=>$p['name'],'languages'=>array());if(!in_array($lang,$entry['languages'],true))$entry['languages'][]=$lang;$map[$id]=$entry;$after[$id]=$row;
    }
    update_option('safeshield_lui_registrations',$map,false);
    if(get_option('safeshield_lui_registrations')!==$map)return safeshield_lui_error('Frontend mapping readback mismatch.',500);
    return array('dry_run'=>false,'language'=>$lang,'backup'=>$backup,'verified'=>true,'strings'=>$after,'rendered_translation_verified'=>false,'next_step'=>'Save target translations with existing WPML tool, then preview the frontend again.');
}
add_action('rest_api_init',function(){register_rest_route('safeshield/v1','/language-ui',array('methods'=>array('GET','POST'),'permission_callback'=>'safeshield_wpml_permission','callback'=>'safeshield_lui_dispatch'));});
