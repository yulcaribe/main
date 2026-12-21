<?php
declare(strict_types=1);

const YC_RUNTIME_RETENTION_DAYS = 3;
const YC_RUNTIME_MAX_LOG_CONTEXT_BYTES = 12288;

// Persistent application diagnostics are protected by health/runtime/.htaccess.
function ycRuntimeRoot(): string {
    $dir=dirname(__DIR__).DIRECTORY_SEPARATOR.'health'.DIRECTORY_SEPARATOR.'runtime';
    if(is_link($dir)||!is_dir($dir)||!is_file($dir.DIRECTORY_SEPARATOR.'.htaccess'))throw new RuntimeException('Protected Health runtime directory is unavailable.');
    return $dir;
}
function ycRuntimeLegacyRoot(): string{return dirname(__DIR__).DIRECTORY_SEPARATOR.'logs';}
function ycRuntimeDirAt(string $root,string $kind): string {
    if(is_link($root)||!is_dir($root))throw new RuntimeException('Runtime storage root is unavailable.');
    $dir=$root.DIRECTORY_SEPARATOR.$kind;
    if(is_link($dir))throw new RuntimeException('Runtime storage directory must not be a symlink.');
    if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Runtime storage directory could not be created.');
    return $dir;
}
function ycRuntimeMigrationComplete(): bool {
    $marker=ycRuntimeRoot().DIRECTORY_SEPARATOR.'migration-v1.json';
    if(is_link($marker))throw new RuntimeException('Unsafe runtime migration marker.');
    return is_file($marker);
}
function ycRuntimeStateRoot(): string {
    // A request keeps the same state root even if migration completes concurrently.
    // The NMS cron switches only while holding its existing exclusive pull lock.
    static $root=null;
    if($root===null)$root=ycRuntimeMigrationComplete()?ycRuntimeRoot():ycRuntimeLegacyRoot();
    return $root;
}
function ycRuntimeDir(string $kind): string {
    if(!in_array($kind,['nms','health','raw-nms','state','php'],true))throw new InvalidArgumentException('Unknown runtime storage kind.');
    return ycRuntimeDirAt($kind==='state'?ycRuntimeStateRoot():ycRuntimeRoot(),$kind);
}
function ycRuntimeStatePath(string $name): string {
    if(!preg_match('/^[A-Za-z0-9_.-]+$/D',$name))throw new InvalidArgumentException('Invalid state filename.');
    return ycRuntimeDir('state').DIRECTORY_SEPARATOR.$name;
}
function ycRuntimeMigrateLegacy(): void {
    // Called by the production NMS cron AFTER acquiring its existing lock.
    // Copy and verify state before switching; never reset a saved FAA pull limit.
    $root=ycRuntimeRoot();$old=ycRuntimeLegacyRoot();
    if(is_link($old))throw new RuntimeException('Unsafe legacy runtime directory.');
    if(!ycRuntimeMigrationComplete()){
        $newState=ycRuntimeDirAt($root,'state');
        $oldState=$old.DIRECTORY_SEPARATOR.'state';
        if(is_link($oldState))throw new RuntimeException('Unsafe legacy state directory.');
        if(is_dir($oldState))foreach(new DirectoryIterator($oldState)as$file){
            if($file->isDot()||!preg_match('/^[A-Za-z0-9_.-]+\.json$/D',$file->getFilename()))continue;
            if($file->isLink()||!$file->isFile())throw new RuntimeException('Unsafe legacy runtime state file.');
            $from=$file->getPathname();$to=$newState.DIRECTORY_SEPARATOR.$file->getFilename();
            if(is_link($to))throw new RuntimeException('Unsafe destination runtime state file.');
            $tmp=$to.'.migration.'.getmypid().'.'.bin2hex(random_bytes(4));
            try{
                if(!@copy($from,$tmp))throw new RuntimeException('Legacy runtime state could not be copied.');
                @chmod($tmp,0600);
                $hash=@hash_file('sha256',$from);$copied=@hash_file('sha256',$tmp);
                if($hash===false||$copied!==$hash||!@rename($tmp,$to))throw new RuntimeException('Legacy runtime state copy could not be verified.');
            }finally{if(is_file($tmp))@unlink($tmp);}
        }
        ycRuntimeWriteJson($root.DIRECTORY_SEPARATOR.'migration-v1.json',['completedAt'=>gmdate('c'),'source'=>'logs/state']);
    }
    // Existing logs are moved without overwriting active daily files. Old state
    // stays as a migration backup, never as an active pull-limit source.
    $history=ycRuntimeDirAt($root,'history');
    foreach(['nms','health','raw-nms']as$kind){
        $source=$old.DIRECTORY_SEPARATOR.$kind;
        if(!is_dir($source)||is_link($source))continue;
        $active=ycRuntimeDirAt($root,$kind);$archive=ycRuntimeDirAt($history,$kind);
        $pattern=ycRuntimeLogPattern($kind);
        foreach(new DirectoryIterator($source)as$file){
            if($file->isDot()||$file->isLink()||!$file->isFile()||!preg_match($pattern,$file->getFilename()))continue;
            $dest=$active.DIRECTORY_SEPARATOR.$file->getFilename();
            if(file_exists($dest)||is_link($dest))$dest=$archive.DIRECTORY_SEPARATOR.$file->getFilename();
            if(!file_exists($dest)&&!is_link($dest))@rename($file->getPathname(),$dest);
        }
    }
    $archive=ycRuntimeDirAt($history,'php');
    foreach(['api'=>dirname(__DIR__).'/api/error_log','root'=>dirname(__DIR__).'/error_log']as$label=>$from){
        if(!is_file($from)||is_link($from))continue;
        $mtime=@filemtime($from);
        $name='php-legacy-'.$label.'-'.gmdate('Y-m-d',$mtime===false?time():$mtime).'.log';
        $dest=$archive.DIRECTORY_SEPARATOR.$name;
        if(!file_exists($dest)&&!is_link($dest)&&@rename($from,$dest))@chmod($dest,0600);
    }
}
function ycRuntimeReadJson(string $path,int $maxBytes=1048576): ?array {
    if(!is_file($path)||is_link($path))return null;$size=@filesize($path);if($size===false||$size<1||$size>$maxBytes)return null;
    $fh=@fopen($path,'rb');if(!$fh)return null;try{$raw=stream_get_contents($fh,$maxBytes+1);}finally{fclose($fh);}
    if(!is_string($raw)||strlen($raw)>$maxBytes)return null;$decoded=json_decode($raw,true);return is_array($decoded)?$decoded:null;
}
function ycRuntimeWriteJson(string $path,array $value): void {
    $json=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);if($json===false)throw new RuntimeException('Runtime state could not be encoded.');
    $dir=dirname($path);if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new RuntimeException('Runtime state directory could not be created.');
    $tmp=$path.'.tmp.'.getmypid().'.'.bin2hex(random_bytes(4));if(@file_put_contents($tmp,$json,LOCK_EX)===false)throw new RuntimeException('Runtime state could not be written.');@chmod($tmp,0600);
    if(!@rename($tmp,$path)){@unlink($tmp);throw new RuntimeException('Runtime state could not be committed.');}@chmod($path,0600);
}
// Identity of the committed FAA dataset, independent of heartbeat and wall-clock time.
function ycNotamDataRevision(array $state): string {
    return hash('sha256',json_encode([$state['last_full_load']??null,$state['last_successful_sync']??null,$state['last_request_id']??null,$state['updated_at']??null],JSON_THROW_ON_ERROR));
}
function ycNotamPreparedIndexPath(): string {return ycRuntimeStatePath('notam_reference_index_v2.json');}
const YC_NOTAM_MAP_ALGORITHM = 'map-v1';
function ycNotamMapLedgerPath(): string {return ycRuntimeStatePath('notam_map_ledger_v1.json');}
// Remove only the retired v1 reference cache. Never remove live sync/limit state or logs.
function ycRemoveRetiredNotamCache(): void {
    foreach(array_unique([ycRuntimeStateRoot(),ycRuntimeLegacyRoot()]) as $root){
        $dir=$root.DIRECTORY_SEPARATOR.'state';
        $path=$dir.DIRECTORY_SEPARATOR.'notam_list_reference_v1.json';
        if(is_dir($root)&&!is_link($root)&&is_dir($dir)&&!is_link($dir)&&is_file($path)&&!is_link($path))@unlink($path);
    }
}
function ycNmsStatePath(string $environment): string {$safe=preg_replace('/[^A-Za-z0-9_.-]+/','_',$environment);return ycRuntimeStatePath('cron_state_'.$safe.'.json');}
function ycLegacyNmsIssues(array $state): array {
    $at=trim((string)($state['updatedAt']??''));$ts=$at!==''?strtotime($at):false;if($ts===false||$ts<time()-3*86400)return[];$at=gmdate('Y-m-d\TH:i:s\Z',$ts);$items=[];
    $append=static function(string$type,string$severity,string$summary,array$details=[])use(&$items,$at,$state):void{$basis=[$type,$summary,$details];$items[]=['type'=>$type,'severity'=>$severity,'summary'=>$summary,'details'=>$details,'firstAt'=>$at,'lastAt'=>$at,'occurrences'=>1,'lastRunId'=>$state['runId']??null,'fingerprint'=>hash('sha256',json_encode($basis,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)?:serialize($basis))];};
    $error=trim((string)($state['error']??''));if(($state['ok']??null)===false&&$error!==''&&empty($state['rateLimitedLocally']))$append('error','error',$error,['mode'=>$state['mode']??null]);
    $skipped=(int)($state['skipped']??0);if($skipped>0)$append('skipped','warning',$skipped.' NOTAM(s) skipped in the cron run.',['count'=>$skipped,'mode'=>$state['mode']??null]);
    $geometry=(int)($state['geometryWarnings']??0);if($geometry>0)$append('geometry','warning',$geometry.' geometry warning(s) in the cron run.',['count'=>$geometry]);
    $diag=trim((string)($state['geometryDiagnostics']['error']??''));if($diag!=='')$append('geometry-diagnostics','warning',$diag);
    return$items;
}
function ycReadNmsState(string $environment): ?array {
    $path=ycNmsStatePath($environment);$state=ycRuntimeReadJson($path,2097152);
    if(is_array($state)){
        if(!isset($state['recentIssues'])||!is_array($state['recentIssues'])){$state['recentIssues']=ycLegacyNmsIssues($state);try{ycRuntimeWriteJson($path,$state);}catch(Throwable){}}
        return$state;
    }
    $safe=preg_replace('/[^A-Za-z0-9_.-]+/','_',$environment);$legacy=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'yulcaribe_nms'.DIRECTORY_SEPARATOR.'cron_state_'.$safe.'.json';
    $state=ycRuntimeReadJson($legacy,2097152);
    if(is_array($state)){$state['recentIssues']=is_array($state['recentIssues']??null)?$state['recentIssues']:ycLegacyNmsIssues($state);try{ycRuntimeWriteJson($path,$state);}catch(Throwable){}return$state;}
    return null;
}
function ycRuntimeLogPattern(string $kind): string {
    return match($kind){
        'nms'=>'/^nms-(\d{4}-\d{2}-\d{2})\.log$/D',
        'health'=>'/^health-(\d{4}-\d{2}-\d{2})\.log$/D',
        'raw-nms'=>'/^raw-nms-(\d{4}-\d{2}-\d{2})\.jsonl(?:\.gz)?$/D',
        'php'=>'/^php-[a-z0-9-]+-(\d{4}-\d{2}-\d{2})\.log$/D',
        default=>throw new InvalidArgumentException('Unknown log kind.')
    };
}
function ycRuntimeLogLocations(): array {
    $root=ycRuntimeRoot();$old=ycRuntimeLegacyRoot();$locations=[];
    foreach(['nms','health','raw-nms','php']as$kind){
        $locations[$kind]=[$root.DIRECTORY_SEPARATOR.$kind,$kind];
        $locations['history-'.$kind]=[$root.DIRECTORY_SEPARATOR.'history'.DIRECTORY_SEPARATOR.$kind,$kind];
        if($kind!=='php')$locations['legacy-'.$kind]=[$old.DIRECTORY_SEPARATOR.$kind,$kind];
    }
    return $locations;
}
function ycRuntimeLogEntries(): Generator {
    foreach(ycRuntimeLogLocations()as$type=>[$dir,$kind]){
        if(!is_dir($dir)||is_link($dir)||is_link(dirname($dir)))continue;
        try{
            foreach(new DirectoryIterator($dir)as$file){
                if($file->isDot()||$file->isLink()||!$file->isFile()||!preg_match(ycRuntimeLogPattern($kind),$file->getFilename(),$m))continue;
                yield ['type'=>$type,'kind'=>$kind,'date'=>$m[1],'file'=>$file->getFilename(),'bytes'=>$file->getSize(),'modifiedAt'=>gmdate('c',$file->getMTime()),'mtime'=>$file->getMTime(),'path'=>$file->getPathname()];
            }
        }catch(Throwable){}
    }
}
function ycRuntimeCleanup(int $days=YC_RUNTIME_RETENTION_DAYS): void {
    $cutoff=time()-max(1,min(30,$days))*86400;
    foreach(ycRuntimeLogEntries()as$entry)if($entry['mtime']<$cutoff)@unlink($entry['path']);
}
function ycRuntimeLog(string $kind,string $level,string $message,array $context=[]): void {
    if(!in_array($kind,['nms','health'],true))throw new InvalidArgumentException('Invalid log kind.');static$cleaned=false;if(!$cleaned){ycRuntimeCleanup();$cleaned=true;}
    $level=strtoupper(trim($level));if(!in_array($level,['DEBUG','INFO','WARNING','ERROR','RECOVERED'],true))$level='INFO';$message=trim($message);if(strlen($message)>2000)$message=substr($message,0,2000).'…';$suffix='';
    if($context){$encoded=json_encode($context,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);if(is_string($encoded))$suffix=' '.(strlen($encoded)<=YC_RUNTIME_MAX_LOG_CONTEXT_BYTES?$encoded:(json_encode(['contextTruncated'=>true,'bytes'=>strlen($encoded)],JSON_UNESCAPED_SLASHES)?:''));}
    $path=ycRuntimeDir($kind).DIRECTORY_SEPARATOR.$kind.'-'.gmdate('Y-m-d').'.log';@file_put_contents($path,'['.gmdate('Y-m-d\TH:i:s\Z').'] '.$level.' '.$message.$suffix.PHP_EOL,FILE_APPEND|LOCK_EX);@chmod($path,0600);
}
function ycArchiveRawNmsJson(string $json): bool {
    $json=trim($json);if($json==='')return false;static$gz=null,$gzDate=null,$plain=null,$plainDate=null;$date=gmdate('Y-m-d');
    if(function_exists('gzopen')){if($gz===null||$gzDate!==$date){if(is_resource($gz))@gzclose($gz);$path=ycRuntimeDir('raw-nms').DIRECTORY_SEPARATOR.'raw-nms-'.$date.'.jsonl.gz';$gz=@gzopen($path,'ab6');$gzDate=$date;if($gz!==false)@chmod($path,0600);}if($gz!==false&&$gz!==null)return@gzwrite($gz,$json."\n")!==false;}
    if($plain===null||$plainDate!==$date){if(is_resource($plain))@fclose($plain);$path=ycRuntimeDir('raw-nms').DIRECTORY_SEPARATOR.'raw-nms-'.$date.'.jsonl';$plain=@fopen($path,'ab');$plainDate=$date;if(is_resource($plain))@chmod($path,0600);}if(!is_resource($plain))return false;$written=@fwrite($plain,$json."\n");@fflush($plain);return$written!==false;
}
function ycArchiveRawNmsValue(mixed $value): bool {$json=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);return is_string($json)&&ycArchiveRawNmsJson($json);}
function ycRuntimeLogFiles(): array {
    $result=[];
    foreach(ycRuntimeLogEntries()as$entry){unset($entry['path'],$entry['mtime'],$entry['kind']);$result[]=$entry;}
    usort($result,static fn(array $a,array $b):int=>strcmp($b['date'],$a['date'])?:strcmp($a['type'],$b['type'])?:strcmp($a['file'],$b['file']));
    return $result;
}
function ycRuntimeResolveDownload(string $type,string $file): ?string {
    $locations=ycRuntimeLogLocations();
    if(!isset($locations[$type])||basename($file)!==$file)return null;
    [$dir,$kind]=$locations[$type];
    if(!preg_match(ycRuntimeLogPattern($kind),$file)||!is_dir($dir)||is_link($dir)||is_link(dirname($dir)))return null;
    $path=$dir.DIRECTORY_SEPARATOR.$file;
    if(!is_file($path)||is_link($path))return null;
    $realDir=realpath($dir);$realFile=realpath($path);
    return $realDir!==false&&$realFile!==false&&str_starts_with($realFile,$realDir.DIRECTORY_SEPARATOR)?$realFile:null;
}
function ycRuntimeSafeDiagnostic(string $message): string {
    $message=preg_replace('~https?://[^\s<>"\x27]+~i','[redacted URL]',$message)??$message;
    $message=preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i','Bearer [redacted]',$message)??$message;
    $message=preg_replace('/\b(password|client_secret|access_token|authorization|token)\s*[:=]\s*["\x27]?[^\s,"\x27;]+/i','$1=[redacted]',$message)??$message;
    return substr(trim(preg_replace('/[\x00-\x1f\x7f]+/',' ',$message)??$message),0,1200);
}
function ycRuntimeObserve(string $service): void {
    static $active=false;
    if($active||!in_array($service,['notam','metartaf','navdata','wafs','adsb','health','cron'],true))return;
    $active=true;$started=microtime(true);$path=null;$configured=false;
    $known=match($service){
        'notam'=>['list','detail','filters','map','health'],
        'health'=>['snapshot','session','login','logout','notams','log-files','log-read','log-download','settings-save','secret-reveal','nms-delta'],
        'navdata'=>['health','airports','points','routes','airspaces','search'],
        'wafs'=>['status','health','tile','image'],
        'adsb'=>['status','area','icao'],
        default=>[]
    };
    $raw=$_GET['action']??($service==='notam'?'list':'request');
    $action=is_string($raw)&&in_array(strtolower($raw),$known,true)?strtolower($raw):'request';
    try{
        $path=ycRuntimeDir('php').DIRECTORY_SEPARATOR.'php-'.$service.'-'.gmdate('Y-m-d').'.log';
        if(is_link($path))throw new RuntimeException('Unsafe PHP log file.');
        @ini_set('display_errors','0');@ini_set('log_errors','1');@ini_set('zend.exception_ignore_args','1');
        @ini_set('error_log',$path);
        $configured=ini_get('error_log')===$path&&filter_var(ini_get('log_errors'),FILTER_VALIDATE_BOOLEAN);
        if(is_file($path))@chmod($path,0600);
    }catch(Throwable){}
    // Free a small reserve before best-effort fatal-error reporting.
    $reserve=str_repeat(' ',262144);
    register_shutdown_function(static function()use($service,$action,$path,$configured,$started,&$reserve):void{
        $reserve=null;$last=error_get_last();
        $fatal=is_array($last)&&in_array($last['type']??0,[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR,E_RECOVERABLE_ERROR],true);
        $message=$fatal?ycRuntimeSafeDiagnostic(($last['message']??'PHP fatal error').' in '.($last['file']??'unknown').' on line '.($last['line']??0)):null;
        try{
            if($fatal&&!$configured&&is_string($path)&&!is_link($path))@error_log('['.gmdate('c').'] PHP Fatal error: '.$message.PHP_EOL,3,$path);
            if(is_string($path)&&is_file($path)&&!is_link($path))@chmod($path,0600);
            if(PHP_SAPI==='cli')return;
            $http=http_response_code();$status=$fatal?500:(is_int($http)&&$http>=100?$http:200);
            // Client validation/auth/rate-limit responses are not service failures.
            if($status<200||($status>=400&&$status<500))return;
            $statePath=ycRuntimeStatePath('api_status_'.$service.'_'.$action.'.json');
            $old=ycRuntimeReadJson($statePath,16384)??[];$now=time();$at=gmdate('c',$now);
            $oldAt=strtotime((string)($old['observedAt']??''))?:0;
            if(($old['httpStatus']??null)===$status&&$now-$oldAt<60&&(!$fatal||($old['lastError']??null)===$message))return;
            ycRuntimeWriteJson($statePath,['service'=>$service,'action'=>$action,'httpStatus'=>$status,'observedAt'=>$at,
                'durationMs'=>round((microtime(true)-$started)*1000,1),'phpLogConfigured'=>$configured,
                'lastSuccessAt'=>$status<400?$at:($old['lastSuccessAt']??null),
                'lastErrorAt'=>$status>=500?$at:($old['lastErrorAt']??null),
                'lastError'=>$status>=500?($message??'HTTP '.$status.' response'):($old['lastError']??null)]);
        }catch(Throwable){}
    });
}
function ycRuntimeRecentDiagnostics(): array {
    try{
        $cutoff=time()-YC_RUNTIME_RETENTION_DAYS*86400;$items=[];$statuses=[];
        foreach(ycRuntimeLogEntries()as$entry){
            if(!in_array($entry['kind'],['php','health'],true)||$entry['mtime']<$cutoff)continue;
            $size=$entry['bytes'];$offset=max(0,$size-32768);$raw=@file_get_contents($entry['path'],false,null,$offset,32768);
            if(!is_string($raw))continue;
            if($offset>0){$first=strpos($raw,"\n");$raw=$first===false?'':substr($raw,$first+1);}
            $service=$entry['kind']==='php'?preg_replace('/^php-(.+)-\d{4}-\d{2}-\d{2}\.log$/D','$1',$entry['file']):'health';
            foreach(explode("\n",$raw)as$line){
                if(!preg_match('/^\[([^\]]{1,80})\]\s*(.+)$/D',trim($line),$m))continue;
                $ts=strtotime($m[1]);if($ts===false||$ts<$cutoff)continue;
                if($entry['kind']==='health'&&!preg_match('/^(?:ERROR|WARNING)\b/',$m[2]))continue;
                $summary=ycRuntimeSafeDiagnostic($m[2]);if($summary==='')continue;
                $severity=preg_match('/\b(?:warning|notice|deprecated)\b/i',$summary)?'warning':'error';
                $key=hash('sha256',$service."\n".$summary);$at=gmdate('c',$ts);
                if(!isset($items[$key]))$items[$key]=['service'=>$service,'type'=>$entry['kind'],'severity'=>$severity,'summary'=>$summary,'firstAt'=>$at,'lastAt'=>$at,'occurrences'=>0,'details'=>['file'=>$entry['file']]];
                $items[$key]['occurrences']++;
                if(strcmp($at,$items[$key]['lastAt'])>0)$items[$key]['lastAt']=$at;
                if(strcmp($at,$items[$key]['firstAt'])<0)$items[$key]['firstAt']=$at;
            }
        }
        $dir=ycRuntimeDir('state');
        foreach(new DirectoryIterator($dir)as$file){
            if($file->isDot()||$file->isLink()||!$file->isFile()||!preg_match('/^api_status_[a-z0-9-]+_[a-z0-9-]+\.json$/D',$file->getFilename()))continue;
            $value=ycRuntimeReadJson($file->getPathname(),16384);if(is_array($value))$statuses[]=$value;
        }
        usort($items,static fn(array$a,array$b):int=>strcmp($b['lastAt'],$a['lastAt']));
        usort($statuses,static fn(array$a,array$b):int=>strcmp(($a['service']??'').'/'.($a['action']??''),($b['service']??'').'/'.($b['action']??'')));
        return ['storage'=>'health/runtime','migrationComplete'=>ycRuntimeMigrationComplete(),'issues'=>array_slice($items,0,100),'apiStatuses'=>array_slice($statuses,0,80),'sampledLogBytesPerFile'=>32768];
    }catch(Throwable){return ['storage'=>'health/runtime','migrationComplete'=>false,'issues'=>[],'apiStatuses'=>[],'error'=>'Runtime diagnostics could not be read.'];}
}
