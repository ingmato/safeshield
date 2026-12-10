<?php
/** Scoped Complianz/WPML diagnostics and guarded translation maintenance. */
if (!defined('ABSPATH')) exit;
function safeshield_cp_error($message,$status=400){return new WP_Error('complianz_bridge',$message,array('status'=>$status));}
function safeshield_cp_hash($value){return hash('sha256',serialize($value));}
function safeshield_cp_locales(){return array('it'=>'it_IT','en-us'=>'en_US','de'=>'de_DE','fr'=>'fr_FR','es'=>'es_ES','pt-pt'=>'pt_PT');}
// Establish locale BEFORE Complianz's init-time translated document configuration.
function safeshield_cp_context(){
    $route=isset($_GET['rest_route'])?(string)$_GET['rest_route']:(isset($_SERVER['REQUEST_URI'])?parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH):'');
    if (!preg_match('~/(?:wp-json/)?safeshield/v1/complianz/?$~',$route))return;
    $code=isset($_GET['complianz_bridge_language'])?(string)$_GET['complianz_bridge_language']:'';$map=safeshield_cp_locales();
    if(!isset($map[$code]))return;
    add_filter('locale',function($locale)use($map,$code){return $map[$code];},9999);
    add_action('init',function()use($code,$map){
        try {
        if(defined('ICL_SITEPRESS_VERSION')&&safeshield_wpml_language($code))do_action('wpml_switch_language',$code);
        unload_textdomain('complianz-gdpr',true);
        $paths=array(WP_LANG_DIR.'/plugins/complianz-gdpr-'.$map[$code].'.mo');
        if(defined('CMPLZ_PATH'))$paths[]=CMPLZ_PATH.'languages/complianz-gdpr-'.$map[$code].'.mo';
        foreach($paths as $path){if(is_readable($path)&&load_textdomain('complianz-gdpr',$path,$map[$code]))break;}
        } catch (Throwable $e) { $GLOBALS['safeshield_cp_context_error']=$e->getMessage(); }
    },9);
}
safeshield_cp_context();
function safeshield_cp_languages(){
    global $sitepress;
    if(!is_object($sitepress))return array();
    return safeshield_wpml_languages();
}
function safeshield_cp_files($locale){
    $files=array();
    foreach(array('plugin'=>CMPLZ_PATH.'languages/','wordpress'=>WP_LANG_DIR.'/plugins/') as $scope=>$dir){
        foreach((array)glob($dir.'complianz-gdpr-'.$locale.'*') as $path){
            if(!is_file($path))continue;
            $name=basename($path);
            if(!preg_match('/^complianz-gdpr-'.preg_quote($locale,'/').'(?:-[a-f0-9]{32})?\.(?:mo|po|json|l10n\.php)$/D',$name))continue;
            $files[$scope.':'.$name]=array('bytes'=>filesize($path),'sha256'=>hash_file('sha256',$path));
        }
    }ksort($files);return $files;
}
function safeshield_cp_documents(){
    global $wpdb;
    $ids=$wpdb->get_col("SELECT DISTINCT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON p.ID=m.post_id AND m.meta_key='cmplz_shortcode' WHERE p.post_type='page' AND p.post_status NOT IN ('trash','auto-draft') AND (p.post_content LIKE '%cmplz-document%' OR p.post_content LIKE '%complianz/document%' OR m.meta_value <> '') ORDER BY p.ID LIMIT 2001");
    if(count($ids)>2000)return safeshield_cp_error('Too many document pages; refuse incomplete inspection.',413);
    $items=array();
    foreach($ids as $id){
        $p=get_post($id);$d=safeshield_wpml_document((int)$id);if(is_wp_error($d))return $d;
        $items[]=array('id'=>(int)$id,'language'=>$d['language'],'trid'=>$d['trid'],'translations'=>$d['translations'],'title'=>$p->post_title,'status'=>$p->post_status,'slug'=>$p->post_name,'modified'=>$p->post_modified_gmt,'content'=>$p->post_content,'shortcode_meta'=>get_post_meta($id,'cmplz_shortcode',true),'sync_status'=>get_post_meta($id,'cmplz_document_status',true),'url'=>get_permalink($id));
    }return $items;
}
function safeshield_cp_state(){
    global $sitepress;
    $langs=safeshield_cp_languages();$catalogs=array();$map=safeshield_cp_locales();
    foreach($langs as $code=>$l){$locale=isset($map[$code])?$map[$code]:$l['default_locale'];$catalogs[$code]=array('locale'=>$locale,'files'=>safeshield_cp_files($locale));}
    $docs=safeshield_cp_documents();if(is_wp_error($docs))return $docs;
    $cache=array();foreach((array)get_option('cmplz_transients',array()) as $key=>$value)if(strpos($key,'cmplz_shortcode_')===0||strpos($key,'page_links_')===0)$cache[$key]=$value;
    ksort($cache);
    $state=array('version'=>CMPLZ_VERSION,'languages'=>$langs,'default_language'=>$sitepress->get_default_language(),'hidden_languages'=>$sitepress->get_setting('hidden_languages'),'catalogs'=>$catalogs,'documents'=>$docs,'document_cache'=>$cache,'legal_configuration_hash'=>safeshield_cp_hash(get_option('cmplz_options',array())));
    return $state;
}
function safeshield_cp_snapshot(){
    $state=safeshield_cp_state();if(is_wp_error($state))return $state;
    return array('hash'=>safeshield_cp_hash($state),'state'=>$state);
}
function safeshield_cp_backup($kind,$value){
    $key='safeshield_complianz_backup_'.wp_generate_uuid4();
    if(!add_option($key,array('created'=>time(),'kind'=>$kind,'before'=>$value),'','no'))return safeshield_cp_error('Cannot save backup.',500);
    return $key;
}
function safeshield_cp_dispatch($r){
    try { return safeshield_cp_route($r); } catch (Throwable $e) { return safeshield_cp_error('Complianz operation failed: '.$e->getMessage(),500); }
}
function safeshield_cp_route($r){
    global $sitepress;
    if(!empty($GLOBALS['safeshield_cp_context_error']))return safeshield_cp_error('Language initialization failed: '.$GLOBALS['safeshield_cp_context_error'],500);
    if(!class_exists('COMPLIANZ')||!defined('CMPLZ_PATH'))return safeshield_cp_error('Complianz is not active.',501);
    if(!is_object($sitepress))return safeshield_cp_error('WPML is required for these scoped operations.',501);
    $op=(string)$r['operation'];$code=(string)$r['language'];$langs=safeshield_cp_languages();$map=safeshield_cp_locales();
    if($op==='capabilities')return array('bridge_version'=>'1.14.0','version'=>CMPLZ_VERSION,'premium'=>defined('cmplz_premium')&&cmplz_premium,'wpml_version'=>ICL_SITEPRESS_VERSION,'languages'=>$langs,'hidden_languages'=>$sitepress->get_setting('hidden_languages'),'write_languages'=>array('de','fr','es','pt-pt'),'render_supported'=>is_callable(array(COMPLIANZ::$document,'get_document_html')),'premium_catalog_api'=>class_exists('CMPLZ_Translation_Fetcher'),'operations'=>array('language_status','documents','preview','install_pack','repair','clear_cache'),'excluded'=>array('legal_wizard_configuration','publish_languages','static_document_replacement','arbitrary_plugin_files'));
    if(!isset($langs[$code])||!isset($map[$code]))return safeshield_cp_error('Unknown configured WPML language.');
    $snap=safeshield_cp_snapshot();if(is_wp_error($snap))return $snap;
    $public=$snap['state'];unset($public['document_cache']);
    if($op==='language_status'){
        $files=$public['catalogs'][$code]['files'];$mo=false;foreach(array_keys($files) as $key)if(substr($key,-3)==='.mo')$mo=true;
        return array('language'=>$code,'locale'=>$map[$code],'files'=>$files,'catalog_present'=>$mo,'english_fallback_possible'=>!$mo&&$code!=='en-us','translation_completeness'=>'not_inferred_from_file_presence','hash'=>$snap['hash'],'hidden_languages'=>$public['hidden_languages']);
    }
    if($op==='documents')return array('language'=>$code,'documents'=>array_values(array_filter($public['documents'],function($d)use($code){return $d['language']===$code;})),'all_document_associations'=>$public['documents'],'hash'=>$snap['hash'],'hidden_languages'=>$public['hidden_languages']);
    if($op==='preview'){
        if((string)$r['complianz_bridge_language']!==$code||get_locale()!==$map[$code]||$sitepress->get_current_language()!==$code)return safeshield_cp_error('Language context must be established before plugin initialization.');
        $id=absint($r['page_id']);$doc=null;foreach($public['documents'] as $d)if($d['id']===$id)$doc=$d;
        if(!$doc||$doc['language']!==$code)return safeshield_cp_error('Page is not a Complianz document in the requested language.');
        $data=COMPLIANZ::$document->get_document_data($id);
        if(empty($data['type']))return safeshield_cp_error('Cannot identify dynamic document type; no static rendering fallback.',422);
        if($doc['sync_status']==='unlink')return safeshield_cp_error('This document is detached from the dynamic generator.',422);
        // Match load_document(): synced shortcodes pass type/region, NOT a custom-document post ID.
        $html=COMPLIANZ::$document->get_document_html($data['type'],$data['region']);
        return array('page_id'=>$id,'language'=>$code,'effective_locale'=>get_locale(),'effective_wpml_language'=>$sitepress->get_current_language(),'document'=>$data,'html'=>$html,'text'=>wp_strip_all_tags($html),'rendered_hash'=>hash('sha256',$html),'hash'=>$snap['hash'],'public_frontend_verified'=>false);
    }
    if(!in_array($op,array('install_pack','repair','clear_cache'),true))return safeshield_cp_error('Unknown operation.');
    if(!in_array($code,array('de','fr','es','pt-pt'),true))return safeshield_cp_error('Writes are restricted to de, fr, es and pt-pt.',403);
    if(!is_string($r['expected_hash'])||!hash_equals($snap['hash'],$r['expected_hash']))return safeshield_cp_error('Configuration changed; inspect again.',409);
    if($r->get_method()!=='POST')return safeshield_cp_error('Maintenance operations require POST.',405);
    $dry=$r->get_param('dry_run')!==false;
    if(!$dry&&(!$r['allow_published_updates']||!current_user_can('manage_options')))return safeshield_cp_error('Live maintenance blocked by profile.',403);
    if($op==='install_pack'){
        if(!current_user_can('update_plugins'))return safeshield_cp_error('update_plugins capability required.',403);
        $files=$r['files'];if(!is_array($files)||count($files)>1000||!count($files))return safeshield_cp_error('No validated translation files supplied.');
        $dir=file_exists(WP_LANG_DIR.'/plugins/complianz-gdpr-'.$map[$code].'.mo')?WP_LANG_DIR.'/plugins/':CMPLZ_PATH.'languages/';
        $decoded=array();$before=array();$total=0;$has_mo=false;
        foreach($files as $name=>$value){
            if(!preg_match('/^complianz-gdpr-'.preg_quote($map[$code],'/').'(?:-[a-f0-9]{32})?\.(?:mo|po|json)$/D',$name))return safeshield_cp_error('Only requested locale MO/PO/JSON catalogs allowed.');
            $data=base64_decode($value['data'],true);if($data===false||hash('sha256',$data)!==$value['sha256'])return safeshield_cp_error('Catalog checksum mismatch.');
            $total+=strlen($data);if($total>20000000)return safeshield_cp_error('Catalog size limit exceeded.',413);
            if(substr($name,-3)==='.mo'){$has_mo=true;if(!in_array(substr($data,0,4),array("\xde\x12\x04\x95","\x95\x04\x12\xde"),true))return safeshield_cp_error('Invalid MO header.');}
            if(substr($name,-5)==='.json'&&json_decode($data,true)===null)return safeshield_cp_error('Invalid JSON catalog.');
            $path=$dir.$name;if(is_link($path))return safeshield_cp_error('Symlink catalog refused.');
            $before[$name]=file_exists($path)?base64_encode(file_get_contents($path)):null;$decoded[$name]=$data;
        }
        if(!$has_mo)return safeshield_cp_error('MO catalog required.');
        $plan=array('operation'=>$op,'language'=>$code,'files'=>array_keys($decoded),'source'=>'https://translations.complianz.io','hash'=>$snap['hash'],'dry_run'=>$dry);
        if($dry)return $plan;
        if(!is_writable($dir))return safeshield_cp_error('Plugin languages directory is not writable.');
        $backup=safeshield_cp_backup('catalogs',array('language'=>$code,'directory'=>$dir,'files'=>$before));if(is_wp_error($backup))return $backup;
        $failed=false;
        foreach($decoded as $name=>$data){$path=$dir.$name;if(file_put_contents($path,$data,LOCK_EX)!==strlen($data)||hash_file('sha256',$path)!==hash('sha256',$data)){$failed=true;break;}}
        if($failed){foreach($before as $name=>$data){$p=$dir.$name;if($data===null){if(file_exists($p))unlink($p);}else file_put_contents($p,base64_decode($data),LOCK_EX);}return safeshield_cp_error('Catalog write failed; rollback attempted. Inspect before retrying.',500);}
        $plan['backup']=$backup;$plan['verified']=true;$plan['after']=safeshield_cp_files($map[$code]);return $plan;
    }
    if($op==='clear_cache'){
        $entries=array();foreach($snap['state']['document_cache'] as $key=>$value){if(strpos($key,'page_links_')===0&&substr($key,-strlen($map[$code]))===$map[$code])$entries[$key]=$value;}
        $plan=array('operation'=>$op,'language'=>$code,'keys'=>array_keys($entries),'dry_run'=>$dry,'hash'=>$snap['hash'],'note'=>'Only locale-specific document-link caches. Shared lookup caches and other languages are preserved. WPML document HTML is generated dynamically.');if($dry||!count($entries))return $plan;
        $backup=safeshield_cp_backup('cache',$entries);if(is_wp_error($backup))return $backup;
        foreach(array_keys($entries) as $key)cmplz_delete_transient($key);
        $after=(array)get_option('cmplz_transients',array());foreach(array_keys($entries) as $key)if(isset($after[$key]))return safeshield_cp_error('Cache deletion not verified.',500);
        $plan['backup']=$backup;$plan['verified']=true;return $plan;
    }
    // Repair a pair of inspected existing pages; never create/publish pages or edit legal choices.
    $source=null;$target=null;foreach($public['documents'] as $d){if($d['id']===absint($r['source_page_id']))$source=$d;if($d['id']===absint($r['target_page_id']))$target=$d;}
    if(!$source||!$target||$source['language']!==$public['default_language']||$target['language']!==$code)return safeshield_cp_error('Select an existing source document in the default language and target document in the requested language.');
    if(!current_user_can('edit_post',$target['id']))return safeshield_cp_error('Target page is not editable.',403);
    if(!empty($source['translations'][$code])&&(int)$source['translations'][$code]['element_id']!==$target['id'])return safeshield_cp_error('Source already has another translation in this language.',409);
    if($target['trid']!==$source['trid']&&count($target['translations'])>1)return safeshield_cp_error('Target belongs to another translation group; automatic relinking refused.',409);
    if($target['sync_status']==='unlink'||$target['shortcode_meta']!=='')return safeshield_cp_error('Detached/customized documents require manual review; no override of legal content.',422);
    $shortcode=trim($source['content']);
    if(!preg_match('/^\[cmplz-document\s+[^\]\r\n]+\]$/D',$shortcode)||!preg_match('/^\[cmplz-document\s+[^\]\r\n]+\]$/D',trim($target['content'])))return safeshield_cp_error('Repair supports pure dynamic shortcode pages only; refuses replacing static text, blocks or builder layouts.',422);
    $data=COMPLIANZ::$document->get_document_data($source['id']);$target_data=COMPLIANZ::$document->get_document_data($target['id']);
    if(empty($data['type'])||$data['type']!==$target_data['type']||$data['region']!==$target_data['region'])return safeshield_cp_error('Document type/region mismatch; select the matching translation.');
    $plan=array('operation'=>'repair','language'=>$code,'source_page_id'=>$source['id'],'target_page_id'=>$target['id'],'shortcode'=>$shortcode,'relink'=>$target['trid']!==$source['trid'],'content_changes'=>$target['content']!==$shortcode,'dry_run'=>$dry,'hash'=>$snap['hash']);
    if($dry)return $plan;
    $backup=safeshield_cp_backup('document',array('target'=>$target,'source'=>$source));if(is_wp_error($backup))return $backup;
    if($plan['relink'])do_action('wpml_set_element_language_details',array('element_id'=>$target['id'],'element_type'=>'post_page','trid'=>$source['trid'],'language_code'=>$code,'source_language_code'=>$source['language'],'check_duplicates'=>true));
    if($plan['content_changes']){$result=wp_update_post(wp_slash(array('ID'=>$target['id'],'post_content'=>$shortcode)),true);if(is_wp_error($result))return $result;}
    // Keep the document dynamic; do not alter Elementor/Ohio/SEO or document-specific legal overrides.
    $after=safeshield_wpml_document($target['id']);
    if(is_wp_error($after)||$after['trid']!==$source['trid']||$after['language']!==$code||get_post($target['id'])->post_content!==$shortcode)return safeshield_cp_error('Repair readback mismatch. Backup saved; inspect before retrying.',500);
    $plan['backup']=$backup;$plan['verified']=true;$plan['after']=$after;return $plan;
}
add_action('rest_api_init',function(){register_rest_route('safeshield/v1','/complianz',array('methods'=>array('GET','POST'),'permission_callback'=>'safeshield_wpml_permission','callback'=>'safeshield_cp_dispatch'));});
