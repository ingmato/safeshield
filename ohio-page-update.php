<?php
/** Guarded, page-local updates of Ohio's native ACF Page Settings. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
function safeshield_op_error( $message, $status = 400 ) { return new WP_Error( 'ohio_page_update', $message, array( 'status' => $status ) ); }
function safeshield_op_fields( $id ) {
    if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) || ! function_exists( 'acf_update_value' ) ) { return array(); }
    $theme = wp_get_theme( get_template() );
    if ( 'ohio' !== strtolower( (string) $theme->get( 'TextDomain' ) ) ) { return array(); }
    $result = array();
    foreach ( acf_get_field_groups( array( 'post_id' => $id ) ) as $group ) {
        // This exact local group is registered by Ohio inc/tgmpa/acf-php/page.php.
        if ( 'group_59390deae2279' !== $group['key'] ) { continue; }
        safeshield_op_collect( (array) acf_get_fields( $group ), $result );
    }
    ksort( $result ); return $result;
}
function safeshield_op_collect( $fields, &$result ) {
    foreach ( $fields as $field ) {
        if ( 'clone' === $field['type'] ) { safeshield_op_collect( (array) ( $field['sub_fields'] ?? array() ), $result ); continue; }
        $name = $field['name'] ?? '';
        if ( 0 !== strpos( $name, 'page_' ) || preg_match( '/css|script|javascript|code/i', $name ) ) { continue; }
        if ( ! in_array( $field['type'], array( 'text', 'textarea', 'number', 'range', 'true_false', 'inherited_checkbox', 'select', 'radio', 'button_group', 'checkbox', 'image', 'color_picker', 'ohio_color', 'ohio_typo' ), true ) ) { continue; }
        // Match the reference written by ACF's native cloned-field prepare filter.
        if ( isset( $field['__key'] ) ) { $field['key'] = $field['__key']; }
        if ( isset( $result[$name] ) && $result[$name]['key'] !== $field['key'] ) { continue; }
        $result[$name] = $field;
    }
}
function safeshield_op_schema( $fields ) {
    $schema = array();
    foreach ( $fields as $name => $f ) {
        $schema[$name] = array( 'key' => $f['key'], 'type' => $f['type'], 'label' => wp_strip_all_tags( $f['label'] ?? $name ), 'choices' => $f['choices'] ?? array(), 'conditional_logic' => $f['conditional_logic'] ?? false );
        if ( 'ohio_typo' === $f['type'] ) { $schema[$name]['patch_keys'] = array( 'color' ); $schema[$name]['semantics'] = 'Merge color into existing native typography JSON; preserve every other typography property.'; }
    }
    return $schema;
}
function safeshield_op_snapshot( $id ) {
    $p = get_post( $id ); $meta = get_post_meta( $id ); ksort( $meta );
    return array( 'id' => $id, 'status' => $p->post_status, 'modified_gmt' => $p->post_modified_gmt, 'meta' => $meta );
}
function safeshield_op_hash( $snapshot ) { return hash( 'sha256', serialize( $snapshot ) ); }
function safeshield_op_values( $id, $fields ) {
    $values = array(); foreach ( $fields as $name => $f ) { $values[$name] = get_post_meta( $id, $name, true ); } return $values;
}
function safeshield_op_color( $value ) {
    if ( ! is_string( $value ) ) { return false; }
    if ( '' === $value || 'inherit' === $value || 'transparent' === $value || preg_match( '/^#(?:[a-f0-9]{3}|[a-f0-9]{4}|[a-f0-9]{6}|[a-f0-9]{8})$/iD', $value ) ) { return true; }
    if ( preg_match( '/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})(?:\s*,\s*(0(?:\.\d+)?|1(?:\.0+)?))?\s*\)$/D', $value, $m ) ) { return (int)$m[1] <= 255 && (int)$m[2] <= 255 && (int)$m[3] <= 255 && ( 0 === strpos($value,'rgba(') ? isset($m[4]) : !isset($m[4]) ); }
    return false;
}
function safeshield_op_validate( $value, $field, $old ) {
    $type = $field['type'];
    if ( 'ohio_typo' === $type ) {
        if ( ! is_array( $value ) || ! $value || array_diff( array_keys( $value ), array( 'color' ) ) || ! safeshield_op_color( $value['color'] ?? null ) ) { return safeshield_op_error( 'Typography accepts a color patch only, e.g. {"color":"#ffffff"}.' ); }
        if ( is_array( $old ) ) { $base = $old; }
        elseif ( '' === $old || 'inherit' === $old ) { $base = array(); }
        else { $base = json_decode( (string) $old, true ); if ( ! is_array( $base ) || ($base && array_values($base) === $base) ) { return safeshield_op_error( 'Existing typography is not a recognized native JSON object.' ); } }
        $base['color'] = $value['color']; return is_array( $old ) ? $base : wp_json_encode( $base, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }
    if ( in_array( $type, array( 'ohio_color', 'color_picker' ), true ) ) { return safeshield_op_color($value) ? $value : safeshield_op_error('Invalid color.'); }
    if ( 'image' === $type ) {
        if ( ! is_int($value) || $value < 0 || ($value && ( ! wp_attachment_is_image($value) || 'trash' === get_post_status($value) || ! current_user_can('read_post',$value) )) ) { return safeshield_op_error('Image must be an existing, readable image attachment ID (integer); 0 clears it.'); }
        if ( $value ) {
            $file = get_attached_file($value);
            if ( ! is_string($file) || ! is_file($file) ) { return safeshield_op_error('Image attachment file is unavailable.'); }
            $bytes = (int)filesize($file); $dimensions = wp_get_attachment_metadata($value);
            foreach (array('width','height') as $dim) {
                $actual = (int)($dimensions[$dim]??0);
                if ((!empty($field['min_'.$dim]) && $actual<(int)$field['min_'.$dim]) || (!empty($field['max_'.$dim]) && $actual>(int)$field['max_'.$dim])) return safeshield_op_error('Image dimensions are outside ACF field limits.');
            }
            if (!empty($field['min_size']) && $bytes<(float)$field['min_size']*1048576) return safeshield_op_error('Image is below the ACF field size limit.');
            if ( ! empty($field['mime_types']) && ! in_array(strtolower(pathinfo(get_attached_file($value), PATHINFO_EXTENSION)),array_map('trim',explode(',',$field['mime_types'])),true) ) { return safeshield_op_error('Image format is not allowed by this ACF field.'); }
            if ( ! empty($field['max_size']) && $bytes > (float)$field['max_size']*1048576 ) { return safeshield_op_error('Image exceeds the ACF field size limit.'); }
        }
        return $value;
    }
    if ( 'inherited_checkbox' === $type ) { return in_array($value,array('inherit','1','0',1,0,true,false),true) ? ( is_bool($value) ? ($value?'1':'0') : (string)$value ) : safeshield_op_error('Use inherit, 1 or 0.'); }
    if ( 'true_false' === $type ) { return in_array($value,array(1,0,true,false,'1','0'),true) ? (string)(int)$value : safeshield_op_error('Use a boolean or 0/1.'); }
    if ( in_array($type,array('number','range'),true) ) {
        if ( is_bool($value) || !is_numeric($value) || !is_finite((float)$value) || (isset($field['min']) && ''!==$field['min'] && $value<$field['min']) || (isset($field['max']) && ''!==$field['max'] && $value>$field['max']) ) { return safeshield_op_error('Number is outside the ACF field limits.'); } return (string)$value;
    }
    if ( in_array($type,array('select','radio','button_group','checkbox'),true) ) {
        $multi = 'checkbox'===$type || !empty($field['multiple']); $values = $multi ? $value : array($value);
        if ( !is_array($values) || (!$multi && is_array($value)) ) { return safeshield_op_error('Invalid choice value.'); }
        foreach ($values as $v) { if (!is_string($v) || !array_key_exists($v,$field['choices']??array())) { if (''===$v && !empty($field['allow_null'])) continue; return safeshield_op_error('Choice is not registered in the native ACF field.'); } }
        return $value;
    }
    if ( !is_string($value) || strlen($value)>20000 || wp_strip_all_tags($value)!==$value || ( !empty($field['maxlength']) && mb_strlen($value)>(int)$field['maxlength'] ) ) { return safeshield_op_error('Use plain text within the ACF field length limit.'); }
    return $value;
}
function safeshield_op_clear_cache( $id, $fields ) {
    foreach ($fields as $name=>$field) { if(function_exists('acf_flush_value_cache')) acf_flush_value_cache($id,$name); }
    clean_post_cache($id); wp_cache_delete($id,'post_meta');
    $cleared=array('acf_page_values','post_meta','post_object');
    // OhioOptions caches only global_ values in OhioOptionsCache; page values use ACF.
    if(function_exists('rocket_clean_post')) { rocket_clean_post($id); $cleared[]='wp_rocket_page'; }
    if(function_exists('w3tc_flush_post')) { w3tc_flush_post($id); $cleared[]='w3tc_page'; }
    return $cleared;
}
function safeshield_op_update( $request ) {
    $id=absint($request['id']);$page=safeshield_rest_get_ohio_settings_page($id);if(is_wp_error($page))return $page;
    if(!current_user_can('edit_post',$id))return safeshield_op_error('Cannot edit this page.',403);
    $input=$request->get_json_params();
    if(!is_array($input)||!isset($input['changes'])||!is_array($input['changes'])||!$input['changes']||array_diff(array_keys($input),array('changes','dry_run','expected_hash','allow_published_updates')))return safeshield_op_error('Supply only changes, dry_run, expected_hash and the connector published-update guard.');
    $dry=$input['dry_run']??true;if(!is_bool($dry))return safeshield_op_error('dry_run must be boolean.');
    $before=safeshield_op_snapshot($id);$hash=safeshield_op_hash($before);$expected=$input['expected_hash']??null;
    if((null!==$expected&&(!is_string($expected)||!hash_equals($hash,$expected)))||(!$dry&&null===$expected))return safeshield_op_error('Stale or missing expected_hash. Inspect or preview again.',409);
    if(!$dry && in_array($page->post_status,array('publish','private','future'),true) && true!==($input['allow_published_updates']??false))return safeshield_op_error('Published/private/scheduled page updates are blocked for this site.',403);
    $fields=safeshield_op_fields($id);$validated=array();$previous=array();
    foreach($input['changes'] as $name=>$value){
        if(!isset($fields[$name]))return safeshield_op_error('Unknown, unsupported or non-native Ohio page field: '.$name);
        if(count(get_post_meta($id,$name,false))>1||count(get_post_meta($id,'_'.$name,false))>1)return safeshield_op_error('Multiple metadata rows: inspect before editing.',409);
        $previous[$name]=get_post_meta($id,$name,true);$valid=safeshield_op_validate($value,$fields[$name],$previous[$name]);if(is_wp_error($valid))return $valid;$validated[$name]=$valid;
    }
    $response=array('id'=>$id,'status'=>$page->post_status,'dry_run'=>$dry,'hash'=>$hash,'previous'=>$previous,'proposed'=>$validated,'changed_fields'=>array_keys($validated),'readback'=>null);
    if($dry)return $response;
    $lock='safeshield_ohio_page_lock_'.$id;
    if(!add_option($lock,array('created'=>gmdate('c')),'',false))return safeshield_op_error('Page update already in progress. Inspect before retrying.',409);
    try {
        if(!hash_equals($hash,safeshield_op_hash(safeshield_op_snapshot($id))))return safeshield_op_error('Concurrent change detected before writing.',409);
        $backup=array();foreach($validated as $name=>$v){foreach(array($name,'_'.$name) as $key){$backup[$key]=$before['meta'][$key]??array();}}
        $backup_id='safeshield_ohio_page_backup_'.wp_generate_uuid4();if(!add_option($backup_id,array('page_id'=>$id,'created'=>gmdate('c'),'meta'=>$backup),'',false))return safeshield_op_error('Backup failed; update cancelled.',500);
        if(!hash_equals($hash,safeshield_op_hash(safeshield_op_snapshot($id))))return safeshield_op_error('Concurrent change detected after backup.',409);
        foreach($validated as $name=>$value){acf_update_value(wp_slash($value),$id,$fields[$name]);}
        $cleared=safeshield_op_clear_cache($id,array_intersect_key($fields,$validated));$after=safeshield_op_snapshot($id);$readback=array();$ok=true;
        foreach($validated as $name=>$value){$readback[$name]=get_post_meta($id,$name,true);if($readback[$name]!== (is_int($value)?(string)$value:$value)||get_post_meta($id,'_'.$name,true)!==$fields[$name]['key'])$ok=false;}
        $untouched_before=$before['meta'];$untouched_after=$after['meta'];foreach(array_keys($backup) as $key){unset($untouched_before[$key],$untouched_after[$key]);}
        if($untouched_before!==$untouched_after||$before['status']!==$after['status']||$before['modified_gmt']!==$after['modified_gmt'])$ok=false;
        if(!$ok){
            foreach($backup as $key=>$rows){delete_post_meta($id,$key);foreach($rows as $v){add_post_meta($id,$key,wp_slash(maybe_unserialize($v)));}}
            safeshield_op_clear_cache($id,array_intersect_key($fields,$validated));$restored=true;foreach($backup as $key=>$rows){if(get_post_meta($id,$key,false)!==array_map('maybe_unserialize',$rows))$restored=false;}
            return new WP_Error('ohio_page_readback_failed','Readback mismatch or concurrent/unrelated change. Selected fields restored; inspect before retrying.',array('status'=>409,'restored'=>$restored,'backup_id'=>$backup_id,'previous'=>$previous,'readback'=>$readback));
        }
        return array_merge($response,array('saved'=>true,'backup_id'=>$backup_id,'readback'=>$readback,'hash'=>safeshield_op_hash($after),'cache_invalidated'=>$cleared));
    } catch (Throwable $e) {
        $restored = null;
        if (isset($backup)) {
            foreach($backup as $key=>$rows){delete_post_meta($id,$key);foreach($rows as $v){add_post_meta($id,$key,wp_slash(maybe_unserialize($v)));}}
            safeshield_op_clear_cache($id,array_intersect_key($fields,$validated));$restored=true;
            foreach($backup as $key=>$rows){if(get_post_meta($id,$key,false)!==array_map('maybe_unserialize',$rows))$restored=false;}
        }
        return new WP_Error('ohio_page_update_exception','Update failed; selected fields restoration attempted. Inspect before retrying.',array('status'=>500,'exception_type'=>get_class($e),'restored'=>$restored,'backup_id'=>$backup_id??null));
    } finally {delete_option($lock);}
}
add_action('rest_api_init',function(){register_rest_route('safeshield/v1','/ohio-page-settings/(?P<id>\d+)',array('methods'=>'POST','callback'=>'safeshield_op_update','permission_callback'=>'safeshield_rest_ohio_page_read_permission'));});
