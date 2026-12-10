<?php
/** Native Slider Revolution 7 background-only patches. */
if (!defined('ABSPATH')) exit;
function safeshield_sb_error($message,$status=400){return new WP_Error('slide_background',$message,array('status'=>$status));}
function safeshield_sb_media($value,$kind){
    if(is_int($value)&&$value>0){
        if(get_post_type($value)!=='attachment'||get_post_status($value)==='trash'||!current_user_can('read_post',$value))return safeshield_sb_error('Media attachment is unavailable.');
        $mime=get_post_mime_type($value);
        if(($kind==='image'&&strpos($mime,'image/')!==0)||($kind==='video'&&!in_array($mime,array('video/mp4','video/webm'),true)))return safeshield_sb_error('Media has an unsupported MIME type. Use MP4/WebM video or an image.');
        $url=wp_get_attachment_url($value);
    }elseif(is_string($value)){$url=$value;}else return safeshield_sb_error('Use a positive attachment ID or HTTPS media URL.');
    $parts=wp_parse_url($url);
    if(!is_array($parts)||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass']))return safeshield_sb_error('Use an HTTPS URL without embedded credentials.');
    $ext=strtolower(pathinfo($parts['path']??'',PATHINFO_EXTENSION));
    if(!in_array($ext,$kind==='video'?array('mp4','webm'):array('jpg','jpeg','png','webp','avif','gif'),true))return safeshield_sb_error('Unsupported media extension.');
    return $url;
}
function safeshield_sb_plan($document,$id,$changes){
    if(!isset($document['slides'][$id]))return safeshield_sb_error('Slide does not belong to this module.',404);
    $slide=$document['slides'][$id];$layers=$slide['layers'];$keys=array();
    foreach($layers as $key=>$layer)if(($layer['subtype']??'')==='slidebg')$keys[]=$key;
    if(count($keys)!==1||version_compare((string)($slide['params']['version']??'0'),'7.0','<'))return safeshield_sb_error('Requires one native Slider Revolution 7 slidebg layer. This schema is unsupported; no changes made.',501);
    if(!is_array($changes)||!$changes||array_diff(array_keys($changes),array('type','source','poster','autoplay','muted','playsinline','mobile_playback','loop')))return safeshield_sb_error('Unsupported or empty background changes.');
    foreach(array('autoplay','muted','playsinline','mobile_playback','loop') as $name)if(array_key_exists($name,$changes)&&!is_bool($changes[$name]))return safeshield_sb_error($name.' must be a boolean.');
    $key=$keys[0];$previous=$layers[$key]['bg']??array();$bg=$previous;
    $type=$changes['type']??(($bg['type']??'')==='video'?'html5':($bg['type']??''));
    if(!in_array($type,array('html5','image'),true))return safeshield_sb_error('Supported background types are html5 and image.');
    if(isset($changes['source'])){$url=safeshield_sb_media($changes['source'],$type==='html5'?'video':'image');if(is_wp_error($url))return $url;}
    if($type==='html5'){
        if(!isset($changes['source'])&&(($bg['video']['type']??'')!=='html5'||empty($bg['video']['src'])))return safeshield_sb_error('An MP4/WebM source is required when switching to HTML5.');
        $bg['type']='video';$bg['video']['type']='html5';
        if(isset($url))$bg['video']['src']=$url;
        foreach(array('autoplay'=>'autoPlay','muted'=>'mute','playsinline'=>'inline','loop'=>'loop') as $from=>$to)if(array_key_exists($from,$changes))$bg['video'][$to]=$changes[$from];
        if(isset($changes['poster'])){$poster=safeshield_sb_media($changes['poster'],'image');if(is_wp_error($poster))return $poster;$bg['video']['poster']['src']=$poster;}
        if(isset($changes['mobile_playback']))$bg['video']['poster']['insteadVideo']=!$changes['mobile_playback'];
        if(($bg['video']['autoPlay']??true)&&(!($bg['video']['mute']??true)||!($bg['video']['inline']??true)))return safeshield_sb_error('Autoplay requires muted=true and playsinline=true for reliable browser/mobile compatibility.');
        if($changes['mobile_playback']??false){
            if(($document['params']['general']['disableOnMobile']??false)||!($document['params']['general']['autoPlayVideoMobile']??true))return safeshield_sb_error('Module settings or poster.insteadVideo block mobile playback; inspect them separately. Global/module settings were not changed.',409);
            if(isset($layers[$key]['vis'])&&is_array($layers[$key]['vis'])&&end($layers[$key]['vis'])===false)return safeshield_sb_error('The background layer is hidden at the mobile breakpoint; inspect visibility separately.',409);
        }
    }else{
        if(array_intersect(array_keys($changes),array('poster','autoplay','muted','playsinline','mobile_playback','loop')))return safeshield_sb_error('Video options require type=html5.');
        if(!isset($url))return safeshield_sb_error('An image source is required.');
        $bg['type']='image';$bg['image']['src']=$url;
        // Explicit responsive URLs override src in SR7. Replace only actual URLs, retaining inheritance markers.
        if(isset($bg['image']['srcs']))foreach($bg['image']['srcs'] as &$src){if($src!=='#a'&&$src!=='')$src=$url;}unset($src);
    }
    $layers[$key]['bg']=$bg;
    return array('key'=>$key,'previous'=>$previous,'proposed'=>$bg,'layers'=>$layers);
}
function safeshield_sb_update($request){
    $b=$request->get_json_params();
    if(!is_array($b)||array_diff(array_keys($b),array('slider_id','slide_id','changes','expected_hash','dry_run','allow_published_updates')))return safeshield_sb_error('Unknown request fields.');
    if(!isset($b['dry_run'])||!is_bool($b['dry_run']))return safeshield_sb_error('dry_run must be a boolean.');
    $slider_id=absint($b['slider_id']??0);$id=absint($b['slide_id']??0);
    $before=safeshield_gc_slider($slider_id);if(is_wp_error($before))return $before;
    $hash=safeshield_gc_hash($before);
    if(!is_string($b['expected_hash']??null)||!hash_equals($hash,$b['expected_hash']))return safeshield_sb_error('Module changed since inspection. Read it again before updating.',409);
    $plan=safeshield_sb_plan($before,$id,$b['changes']??null);if(is_wp_error($plan))return $plan;
    $result=array('slider_id'=>$slider_id,'slide_id'=>$id,'background_layer_key'=>$plan['key'],'previous'=>$plan['previous'],'proposed'=>$plan['proposed'],'hash'=>$hash,'dry_run'=>$b['dry_run'],'saved'=>false,'readback'=>null,'warnings'=>array('Autoplay depends on browser policy, power-saving/data-saving settings and the media encoding.'));
    if($b['dry_run'])return $result;
    if(($b['allow_published_updates']??false)!==true)return safeshield_sb_error('Site profile blocks live slider updates.',403);
    if(!add_option('safeshield_slide_background_lock_'.$slider_id,time(),'',false))return safeshield_sb_error('Another background update is in progress. Inspect before retrying.',409);
    $written=false;$backup=null;
    try{
        $fresh=safeshield_gc_slider($slider_id);if(is_wp_error($fresh)||!hash_equals($hash,safeshield_gc_hash($fresh)))return safeshield_sb_error('Module changed before save.',409);
        $backup=safeshield_gc_backup('slide_background',$before['slides'][$id]);if(is_wp_error($backup))return $backup;
        $fresh=safeshield_gc_slider($slider_id);if(is_wp_error($fresh)||!hash_equals($hash,safeshield_gc_hash($fresh)))return safeshield_sb_error('Module changed while preparing backup.',409);
        $slide=new RevSliderSlide();$slide->init_by_id($id);$slide->set_layers_raw($plan['layers']);$written=true;$slide->save_layers();
        $after=safeshield_gc_slider($slider_id);$expected=$before;$expected['slides'][$id]['layers']=$plan['layers'];
        if(is_wp_error($after)||safeshield_gc_hash($after)!==safeshield_gc_hash($expected))throw new RuntimeException('readback_mismatch');
        $cache=RevSliderGlobals::instance()->get('RevSliderCache');if(is_object($cache))$cache->clear_transients_by_slider($slider_id);
        do_action('revslider_slide_updateSlideFromData_post',false,array('slider_id'=>$slider_id,'slide_id'=>$id,'params'=>wp_json_encode($before['slides'][$id]['params']),'layers'=>wp_json_encode($plan['layers']),'settings'=>wp_json_encode($before['slides'][$id]['settings'])),$slide);
        $final=safeshield_gc_slider($slider_id);if(is_wp_error($final)||safeshield_gc_hash($final)!==safeshield_gc_hash($expected))throw new RuntimeException('post_hook_mismatch');
        return array_merge($result,array('saved'=>true,'dry_run'=>false,'backup_id'=>$backup,'readback'=>$final['slides'][$id]['layers'][$plan['key']]['bg'],'hash'=>safeshield_gc_hash($final),'verified'=>true,'cache_invalidated'=>array('revolution_module_transients')));
    }catch(Throwable $e){
        $restored=false;
        if($written){try{$restore=new RevSliderSlide();$restore->init_by_id($id);$restore->set_layers_raw($before['slides'][$id]['layers']);$restore->save_layers();$check=safeshield_gc_slider($slider_id);$restored=!is_wp_error($check)&&safeshield_gc_hash($check)===$hash;$cache=RevSliderGlobals::instance()->get('RevSliderCache');if(is_object($cache))$cache->clear_transients_by_slider($slider_id);}catch(Throwable $ignored){}}
        return new WP_Error('slide_background_save','Background save failed. Inspect module before retrying.',array('status'=>500,'backup_id'=>$backup,'original_restored'=>$restored,'error_class'=>get_class($e)));
    }finally{delete_option('safeshield_slide_background_lock_'.$slider_id);}
}
add_action('rest_api_init',function(){register_rest_route('safeshield/v1','/slide-background',array('methods'=>'POST','callback'=>'safeshield_sb_update','permission_callback'=>function(){return current_user_can('manage_options');}));});
