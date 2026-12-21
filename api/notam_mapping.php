<?php
declare(strict_types=1);
if(!defined('YC_NOTAM_MAPPING_INTERNAL')){http_response_code(404);exit;}

// Only the production cron writes derived geometry; HTTP requests never calculate it.
function notamMapAnchor(array $row): string {
    return strtoupper(trim((string)(($row['icao_location']??null)?:($row['location']??''))));
}
function notamMapAirports(PDO $pdo): array {
    $result=[];
    foreach(referenceRows($pdo,"SELECT id,ident,lat,lon FROM nav_points WHERE kind='airport' AND ident IS NOT NULL ORDER BY id",[]) as $row){
        $key=strtoupper(trim((string)$row['ident']));$lon=(float)$row['lon'];$lat=(float)$row['lat'];
        if($key===''||!is_finite($lon)||!is_finite($lat)||abs($lon)>180||abs($lat)>90)continue;
        if(!array_key_exists($key,$result)){$result[$key]=[(string)$row['id'],$lon,$lat];continue;}
        // Do not arbitrarily choose between conflicting airport positions.
        if($result[$key]!==null&&($result[$key][1]!==$lon||$result[$key][2]!==$lat))$result[$key]=null;
    }
    return $result;
}
function notamMapFdcCatalog(PDO $pdo): array {
    $catalog=[];
    $sql="SELECT nms_id,number,updated_at,last_updated,year,account_id,notam_type,status,geometry IS NOT NULL AS has_geometry FROM notams WHERE source='FAA_NMS' AND environment='production' AND TRIM(number) REGEXP '^[0-9]/[0-9]{4}$' ORDER BY nms_id";
    foreach(referenceRows($pdo,$sql,[]) as $row){
        $key=trim((string)$row['number']);
        if(isset($catalog[$key])){$catalog[$key]=['id'=>null,'stamp'=>'ambiguous'];continue;}
        $catalog[$key]=['id'=>(string)$row['nms_id'],'stamp'=>hash('sha256',json_encode($row,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE))];
    }
    return $catalog;
}
function notamMapSignature(array $row,?string $fdc,array $airports,array $catalog,string $baseline): string {
    return hash('sha256',json_encode([YC_NOTAM_MAP_ALGORITHM,$baseline,(string)$row['nms_id'],$row['updated_at']??null,$row['last_updated']??null,$row['number']??null,$row['notam_type']??null,$row['location']??null,$row['icao_location']??null,(int)($row['has_geometry']??0),$airports[notamMapAnchor($row)]??null,$fdc,$fdc!==null?($catalog[$fdc]['stamp']??null):null],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
}
function notamMapLedgerEntry(mixed $value): ?array {
    if(!is_string($value)||!preg_match('/^([MUX])([a-f0-9]{64})\|([0-9]\/[0-9]{4})?$/D',$value,$m))return null;
    return ['mapped'=>$m[1]==='M','invalid'=>$m[1]==='X','signature'=>$m[2],'fdc'=>($m[3]??'')!==''?$m[3]:null];
}
function notamMapLedgerMatches(array $row,?array $entry,string $signature): bool {
    if($entry===null||$entry['signature']!==$signature)return false;
    if(!$entry['mapped'])return ($row['map_hash']??null)===null;
    return strtolower((string)($row['map_hash']??''))===$signature&&($row['map_version']??null)===YC_NOTAM_MAP_ALGORITHM&&($row['map_updated_at']??null)===($row['updated_at']??null);
}
function notamMapFdcTarget(PDO $pdo,array $row,?string $fdc,array $catalog): ?array {
    $id=$fdc!==null?($catalog[$fdc]['id']??null):null;
    if(!is_string($id)||$id==='')return null;
    $q=$pdo->prepare("SELECT nms_id,number,year,notam_type,account_id,notam_text,raw_json,effective_start,effective_end,effective_end_raw,status,ST_AsGeoJSON(geometry,6) geometry FROM notams WHERE source='FAA_NMS' AND environment='production' AND nms_id=:id LIMIT 1");
    $q->execute(['id'=>$id]);$target=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    return is_array($target)?notamVerifiedFdcTarget($row,$target,$fdc):null;
}
// Same verified parsers as before, now executed once per changed record.
// The original FAA geometry and raw text remain untouched.
function notamMapPrepareGeometry(PDO $pdo,array $row,array $airports,array $catalog,?string $fdc): ?array {
    $source=$row;$source['geometry_source']='faa-geometry';
    $feature=feature($source);
    if($feature!==null)return ['feature'=>$feature,'reference'=>null,'navPoint'=>null];

    $explicit=explicitGeometry($row);
    if($explicit!==null&&($geometry=normalizeGeometry($explicit['geometry']))!==null){
        $source=$row;$source['geometry']=$geometry;$source['geometry_source']=$explicit['source'];
        $feature=feature($source);
        if($feature!==null){
            $feature['properties']['map_render_type']=$explicit['render_type'];
            $feature['properties']['explicit_radius_nm']=$explicit['explicit_radius_nm'];
            return ['feature'=>$feature,'reference'=>null,'navPoint'=>null];
        }
    }
    if(($verified=notamMapFdcTarget($pdo,$row,$fdc,$catalog))!==null){
        $source=$row;$source['geometry']=$verified['geometry'];$source['geometry_source']='referenced-notam';
        $feature=feature($source);
        if($feature!==null)return ['feature'=>$feature,'reference'=>$feature['properties']['geometry_source']==='referenced-notam'?$verified['targetId']:null,'navPoint'=>null];
    }
    $airport=$airports[notamMapAnchor($row)]??null;
    if(is_array($airport)){
        $source=$row;$source['geometry']=['type'=>'Point','coordinates'=>[$airport[1],$airport[2]]];$source['geometry_source']='airport-location';
        $feature=feature($source);
        if($feature!==null)return ['feature'=>$feature,'reference'=>null,'navPoint'=>$feature['properties']['geometry_source']==='airport-location'?$airport[0]:null];
    }
    $coordinates=extractCoordinates((string)($row['coordinates_raw']??''),true);
    if(count($coordinates)===1){
        $source=$row;$source['geometry']=['type'=>'Point','coordinates'=>$coordinates[0]];$source['geometry_source']='qline-coordinate';
        $feature=feature($source);
        if($feature!==null)return ['feature'=>$feature,'reference'=>null,'navPoint'=>null];
    }
    return null;
}
function notamMapStore(PDOStatement $insert,array $row,array $prepared,string $signature): void {
    $feature=$prepared['feature'];$m=$feature['properties'];
    $insert->execute(['id'=>(string)$row['nms_id'],'geometry'=>json_encode($feature['geometry'],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),'source'=>$m['geometry_source'],'accuracy'=>$m['geometry_accuracy'],'semantic'=>$m['semantic_class'],'group'=>$m['display_group'],'category'=>$m['category'],'subject'=>$m['q_subject'],'render'=>$m['map_render_type'],'radius'=>$m['explicit_radius_nm'],'reference'=>$prepared['reference'],'nav'=>$prepared['navPoint'],'hash'=>$signature,'version'=>YC_NOTAM_MAP_ALGORITHM,'updated'=>$row['updated_at']]);
}
function notamMapBuild(PDO $pdo,array $sync,int $maxRecords=8000,float $seconds=45.0): array {
    $started=microtime(true);
    if($pdo->inTransaction())throw new RuntimeException('Mapping requires a committed FAA dataset.');
    $baseline=(string)($sync['last_full_load']??'');
    if($baseline==='')throw new RuntimeException('NOTAM baseline is not available.');
    $revision=ycNotamDataRevision($sync);
    $path=ycNotamMapLedgerPath();
    $ledger=ycRuntimeReadJson($path,33554432);
    $previous=($ledger['version']??null)===YC_NOTAM_MAP_ALGORITHM&&($ledger['baseline']??null)===$baseline&&is_array($ledger['entries']??null)?$ledger['entries']:[];
    unset($ledger);
    $next=[];$dirty=[];$total=0;$rendered=0;$processed=0;$unmapped=0;$invalid=0;$invalidThisRun=0;
    $maxRecords=max(1,min(8000,$maxRecords));$seconds=max(1.0,min(45.0,$seconds));
    // All source writers use this cron lock. Read a consistent snapshot of source and dependency metadata.
    listReadSnapshot($pdo);
    try{
        $airports=notamMapAirports($pdo);$catalog=notamMapFdcCatalog($pdo);
        $meta="SELECT n.nms_id,n.updated_at,n.last_updated,n.number,n.notam_type,n.location,n.icao_location,n.geometry IS NOT NULL AS has_geometry,HEX(m.source_hash) AS map_hash,m.algorithm_version AS map_version,m.source_updated_at AS map_updated_at
            FROM notams n LEFT JOIN notam_map_geometry m ON m.nms_id=n.nms_id
            WHERE n.source='FAA_NMS' AND n.environment='production' AND UPPER(COALESCE(n.notam_type,''))<>'C' ORDER BY n.nms_id";
        foreach(referenceRows($pdo,$meta,[]) as $row){
            $id=(string)$row['nms_id'];$total++;
            $saved=$previous[$id]??null;unset($previous[$id]);
            $entry=notamMapLedgerEntry($saved);
            $signature=notamMapSignature($row,$entry['fdc']??null,$airports,$catalog,$baseline);
            if(notamMapLedgerMatches($row,$entry,$signature)){
                $next[$id]=$saved;$processed++;
                if($entry['mapped'])$rendered++;else{$unmapped++;if($entry['invalid'])$invalid++;}
            }elseif(count($dirty)<$maxRecords)$dirty[]=$id;
        }
        unset($previous,$row);
        // Remove only orphaned/cancellation-message derived rows. Never delete raw NOTAMs.
        $pdo->exec("DELETE m FROM notam_map_geometry m LEFT JOIN notams n ON n.nms_id=m.nms_id AND n.source='FAA_NMS' AND n.environment='production' AND UPPER(COALESCE(n.notam_type,''))<>'C' WHERE n.nms_id IS NULL");
        $insert=$pdo->prepare("INSERT INTO notam_map_geometry (nms_id,geometry,geometry_source,geometry_accuracy,semantic_class,display_group,category,q_subject,map_render_type,explicit_radius_nm,reference_nms_id,nav_point_id,source_hash,algorithm_version,source_updated_at)
            VALUES (:id,ST_GeomFromGeoJSON(:geometry,2),:source,:accuracy,:semantic,:group,:category,:subject,:render,:radius,:reference,:nav,UNHEX(:hash),:version,:updated)
            ON DUPLICATE KEY UPDATE geometry=VALUES(geometry),geometry_source=VALUES(geometry_source),geometry_accuracy=VALUES(geometry_accuracy),semantic_class=VALUES(semantic_class),display_group=VALUES(display_group),category=VALUES(category),q_subject=VALUES(q_subject),map_render_type=VALUES(map_render_type),explicit_radius_nm=VALUES(explicit_radius_nm),reference_nms_id=VALUES(reference_nms_id),nav_point_id=VALUES(nav_point_id),source_hash=VALUES(source_hash),algorithm_version=VALUES(algorithm_version),source_updated_at=VALUES(source_updated_at)");
        $delete=$pdo->prepare('DELETE FROM notam_map_geometry WHERE nms_id=:id');
        $deadline=microtime(true)+$seconds;$rebuilt=0;
        foreach(array_chunk($dirty,64) as $chunk){
            if(microtime(true)>=$deadline)break;
            $holders=implode(',',array_fill(0,count($chunk),'?'));
            $stmt=$pdo->prepare('SELECT '.columns(true,true).",n.updated_at,n.geometry IS NOT NULL AS has_geometry,CASE WHEN n.notam_text LIKE '%FDC%' THEN n.raw_json ELSE NULL END AS raw_json FROM notams n WHERE n.source='FAA_NMS' AND n.environment='production' AND n.nms_id IN ($holders) ORDER BY n.nms_id");
            $stmt->execute($chunk);
            // Consume the bounded result before FDC lookups or writes on the same connection.
            $records=$stmt->fetchAll(PDO::FETCH_ASSOC);$stmt->closeCursor();
            foreach($records as $row){
                $id=(string)$row['nms_id'];$fdc=notamFdcReferenceKey($row);
                $signature=notamMapSignature($row,$fdc,$airports,$catalog,$baseline);
                $prepared=notamMapPrepareGeometry($pdo,$row,$airports,$catalog,$fdc);
                $invalidGeometry=false;
                if($prepared!==null){
                    try{notamMapStore($insert,$row,$prepared,$signature);}
                    catch(PDOException $e){
                        if(!in_array((int)($e->errorInfo[1]??0),[3037,3038,3039,3040,4048,4049],true))throw $e;
                        $prepared=null;$invalid++;$invalidThisRun++;$invalidGeometry=true;
                    }
                }
                if($prepared===null){$delete->execute(['id'=>$id]);$unmapped++;}else$rendered++;
                $next[$id]=($prepared!==null?'M':($invalidGeometry?'X':'U')).$signature.'|'.($fdc??'');
                $processed++;$rebuilt++;
            }
            unset($records,$row,$prepared);
        }
        $ready=$processed===$total;
        $pdo->commit();
        // If the atomic ledger write fails, the same records are safely reconciled on the next run.
        // Do not publish READY until both the SQL transaction and the ledger write have completed.
        $ledger=['version'=>YC_NOTAM_MAP_ALGORITHM,'baseline'=>$baseline,'entries'=>$next];
        $encoded=json_encode($ledger,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
        if(strlen($encoded)>33554432)throw new RuntimeException('Mapping ledger exceeds the safe size limit.');
        unset($encoded);ycRuntimeWriteJson($path,$ledger);
        return ['status'=>$ready?'ready':'building','algorithm'=>YC_NOTAM_MAP_ALGORITHM,'revision'=>$revision,'generation'=>bin2hex(random_bytes(12)),'total'=>$total,'processed'=>$processed,'rendered'=>$rendered,'unmapped'=>$unmapped,'rebuilt'=>$rebuilt,'invalid'=>$invalid,'invalidThisRun'=>$invalidThisRun,'remaining'=>max(0,$total-$processed),'updatedAt'=>gmdate('c'),'durationMs'=>round((microtime(true)-$started)*1000,1)];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function notamMapPublished(mixed $before,mixed $after,array $sync): bool {
    return is_array($before)&&is_array($after)&&!empty($sync['baselineUtc'])&&!empty($sync['cronKnown'])&&empty($sync['loading'])
        &&($before['status']??null)==='ready'&&($after['status']??null)==='ready'
        &&($before['algorithm']??null)===YC_NOTAM_MAP_ALGORITHM&&($after['algorithm']??null)===YC_NOTAM_MAP_ALGORITHM
        &&is_string($before['generation']??null)&&$before['generation']!==''&&$before['generation']===($after['generation']??null)
        &&($before['revision']??null)===$sync['revision']&&($after['revision']??null)===$sync['revision']
        &&is_int($after['total']??null)&&($after['processed']??null)===$after['total'];
}
function notamMapReferenceActive(array $row,DateTimeImmutable $at,array $replacement,array $cancellation): bool {
    $id=$row['reference_nms_id']??null;if($id===null)return true;
    if((string)($row['target_id']??'')!==(string)$id||isset($replacement[$id])||isset($cancellation[$id])||strtoupper((string)($row['target_type']??''))==='C'||($row['target_status']??null)==='cancelled')return false;
    $issued=notamIssuedValue($row['event_issued']??null);
    $start=empty($row['target_start'])?false:strtotime((string)$row['target_start'].' UTC');
    $end=empty($row['target_end'])?false:strtotime((string)$row['target_end'].' UTC');
    if($issued===null||$start===false||($end===false&&strtoupper((string)($row['target_end_raw']??''))!=='PERM'))return false;
    return notamFdcAt(['issued'=>$issued,'start'=>$start,'end'=>$end===false?null:$end],$at->getTimestamp());
}
