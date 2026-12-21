<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__.'/notam.php';
require_once __DIR__.'/runtime_storage.php';
ycRuntimeObserve('cron');

const NMS_USER_AGENT = 'YulCaribe-NMS/1.0 (+https://yulcaribe.com)';

function nmsPrivateConfig(): array {
    $fileConfig = [];
    $configPath = dirname(__DIR__, 2) . '/data.php';
    if (is_file($configPath)) {
        $root = require $configPath;
        if (is_array($root) && isset($root['nms']) && is_array($root['nms'])) $fileConfig = $root['nms'];
    }
    $env = strtolower(trim((string)(getenv('NMS_ENV') ?: ($fileConfig['env'] ?? 'staging'))));
    $env = in_array($env, ['prod', 'production'], true) ? 'production' : 'staging';
    $hosts = ['staging' => 'https://api-staging.cgifederal-aim.com', 'production' => 'https://api-nms.aim.faa.gov'];
    $host = $hosts[$env];
    return [
        'env' => $env,
        'host' => $host,
        'api_base' => $host . '/nmsapi/v1',
        'auth_url' => $host . '/v1/auth/token',
        'client_id' => trim((string)(getenv('NMS_CLIENT_ID') ?: ($fileConfig['client_id'] ?? ''))),
        'client_secret' => trim((string)(getenv('NMS_CLIENT_SECRET') ?: ($fileConfig['client_secret'] ?? ''))),
        'timeout' => 120,
    ];
}

function nmsCacheDir(): string {
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'yulcaribe_nms';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

function nmsTokenCachePath(array $cfg): string {
    return nmsCacheDir() . DIRECTORY_SEPARATOR . 'token_' . sha1($cfg['env'] . '|' . $cfg['client_id']) . '.json';
}

function nmsReadCachedToken(array $cfg): ?array {
    if ($cfg['client_id'] === '') return null;
    $path = nmsTokenCachePath($cfg);
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path);
    $data = $raw === false ? null : json_decode($raw, true);
    if (!is_array($data)) return null;
    $token = (string)($data['accessToken'] ?? '');
    $expiresAt = (int)($data['expiresAt'] ?? 0);
    if ($token === '' || $expiresAt <= time() + 60) return null;
    return ['access_token' => $token, 'expires_at' => $expiresAt, 'cache' => true];
}

function nmsWriteCachedToken(array $cfg, string $token, int $expiresIn): void {
    if ($token === '') return;
    $path = nmsTokenCachePath($cfg);
    @file_put_contents($path, json_encode([
        'accessToken' => $token,
        'expiresAt' => time() + max(1, $expiresIn),
        'savedAt' => time(),
    ], JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($path, 0600);
}

function nmsAccessToken(bool $forceRefresh = false): array {
    $cfg = nmsPrivateConfig();
    if ($cfg['client_id'] === '' || $cfg['client_secret'] === '') return ['ok' => false, 'status' => 503, 'error' => 'FAA NMS credentials are not configured.'];
    if (!$forceRefresh) {
        $cached = nmsReadCachedToken($cfg);
        if ($cached !== null) return ['ok' => true] + $cached;
    }
    if (!function_exists('curl_init')) return ['ok' => false, 'status' => 500, 'error' => 'PHP cURL extension is not enabled.'];
    $ch = curl_init($cfg['auth_url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 2,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => $cfg['timeout'],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['grant_type' => 'client_credentials'], '', '&', PHP_QUERY_RFC3986),
        CURLOPT_USERPWD => $cfg['client_id'] . ':' . $cfg['client_secret'],
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_USERAGENT => NMS_USER_AGENT,
        CURLOPT_ENCODING => '',
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errno !== 0 || $body === false || $status < 200 || $status >= 300) return ['ok' => false, 'status' => $status ?: 502, 'error' => $error !== '' ? $error : ('NMS auth HTTP ' . $status)];
    $data = json_decode((string)$body, true);
    if (!is_array($data)) return ['ok' => false, 'status' => 502, 'error' => 'NMS authentication response is not valid JSON.'];
    $token = trim((string)($data['access_token'] ?? ''));
    $expiresIn = (int)($data['expires_in'] ?? 0);
    if ($token === '') return ['ok' => false, 'status' => 502, 'error' => 'NMS authentication response did not contain an access_token.'];
    nmsWriteCachedToken($cfg, $token, $expiresIn > 0 ? $expiresIn : 1799);
    return ['ok' => true, 'access_token' => $token, 'expires_at' => time() + ($expiresIn > 0 ? $expiresIn : 1799), 'cache' => false];
}

// Persist attempt time before contacting the data endpoint, including failed pulls.
final class NmsPullWait extends RuntimeException {
    public function __construct(public int $retryAt,public string $kind){parent::__construct(($kind==='bulk'?'FAA bulk pull':'FAA data pull').' is not due until '.gmdate('Y-m-d\TH:i:s\Z',$retryAt).'.');}
}
function nmsSafeError(string $message):string{
    $message=preg_replace('~https?://[^\s<>"\']+|/(?:nmsapi/)?v1/content/[^\s<>"\']+~i','[redacted URL]',$message)??$message;
    $message=preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i','Bearer [redacted]',$message)??$message;
    return substr(trim(preg_replace('/[\x00-\x1f\x7f]+/',' ',$message)??$message),0,1200);
}
function nmsPullGuardPath(string $environment):string{return ycRuntimeStatePath('nms_pull_limits_'.$environment.'.json');}
function nmsInitPullGuard(PDO $pdo,string $environment,array $sync):void{
    $path=nmsPullGuardPath($environment);
    if(is_file($path)){if(!is_array(ycRuntimeReadJson($path)))throw new RuntimeException('FAA request limit state is unreadable; no data request was sent.');return;}
    $old=ycReadNmsState($environment)??[];$mode=(string)($old['mode']??'');
    $oldAt=isset($old['updatedAt'])?strtotime((string)$old['updatedAt']):false;
    $bulk=isset($sync['last_full_load'])?strtotime((string)$sync['last_full_load'].' UTC'):false;
    $last=isset($sync['last_successful_sync'])?strtotime((string)$sync['last_successful_sync'].' UTC'):false;
    if(in_array($mode,['initial-download','initial-load','recovery-full-load'],true)&&$oldAt!==false)$bulk=max((int)$bulk,$oldAt);
    if(preg_match('/full load|initial load/i',(string)($sync['last_error']??''))){
        $errorAt=isset($sync['updated_at'])?strtotime((string)$sync['updated_at'].' UTC'):false;
        if($errorAt!==false)$bulk=max((int)$bulk,$errorAt);
    }
    $data=max((int)$last,(int)$oldAt,(int)$bulk);
    ycRuntimeWriteJson($path,['lastBulkAt'=>max(0,(int)$bulk),'lastDataAt'=>max(0,$data)]);
}
function nmsPullLimits(string $environment):array{
    $state=ycRuntimeReadJson(nmsPullGuardPath($environment));
    if(!is_array($state)||!is_int($state['lastBulkAt']??null)||!is_int($state['lastDataAt']??null))throw new RuntimeException('FAA request limit state is invalid; no request was sent.');
    return $state;
}
function nmsReservePull(string $environment,bool $bulk=false):void{
    $state=nmsPullLimits($environment);$now=time();
    $nextData=$state['lastDataAt']+180;$nextBulk=$state['lastBulkAt']+86400;
    if($bulk&&$nextBulk>$now)throw new NmsPullWait($nextBulk,'bulk');
    if($nextData>$now)throw new NmsPullWait($nextData,'data');
    $auth=nmsAccessToken(false);
    if(!($auth['ok']??false))throw new RuntimeException('FAA authentication failed: '.nmsSafeError((string)($auth['error']??'No access token.')));
    $now=time();$state['lastDataAt']=$now;if($bulk)$state['lastBulkAt']=$now;
    ycRuntimeWriteJson(nmsPullGuardPath($environment),$state);
}
function nmsWaitResult(NmsPullWait $e,string $environment,array $extra=[]):array{
    return $extra+['ok'=>false,'rateLimitedLocally'=>true,'environment'=>$environment,'retryAt'=>gmdate('Y-m-d\TH:i:s\Z',$e->retryAt),'retryAfterSeconds'=>max(1,$e->retryAt-time()),'waitKind'=>$e->kind,'error'=>$e->getMessage()];
}
function nmsResponseSuccess(mixed $api):bool{
    return is_array($api)&&is_string($api['status']??null)&&strcasecmp($api['status'],'Success')===0&&empty($api['errors'])&&empty($api['error'])&&is_array($api['data']??null);
}
function nmsResponseError(mixed $api,string $fallback,?string $requestId=null):string{
    $messages=[];
    if(is_array($api))foreach(array_slice(is_array($api['errors']??null)?$api['errors']:[],0,5) as $entry){
        if(is_array($entry)&&is_scalar($entry['message']??null))$messages[]=nmsSafeError((string)$entry['message']);
    }
    return $fallback.($messages?': '.implode('; ',$messages):'').($requestId?' [request '.$requestId.']':'');
}

function nmsGet(string $path, array $query = [], ?string $responseFormat = 'GEOJSON', bool $retryAuth = true): array {
    $cfg = nmsPrivateConfig();
    $auth = nmsAccessToken(false);
    if (!($auth['ok'] ?? false)) return $auth;
    $path = '/' . ltrim($path, '/');
    $url = $cfg['api_base'] . $path;
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $headers = ['Authorization: Bearer ' . $auth['access_token'], 'Accept: application/json, application/geo+json, application/octet-stream;q=0.8, */*;q=0.5'];
    if ($responseFormat !== null) {
        $format = strtoupper(trim($responseFormat));
        if (!in_array($format, ['AIXM', 'GEOJSON'], true)) return ['ok' => false, 'status' => 400, 'error' => 'Invalid nmsResponseFormat.'];
        $headers[] = 'nmsResponseFormat: ' . $format;
    }
    $requestId=null;$ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function($ch,string $line) use (&$requestId):int {if(stripos($line,'x-request-id:')===0){$id=trim(substr($line,13));if(preg_match('/^[A-Za-z0-9_.-]{1,150}$/D',$id))$requestId=$id;}return strlen($line);},
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => $cfg['timeout'],
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => NMS_USER_AGENT,
        CURLOPT_ENCODING => '',
        CURLOPT_HEADER => false,
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($status === 401 && $retryAuth) {
        $fresh = nmsAccessToken(true);
        if (!($fresh['ok'] ?? false)) return $fresh;
        return nmsGet($path, $query, $responseFormat, false);
    }
    if($status===401&&!$retryAuth)@unlink(nmsTokenCachePath($cfg));
    if ($errno !== 0 || $body === false || $status < 200 || $status >= 300) {
        $decoded=is_string($body)?json_decode($body,true):null;
        $message='FAA NMS HTTP '.($status?:502);
        if(is_array($decoded)&&is_string($decoded['message']??null))$message.=': '.nmsSafeError($decoded['message']);
        elseif($errno!==0)$message.=' (cURL error '.$errno.')';
        if($requestId)$message.=' [request '.$requestId.']';
        return ['ok'=>false,'status'=>$status?:502,'requestId'=>$requestId,'error'=>$message];
    }
    $decoded = json_decode((string)$body, true);
    $isJson = is_array($decoded) || trim((string)$body) === 'null';
    return ['ok' => true, 'status' => $status, 'contentType' => $contentType, 'requestId'=>$requestId, 'data' => $isJson ? $decoded : null, 'body' => $isJson ? null : (string)$body];
}

function nmsDownloadToFile(string $path, string $destination, bool $retryAuth = true): array {
    $cfg = nmsPrivateConfig();
    $auth = nmsAccessToken(false);
    if (!($auth['ok'] ?? false)) return $auth;
    $path = '/' . ltrim($path, '/');
    $url = $cfg['api_base'] . $path;
    $fh = @fopen($destination, 'wb');
    if (!$fh) return ['ok' => false, 'status' => 500, 'error' => 'Temporary NMS download file could not be opened.'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fh,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 600,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $auth['access_token'], 'Accept: application/octet-stream, */*;q=0.5'],
        CURLOPT_USERAGENT => NMS_USER_AGENT,
        CURLOPT_ENCODING => '',
        CURLOPT_HEADER => false,
    ]);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    fclose($fh);
    if ($status === 401 && $retryAuth) {
        @unlink($destination);
        $fresh = nmsAccessToken(true);
        if (!($fresh['ok'] ?? false)) return $fresh;
        return nmsDownloadToFile($path, $destination, false);
    }
    if ($errno !== 0 || $ok === false || $status < 200 || $status >= 300) {
        @unlink($destination);
        return ['ok' => false, 'status' => $status ?: 502, 'error' => $error !== '' ? $error : ('NMS content HTTP ' . $status)];
    }
    $bytes = is_file($destination) ? (int)filesize($destination) : 0;
    if ($bytes <= 0) {
        @unlink($destination);
        return ['ok' => false, 'status' => 502, 'error' => 'NMS content download was empty.'];
    }
    return ['ok' => true, 'status' => $status, 'contentType' => $contentType, 'bytes' => $bytes, 'path' => $destination];
}

function nmsDb(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    if (!extension_loaded('pdo_mysql')) throw new RuntimeException('PDO MySQL is not enabled.');
    $configPath = dirname(__DIR__, 2) . '/data.php';
    if (!is_file($configPath)) throw new RuntimeException('Database configuration was not found.');
    $cfg = require $configPath;
    if (!is_array($cfg)) throw new RuntimeException('Database configuration is invalid.');
    foreach (['host', 'port', 'database', 'user', 'password'] as $key) if (!array_key_exists($key, $cfg)) throw new RuntimeException('Database configuration is incomplete.');
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'], (int)$cfg['port'], $cfg['database']), $cfg['user'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function nmsStoreText(mixed $value): ?string {
    if ($value === null) return null;
    if (is_bool($value)) return $value ? 'true' : 'false';
    if (is_scalar($value)) { $text = trim((string)$value); return $text === '' ? null : $text; }
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json === false ? null : $json;
}
function nmsStoreShortText(mixed $value, int $maxLength): ?string { $text = nmsStoreText($value); if ($text === null) return null; return function_exists('mb_substr') ? mb_substr($text, 0, $maxLength) : substr($text, 0, $maxLength); }
function nmsValidatedDate(string $raw): ?string {
    try {
        $date=new DateTimeImmutable($raw,new DateTimeZone('UTC'));
        $errors=DateTimeImmutable::getLastErrors();
        if($errors!==false && ($errors['warning_count'] || $errors['error_count'])) return null;
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch(Throwable) { return null; }
}
function nmsStoreDate(mixed $value): ?string { $raw = nmsStoreText($value); if ($raw === null || strtoupper($raw) === 'PERM') return null; try { return nmsValidatedDate($raw); } catch (Throwable) { return null; } }
function nmsStoreInt(mixed $value): ?int { if ($value === null || $value === '') return null; if (is_numeric($value)) return (int)$value; $text = nmsStoreText($value); return $text !== null && preg_match('/-?\d+/', $text, $m) ? (int)$m[0] : null; }
function nmsStoreFloat(mixed $value): ?float { return ($value !== null && $value !== '' && is_numeric($value)) ? (float)$value : null; }
function nmsCanonicalClassification(mixed $value): ?string { $text = strtoupper(trim((string)($value ?? ''))); if ($text === '') return null; return match ($text) { 'DOM' => 'DOMESTIC', 'INTL' => 'INTERNATIONAL', 'MIL' => 'MILITARY', 'LMIL', 'LOCAL_MIL' => 'LOCAL_MILITARY', default => $text }; }
function nmsRecordStatus(?string $type, ?string $effectiveStart, ?string $effectiveEndRaw, ?string $effectiveEnd): string {
    if(strtoupper((string)$type)==='C')return'cancelled';
    $now=time();$start=$effectiveStart!==null?strtotime($effectiveStart.' UTC'):false;
    $endRaw=strtoupper(trim((string)$effectiveEndRaw));$end=$effectiveEnd!==null?strtotime($effectiveEnd.' UTC'):false;
    if($start!==false&&$start>$now)return'inactive';
    if($end!==false&&$end<$now)return'inactive';
    if($start!==false||$endRaw==='PERM'||$end!==false)return'active';
    return'unknown';
}

function nmsNormalizeFeature(array $feature, string $environment): ?array {
    $notam = $feature['properties']['coreNOTAMData']['notam'] ?? null;
    if (!is_array($notam)) return null;
    if (!is_string($notam['id'] ?? null)) return null;
    $nmsId = trim($notam['id']);
    if ($nmsId === '') return null;
    $effectiveStartRaw = nmsStoreText($notam['effectiveStart'] ?? null);
    $effectiveEndRaw = nmsStoreText($notam['effectiveEnd'] ?? null);
    $effectiveStart = nmsEffectiveDate($effectiveStartRaw,'effectiveStart',$nmsId);
    $effectiveEnd = nmsEffectiveDate($effectiveEndRaw,'effectiveEnd',$nmsId);
    $type = nmsStoreShortText($notam['type'] ?? null, 10);
    $geometryJson = isset($feature['geometry']) ? json_encode($feature['geometry'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $rawJson = json_encode($feature, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($rawJson === false || $geometryJson === false) throw new RuntimeException('Invalid NMS JSON record.');
    return [
        'nms_id'=>$nmsId,'series'=>nmsStoreShortText($notam['series']??null,10),'number'=>nmsStoreShortText($notam['number']??null,30),'year'=>nmsStoreInt($notam['year']??null),'notam_type'=>$type,'classification'=>nmsCanonicalClassification($notam['classification']??null),'affected_fir'=>nmsStoreShortText($notam['affectedFir']??null,20),'location'=>nmsStoreShortText($notam['location']??null,20),'icao_location'=>nmsStoreShortText($notam['icaoLocation']??null,20),'account_id'=>nmsStoreShortText($notam['accountId']??null,50),'selection_code'=>nmsStoreShortText($notam['selectionCode']??null,30),'traffic'=>nmsStoreShortText($notam['traffic']??null,20),'purpose'=>nmsStoreShortText($notam['purpose']??null,20),'scope'=>nmsStoreShortText($notam['scope']??null,20),'minimum_fl'=>nmsStoreInt($notam['minimumFl']??null),'maximum_fl'=>nmsStoreInt($notam['maximumFl']??null),'effective_start'=>$effectiveStart,'effective_end'=>$effectiveEnd,'effective_end_raw'=>nmsStoreShortText($effectiveEndRaw,50),'estimated'=>nmsEstimatedEndRaw($effectiveEndRaw)?'true':nmsStoreShortText($notam['estimated']??null,20),'schedule'=>nmsStoreText($notam['schedule']??null),'lower_limit'=>nmsStoreText($notam['lowerLimit']??null),'upper_limit'=>nmsStoreText($notam['upperLimit']??null),'coordinates_raw'=>nmsStoreText($notam['coordinates']??null),'radius_nm'=>nmsStoreFloat($notam['radius']??null),'notam_text'=>nmsStoreText($notam['text']??null),'last_updated'=>nmsStoreDate($notam['lastUpdated']??null),'status'=>nmsRecordStatus($type,$effectiveStart,$effectiveEndRaw,$effectiveEnd),'geometry_json'=>$geometryJson===false?null:$geometryJson,'raw_json'=>$rawJson,'source'=>'FAA_NMS','environment'=>$environment,
    ];
}

function nmsGeoJsonParseFailure(Throwable $e): bool {
    return $e instanceof PDOException && in_array((int)($e->errorInfo[1]??0),[3037,3038,3039,3040,4048,4049],true);
}

function nmsDisplayIdent(array $r): string {
    $series=strtoupper(trim((string)($r['series'] ?? '')));
    $number=strtoupper(trim((string)($r['number'] ?? '')));
    $year=trim((string)($r['year'] ?? ''));
    if($number!=='' && $series!=='' && str_starts_with($number,$series))$ident=$number;else$ident=$series.$number;
    if($ident==='' )return(string)($r['nms_id'] ?? '');
    if($year!=='' && !preg_match('/\/\d{2}$/D',$ident))$ident.='/'.substr($year,-2);
    return $ident;
}

function nmsTrackedGeometryWarnings(string $environment, array $currentIssues=[]): array {
    $issues=[];
    $previous=ycReadNmsState($environment);
    if(is_array($previous)){
        $seed=(array)($previous['geometryDiagnostics']['trackedIssues']??$previous['geometryDiagnostics']['unresolved']??[]);
        foreach($seed as$item){
            if(!is_array($item))continue;
            $id=trim((string)($item['nmsId']??''));
            if($id==='')continue;
            if(!in_array($item['resolution']??'',['notam-stored-geometry-preserved-or-null','notam-stored-current-geometry-unavailable'],true))continue;
            $issues[$id]=$item;
        }
    }
    foreach($currentIssues as$item){
        if(!is_array($item))continue;
        $id=trim((string)($item['nmsId']??''));
        if($id==='')continue;
        if(!in_array($item['resolution']??'',['notam-stored-geometry-preserved-or-null','notam-stored-current-geometry-unavailable'],true))continue;
        $issues[$id]=$item;
    }
    return $issues;
}
function nmsTextFallbackKind(array $row): ?array {
    $explicit=explicitGeometry($row);
    if($explicit!==null&&normalizeGeometry($explicit['geometry'])!==null)return ['kind'=>$explicit['source']];
    if(preg_match('/\bSEE\s+FDC\s+([0-9]\/\d{4})\b/i',(string)($row['notam_text']??''),$m))return ['kind'=>'referenced-notam','reference'=>$m[1]];
    return null;
}

function nmsGeometryDiagnostics(PDO $pdo,string $environment,array $currentIssues=[]): array {
    $logged=nmsTrackedGeometryWarnings($environment,$currentIssues);
    $stats=['unresolvedCount'=>0,'unresolved'=>[],'resolvedByFallback'=>0,'resolvedFallbackItems'=>[],'resolvedByReference'=>0,'resolvedReferenceItems'=>[],'resolvedUpstream'=>0,'notApplicable'=>0,'removed'=>0,'lastWarningAt'=>null,'trackedIssues'=>[]];
    if(!$logged)return$stats;
    foreach($logged as$item){$t=(string)($item['time']??'');if($t!==''&&($stats['lastWarningAt']===null||strcmp($t,(string)$stats['lastWarningAt'])>0))$stats['lastWarningAt']=$t;}
    $ids=array_keys($logged);$rows=[];
    foreach(array_chunk($ids,200)as$chunk){$holders=implode(',',array_fill(0,count($chunk),'?'));$q=$pdo->prepare("SELECT nms_id,series,number,year,notam_type,location,icao_location,selection_code,notam_text,raw_json,geometry IS NOT NULL has_geometry FROM notams WHERE source='FAA_NMS' AND environment=? AND nms_id IN ($holders)");$q->execute([$environment,...$chunk]);while($r=$q->fetch())$rows[(string)$r['nms_id']]=$r;}
    $clearStale=$pdo->prepare("UPDATE notams SET geometry=NULL WHERE source='FAA_NMS' AND environment=:environment AND nms_id=:id");
    foreach($logged as$id=>$issue){
        $row=$rows[$id]??null;if(!is_array($row)){$stats['removed']++;continue;}
        if(strtoupper(trim((string)($row['notam_type']??'')))==='C'){$stats['notApplicable']++;continue;}
        if((int)($row['has_geometry']??0)===1){$raw=json_decode((string)($row['raw_json']??''),true);$current=$raw['geometry']??null;if(is_array($current)&&validGeoJson($current)){$stats['resolvedUpstream']++;continue;}$clearStale->execute(['environment'=>$environment,'id'=>$id]);}
        $entry=['time'=>$issue['time']??null,'nmsId'=>$id,'ident'=>nmsDisplayIdent($row),'location'=>($row['icao_location']??null)?:($row['location']??null),'geometryType'=>$issue['geometryType']??null,'error'=>$issue['error']??'Geometry unavailable.'];
        $fallback=nmsTextFallbackKind($row);
        if(is_array($fallback)){
            if(($fallback['kind']??'')==='referenced-notam'){
                $entry['reference']=$fallback['reference']??null;
                if(referencedFdcGeometry($pdo,$row,$environment,new DateTimeImmutable('now',new DateTimeZone('UTC')))!==null){$entry['fallback']='referenced-notam';$stats['resolvedByReference']++;$stats['resolvedReferenceItems'][]=$entry;$stats['trackedIssues'][]=$issue;continue;}
            }else{$entry['fallback']=$fallback['kind']??'text';$stats['resolvedByFallback']++;$stats['resolvedFallbackItems'][]=$entry;$stats['trackedIssues'][]=$issue;continue;}
        }
        $stats['unresolved'][]=$entry;$stats['trackedIssues'][]=$issue;
    }
    usort($stats['unresolved'],fn(array$a,array$b):int=>(string)($b['time']??'')<=>(string)($a['time']??''));
    $stats['unresolvedCount']=count($stats['unresolved']);
    return$stats;
}
function nmsGeometryIssue(array $r, string $geometryJson, Throwable $e, string $resolution): array {
    $decoded = json_decode($geometryJson, true);
    $type = is_array($decoded) && is_string($decoded['type'] ?? null) ? $decoded['type'] : null;
    $ident = nmsDisplayIdent($r);
    $summary = [
        'time'=>gmdate('Y-m-d\TH:i:s\Z'),
        'nmsId'=>(string)($r['nms_id'] ?? ''),
        'ident'=>$ident !== '' ? $ident : (string)($r['nms_id'] ?? ''),
        'fir'=>$r['affected_fir'] ?? null,
        'location'=>($r['icao_location'] ?? null) ?: ($r['location'] ?? null),
        'geometryType'=>$type,
        'resolution'=>$resolution,
        'error'=>$e->getMessage(),
    ];
    $encoded = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    nmsCronLog('WARNING geometry: ' . ($encoded === false ? $summary['error'] : $encoded));
    return $summary;
}

function nmsUpsertRecord(PDO $pdo, array $r): ?array {
    static $stmt = null;
    if (!$stmt instanceof PDOStatement) $stmt=$pdo->prepare('INSERT INTO notams (nms_id,series,number,year,notam_type,classification,affected_fir,location,icao_location,account_id,selection_code,traffic,purpose,scope,minimum_fl,maximum_fl,effective_start,effective_end,effective_end_raw,estimated,schedule,lower_limit,upper_limit,coordinates_raw,radius_nm,notam_text,last_updated,status,geometry,raw_json,source,environment) VALUES (:nms_id,:series,:number,:year,:notam_type,:classification,:affected_fir,:location,:icao_location,:account_id,:selection_code,:traffic,:purpose,:scope,:minimum_fl,:maximum_fl,:effective_start,:effective_end,:effective_end_raw,:estimated,:schedule,:lower_limit,:upper_limit,:coordinates_raw,:radius_nm,:notam_text,:last_updated,:status,NULL,:raw_json,:source,:environment) ON DUPLICATE KEY UPDATE geometry=NULL,series=VALUES(series),number=VALUES(number),year=VALUES(year),notam_type=VALUES(notam_type),classification=VALUES(classification),affected_fir=VALUES(affected_fir),location=VALUES(location),icao_location=VALUES(icao_location),account_id=VALUES(account_id),selection_code=VALUES(selection_code),traffic=VALUES(traffic),purpose=VALUES(purpose),scope=VALUES(scope),minimum_fl=VALUES(minimum_fl),maximum_fl=VALUES(maximum_fl),effective_start=VALUES(effective_start),effective_end=VALUES(effective_end),effective_end_raw=VALUES(effective_end_raw),estimated=VALUES(estimated),schedule=VALUES(schedule),lower_limit=VALUES(lower_limit),upper_limit=VALUES(upper_limit),coordinates_raw=VALUES(coordinates_raw),radius_nm=VALUES(radius_nm),notam_text=VALUES(notam_text),last_updated=VALUES(last_updated),status=VALUES(status),raw_json=VALUES(raw_json),source=VALUES(source),environment=VALUES(environment)');
    $geometryJson=$r['geometry_json']??null;
    unset($r['geometry_json']);
    $stmt->execute($r);
    if(!is_string($geometryJson)||$geometryJson==='') return null;

    $decodedGeometry=json_decode($geometryJson,true);
    if(strtoupper((string)($r['notam_type']??''))==='C')return null;
    if(!is_array($decodedGeometry)||!validGeoJson($decodedGeometry))return nmsGeometryIssue($r,$geometryJson,new UnexpectedValueException('Invalid current FAA geometry.'),'notam-stored-current-geometry-unavailable');
    $params=['geometry_json'=>$geometryJson,'nms_id'=>$r['nms_id'],'source'=>$r['source'],'environment'=>$r['environment']];
    try {
        $g=$pdo->prepare('UPDATE notams SET geometry=ST_GeomFromGeoJSON(:geometry_json) WHERE nms_id=:nms_id AND source=:source AND environment=:environment');
        $g->execute($params);
        return null;
    } catch(Throwable $first) {
        if(!nmsGeoJsonParseFailure($first)) throw $first;
        try {
            $g2=$pdo->prepare('UPDATE notams SET geometry=ST_GeomFromGeoJSON(:geometry_json,2) WHERE nms_id=:nms_id AND source=:source AND environment=:environment');
            $g2->execute($params);
            nmsCronLog('RECOVERED geometry 2D: '.nmsDisplayIdent($r).' '.(string)($r['nms_id']??''));
            return null;
        } catch(Throwable $second) {
            if(!nmsGeoJsonParseFailure($second)) throw $second;
            return nmsGeometryIssue($r,$geometryJson,$second,'notam-stored-current-geometry-unavailable');
        }
    }
}

function nmsCancellationTarget(PDO $pdo, array $record): ?array {
    if (strtoupper((string)($record['notam_type']??''))!=='C') return null;
    $resolved=resolveNotamReferences($pdo,[$record],(string)($record['environment']??''),new DateTimeImmutable('now',new DateTimeZone('UTC')));
    return $resolved['byEvent'][(string)($record['nms_id']??'')]??null;
}
function nmsApplyCancellationReferences(PDO $pdo,array $records,string $environment,DateTimeImmutable $at): array {
    $resolved=resolveNotamReferences($pdo,$records,$environment,$at);
    foreach (array_chunk(array_keys($resolved['cancellation']),100) as $ids) {
        $stmt=$pdo->prepare("UPDATE notams SET status='cancelled' WHERE source='FAA_NMS' AND environment=? AND nms_id IN (".implode(',',array_fill(0,count($ids),'?')).')');
        $stmt->execute([$environment,...$ids]);
    }
    return $resolved;
}
function nmsEnsureSyncState(PDO $pdo,string $environment):void{$s=$pdo->prepare("INSERT INTO notam_sync_state (source,environment) VALUES ('FAA_NMS',:environment) ON DUPLICATE KEY UPDATE source=source");$s->execute(['environment'=>$environment]);}
function nmsSyncState(PDO $pdo,string $environment):array{nmsEnsureSyncState($pdo,$environment);$s=$pdo->prepare("SELECT source,environment,last_successful_sync,last_full_load,last_request_id,last_error,created_at,updated_at FROM notam_sync_state WHERE source='FAA_NMS' AND environment=:environment");$s->execute(['environment'=>$environment]);return$s->fetch()?:[];}
function nmsStoreSyncError(PDO $pdo,string $environment,string $message):void{nmsEnsureSyncState($pdo,$environment);$s=$pdo->prepare("UPDATE notam_sync_state SET last_error=:error WHERE source='FAA_NMS' AND environment=:environment");$s->execute(['error'=>function_exists('mb_substr')?mb_substr($message,0,65535):substr($message,0,65535),'environment'=>$environment]);}

function nmsCleanupOldNotams(PDO $pdo,string $environment,int $retentionDays=3,bool $force=false):array {
    $retentionDays=max(1,min(30,$retentionDays));
    $cutoff=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('-'.$retentionDays.' days')->format('Y-m-d H:i:s');
    $marker=nmsCacheDir().DIRECTORY_SEPARATOR.'retention_'.preg_replace('/[^a-z0-9_-]+/i','_',$environment).'_'.$retentionDays.'d.json';
    if(!$force&&is_file($marker)){
        $age=time()-(int)@filemtime($marker);
        if($age>=0&&$age<21600)return['ok'=>true,'skipped'=>true,'retentionDays'=>$retentionDays,'cutoff'=>$cutoff,'nextSweepInSeconds'=>21600-$age];
    }
    $previous=is_file($marker)?json_decode((string)@file_get_contents($marker),true):null;
    $cancellationCursor=is_array($previous)?(string)($previous['cancellationCursor']??''):'';
    $deletedCancelledTargets=$deletedExpired=$deletedCancellationMessages=$unresolved=0;
    try {
        $pdo->beginTransaction();
        $cancel=$pdo->prepare("SELECT nms_id,series,number,year,raw_json,notam_type,notam_text,account_id,affected_fir,location,icao_location,effective_start,last_updated,environment FROM notams WHERE source='FAA_NMS' AND environment=:environment AND UPPER(COALESCE(notam_type,''))='C' AND COALESCE(effective_start,last_updated)<:cutoff AND nms_id>:cursor ORDER BY nms_id LIMIT 250");
        $cancel->execute(['environment'=>$environment,'cutoff'=>$cutoff,'cursor'=>$cancellationCursor]);
        $messages=$cancel->fetchAll();
        $cancellationCursor=count($messages)===250?(string)$messages[array_key_last($messages)]['nms_id']:'';
        $references=resolveNotamReferences($pdo,$messages,$environment,new DateTimeImmutable('now',new DateTimeZone('UTC')));
        $delete=$pdo->prepare("DELETE FROM notams WHERE source='FAA_NMS' AND environment=:environment AND nms_id=:id");
        foreach($messages as $record) {
            $target=$references['byEvent'][(string)$record['nms_id']]??null;
            if ($target===null) { $unresolved++; continue; }
            $delete->execute(['environment'=>$environment,'id'=>$target['id']]);
            $deletedCancelledTargets+=$delete->rowCount();
            $delete->execute(['environment'=>$environment,'id'=>$record['nms_id']]);
            $deletedCancellationMessages+=$delete->rowCount();
        }
        do {
            $stmt=$pdo->prepare("DELETE FROM notams WHERE source='FAA_NMS' AND environment=:environment AND effective_end IS NOT NULL AND effective_end<:cutoff AND UPPER(COALESCE(effective_end_raw,''))<>'PERM' AND UPPER(COALESCE(notam_type,''))<>'C' LIMIT 5000");
            $stmt->execute(['environment'=>$environment,'cutoff'=>$cutoff]);
            $n=$stmt->rowCount();$deletedExpired+=$n;
        } while($n===5000);
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();throw $e; }
    $result=['ok'=>true,'skipped'=>false,'retentionDays'=>$retentionDays,'cutoff'=>$cutoff,'deletedExpired'=>$deletedExpired,'deletedCancelledTargets'=>$deletedCancelledTargets,'deletedCancellationMessages'=>$deletedCancellationMessages,'unresolvedCancellationMessages'=>$unresolved,'referenceResolution'=>$references['diagnostics'],'cancellationCursor'=>$cancellationCursor,'deletedTotal'=>$deletedExpired+$deletedCancelledTargets+$deletedCancellationMessages];
    @file_put_contents($marker,json_encode($result+['completedAt'=>gmdate('Y-m-d\TH:i:s\Z')],JSON_UNESCAPED_SLASHES),LOCK_EX);
    return $result;
}

function nmsRunDeltaSync(int $bootstrapLookbackSeconds=600, ?string $recoverySince=null,bool $completeBaseline=false):array{
    $cfg=nmsPrivateConfig();$environment=$cfg['env'];$pdo=nmsDb();$state=nmsSyncState($pdo,$environment);$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$last=$state['last_successful_sync']??null;
    if($recoverySince!==null){$since=new DateTimeImmutable($recoverySince,new DateTimeZone('UTC'));$age=$now->getTimestamp()-$since->getTimestamp();if($age<0||$age>23*3600)throw new RuntimeException('Recovery snapshot is outside the safe delta window.');}
    elseif($last){$cursor=new DateTimeImmutable((string)$last,new DateTimeZone('UTC'));$age=$now->getTimestamp()-$cursor->getTimestamp();if($environment==='production'&&$age<180)return['ok'=>false,'rateLimitedLocally'=>true,'environment'=>$environment,'lastSuccessfulSync'=>$last,'retryAfterSeconds'=>max(1,180-$age),'error'=>'Production delta sync is limited locally to one pull every 3 minutes.'];if($age>23*3600){$msg='Delta cursor is older than the safe NMS 24-hour window; a full recovery load is required.';nmsStoreSyncError($pdo,$environment,$msg);return['ok'=>false,'needsFullLoad'=>true,'environment'=>$environment,'lastSuccessfulSync'=>$last,'error'=>$msg];}$since=$cursor->modify('-120 seconds');}else{$bootstrapLookbackSeconds=max(60,min(3600,$bootstrapLookbackSeconds));$since=$now->modify('-'.$bootstrapLookbackSeconds.' seconds');}
    $sinceIso=$since->format('Y-m-d\TH:i:s\Z');$syncThrough=$now->format('Y-m-d H:i:s');
    try{nmsReservePull($environment);}catch(NmsPullWait $e){return nmsWaitResult($e,$environment);}
    $result=nmsGet('/notams',['lastUpdatedDate'=>$sinceIso],'GEOJSON',false);$GLOBALS['nmsRequestId']=$result['requestId']??null;if(!($result['ok']??false)){$msg=(string)($result['error']??'FAA NMS delta request failed.');nmsStoreSyncError($pdo,$environment,$msg);return['ok'=>false,'environment'=>$environment,'since'=>$sinceIso,'upstreamStatus'=>$result['status']??null,'requestId'=>$result['requestId']??null,'error'=>$msg];}
    $api=$result['data']??null;
    if (!nmsResponseSuccess($api) || !empty($api['data']['hasMore']) || !empty($api['data']['nextPage']) || !empty($api['data']['nextPageToken']) || !empty($api['data']['truncated']) || !empty($api['data']['partial']) || !empty($api['hasMore']) || !empty($api['nextPage']) || !is_array($api['data']??null) || !array_key_exists('geojson',$api['data']) || !is_array($api['data']['geojson']) || !array_is_list($api['data']['geojson'])) {
        $msg=nmsResponseError($api,'Invalid FAA delta response; cursor was not advanced',$result['requestId']??null);
        nmsStoreSyncError($pdo,$environment,$msg);
        return ['ok'=>false,'environment'=>$environment,'since'=>$sinceIso,'requestId'=>$result['requestId']??null,'error'=>$msg];
    }
    $features=$api['data']['geojson'];
    foreach(['totalCount','totalRecords','numberReturned']as$key){
        $count=$api['data'][$key]??null;
        if($count!==null&&(!is_numeric($count)||(int)$count!==count($features))){
            nmsStoreSyncError($pdo,$environment,'Delta record count mismatch; cursor was not advanced.');
            return ['ok'=>false,'environment'=>$environment,'since'=>$sinceIso,'error'=>'FAA delta record count mismatch.'];
        }
    }
    $processed=0;$skipped=0;$replayed=0;$cancellations=[];$geometryWarnings=0;$geometryIssues=[];$rawArchiveFailures=0;
    try {
        $pdo->beginTransaction();
        $existing=$pdo->prepare("SELECT last_updated FROM notams WHERE nms_id=:id AND source='FAA_NMS' AND environment=:environment FOR UPDATE");
        foreach ($features as $index => $feature) {
            try {
                if (!is_array($feature)) throw new RuntimeException('Invalid NMS delta feature.');
                if(!ycArchiveRawNmsValue($feature))$rawArchiveFailures++;
                $record=nmsNormalizeFeature($feature,$environment);
                if ($record===null) throw new RuntimeException('Invalid NMS delta record.');
            } catch (Throwable $e) {
                throw new RuntimeException('Delta record '.($index+1).': '.$e->getMessage(),0,$e);
            }
            $existing->execute(['id'=>$record['nms_id'],'environment'=>$environment]);$prior=$existing->fetchColumn();$existing->closeCursor();
            if(is_string($prior)&&is_string($record['last_updated'])&&strcmp($prior,$record['last_updated'])>0){$processed++;$replayed++;continue;}
            try{$geometryIssue=nmsUpsertRecord($pdo,$record);}catch(Throwable $e){throw new RuntimeException('Delta record '.($index+1).'; ID='.substr((string)$record['nms_id'],0,120).': '.$e->getMessage(),0,$e);}
            if (is_array($geometryIssue)) {
                $geometryWarnings++;
                if (count($geometryIssues)<500) $geometryIssues[]=$geometryIssue;
            }
            $id=(string)$record['nms_id'];
            if (strtoupper((string)$record['notam_type'])==='C') $cancellations[$id]=$record;
            else unset($cancellations[$id]);
            $processed++;
        }
        $references=nmsApplyCancellationReferences($pdo,array_values($cancellations),$environment,$now);
        $requestId=nmsStoreShortText($result['requestId']??$api['requestId']??$api['requestID']??$api['request_id']??null,150);
        $completedAt=$completeBaseline?gmdate('Y-m-d H:i:s'):null;
        $s=$pdo->prepare("UPDATE notam_sync_state SET last_successful_sync=:sync,last_request_id=:rid,last_error=NULL".($completeBaseline?",last_full_load=:completed":"")." WHERE source='FAA_NMS' AND environment=:environment");
        $syncParams=['sync'=>$syncThrough,'rid'=>$requestId,'environment'=>$environment];
        if($completeBaseline)$syncParams['completed']=$completedAt;
        $s->execute($syncParams);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        nmsStoreSyncError($pdo,$environment,'Local NOTAM sync failed: '.nmsSafeError($e->getMessage()));
        return ['ok'=>false,'environment'=>$environment,'since'=>$sinceIso,'error'=>'Local NOTAM sync failed.','detail'=>nmsSafeError($e->getMessage()),'rawArchiveFailures'=>$rawArchiveFailures];
    }
    if($rawArchiveFailures>0)nmsCronLog('WARNING raw NMS archive write failures: '.$rawArchiveFailures);
    try{$cleanup=$recoverySince!==null&&!$completeBaseline?['ok'=>true,'skipped'=>true]:nmsCleanupOldNotams($pdo,$environment,3,false);}catch(Throwable$e){$cleanup=['ok'=>false,'retentionDays'=>3,'error'=>$e->getMessage()];}
    try{$geometryDiagnostics=nmsGeometryDiagnostics($pdo,$environment,$geometryIssues);}catch(Throwable$e){$geometryDiagnostics=['unresolvedCount'=>$geometryWarnings,'unresolved'=>$geometryIssues,'error'=>'Geometry diagnostics failed.'];nmsCronLog('WARNING geometry diagnostics: '.$e->getMessage());}
    return['ok'=>true,'environment'=>$environment,'since'=>$sinceIso,'syncThrough'=>$syncThrough.'Z','baselineCompletedAt'=>$completedAt,'requestId'=>$requestId,'upstreamStatus'=>$result['status']??200,'apiStatus'=>$api['status']??null,'received'=>count($features),'processed'=>$processed,'skipped'=>$skipped,'olderReplayed'=>$replayed,'geometryWarnings'=>$geometryWarnings,'geometryIssues'=>$geometryIssues,'geometryDiagnostics'=>$geometryDiagnostics,'rawArchiveFailures'=>$rawArchiveFailures,'cancellationTargets'=>array_values(array_unique(array_column($references['byEvent'],'ident'))),'referenceResolution'=>$references['diagnostics'],'retentionCleanup'=>$cleanup];
}

function nmsFullContentApiPath(string $url):string{
    $url=trim($url);$path=$url;
    if(preg_match('#^https?://#i',$url)){
        $parts=parse_url($url);$host=parse_url(nmsPrivateConfig()['host'],PHP_URL_HOST);
        if(!is_array($parts)||($parts['scheme']??'')!=='https'||strcasecmp((string)($parts['host']??''),(string)$host)!==0||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||(isset($parts['port'])&&$parts['port']!==443))throw new RuntimeException('Unexpected FAA initial load content URL.');
        $path=(string)($parts['path']??'');
    }
    foreach(['/nmsapi/v1','/v1']as$prefix)if(str_starts_with($path,$prefix.'/content/')){$path=substr($path,strlen($prefix));break;}
    if(!preg_match('#^/content/[A-Za-z0-9_.~%+=/-]+$#D',$path)||preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\\\\\x00-\x20]~',rawurldecode($path)))throw new RuntimeException('Unexpected FAA initial load content path.');
    return $path;
}
function nmsFullWritePayload(string $payload,string $path):void{if(@file_put_contents($path,$payload,LOCK_EX)===false)throw new RuntimeException('NMS initial load temporary file could not be written.');}
function nmsFullMaterializeXml(string $inputPath): string {
    $fh=@fopen($inputPath,'rb');if(!$fh)throw new RuntimeException('Snapshot download could not be opened.');
    $magic=fread($fh,4);fclose($fh);$xmlPath=$inputPath.'.xml';
    if(substr($magic,0,2)==="\x1f\x8b"){
        if(!function_exists('gzopen'))throw new RuntimeException('PHP zlib extension is required.');
        $in=@gzopen($inputPath,'rb');$out=@fopen($xmlPath,'wb');
        try{
            if(!$in||!$out)throw new RuntimeException('Snapshot gzip could not be opened.');
            while(!gzeof($in)){
                $chunk=gzread($in,1048576);
                if($chunk===false||($chunk===''&&!gzeof($in)))throw new RuntimeException('Snapshot gzip read failed.');
                if($chunk!==''&&fwrite($out,$chunk)!==strlen($chunk))throw new RuntimeException('Snapshot XML write failed.');
            }
            if(!fflush($out))throw new RuntimeException('Snapshot XML flush failed.');
        }finally{if(is_resource($in))gzclose($in);if(is_resource($out))fclose($out);}
        return $xmlPath;
    }
    if($magic==="PK\x03\x04"){
        if(!class_exists(ZipArchive::class))throw new RuntimeException('PHP ZipArchive extension is required.');
        $zip=new ZipArchive();if($zip->open($inputPath)!==true)throw new RuntimeException('Snapshot ZIP could not be opened.');
        $in=null;$out=null;
        try{
            $files=[];$xmlFiles=[];
            for($i=0;$i<$zip->numFiles;$i++){
                $name=$zip->getNameIndex($i);
                if(!is_string($name)||str_ends_with($name,'/'))continue;
                $files[]=$name;
                if(preg_match('/\.(?:xml|aixm)$/iD',$name))$xmlFiles[]=$name;
            }
            $candidates=$xmlFiles?:$files;
            if(count($candidates)!==1)throw new RuntimeException('Snapshot ZIP has no unique XML payload; completeness cannot be verified.');
            $name=$candidates[0];$entry=$zip->statName($name);
            $in=$zip->getStream($name);$out=@fopen($xmlPath,'wb');
            if(!$in||!$out||!is_array($entry))throw new RuntimeException('Snapshot ZIP member could not be opened.');
            $bytes=stream_copy_to_stream($in,$out);
            if($bytes===false||$bytes!==(int)$entry['size']||!fflush($out))throw new RuntimeException('Snapshot ZIP member is incomplete.');
        }finally{if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);$zip->close();}
        return $xmlPath;
    }
    if(!@copy($inputPath,$xmlPath))throw new RuntimeException('Snapshot XML could not be materialized.');
    return $xmlPath;
}


function nmsFullUpsert(PDO $pdo,array $r):void{static$stmt=null;if(!$stmt instanceof PDOStatement)$stmt=$pdo->prepare('INSERT INTO notams (nms_id,series,number,year,notam_type,classification,affected_fir,location,icao_location,account_id,selection_code,traffic,purpose,scope,minimum_fl,maximum_fl,effective_start,effective_end,effective_end_raw,estimated,schedule,lower_limit,upper_limit,coordinates_raw,radius_nm,notam_text,last_updated,status,raw_json,source,environment) VALUES (:nms_id,:series,:number,:year,:notam_type,:classification,:affected_fir,:location,:icao_location,:account_id,:selection_code,:traffic,:purpose,:scope,:minimum_fl,:maximum_fl,:effective_start,:effective_end,:effective_end_raw,:estimated,:schedule,:lower_limit,:upper_limit,:coordinates_raw,:radius_nm,:notam_text,:last_updated,:status,:raw_json,:source,:environment) ON DUPLICATE KEY UPDATE geometry=IF((notam_type<=>VALUES(notam_type)) AND (location<=>VALUES(location)) AND (icao_location<=>VALUES(icao_location)) AND (selection_code<=>VALUES(selection_code)) AND (notam_text<=>VALUES(notam_text)) AND (coordinates_raw<=>VALUES(coordinates_raw)) AND (radius_nm<=>VALUES(radius_nm)) AND (effective_start<=>VALUES(effective_start)) AND (effective_end_raw<=>VALUES(effective_end_raw)) AND (last_updated<=>VALUES(last_updated)),geometry,NULL),raw_json=IF(geometry IS NOT NULL,raw_json,VALUES(raw_json)),series=COALESCE(VALUES(series),series),number=COALESCE(VALUES(number),number),year=COALESCE(VALUES(year),year),notam_type=COALESCE(VALUES(notam_type),notam_type),classification=COALESCE(VALUES(classification),classification),affected_fir=COALESCE(VALUES(affected_fir),affected_fir),location=COALESCE(VALUES(location),location),icao_location=COALESCE(VALUES(icao_location),icao_location),account_id=COALESCE(VALUES(account_id),account_id),selection_code=COALESCE(VALUES(selection_code),selection_code),traffic=COALESCE(VALUES(traffic),traffic),purpose=COALESCE(VALUES(purpose),purpose),scope=COALESCE(VALUES(scope),scope),minimum_fl=COALESCE(VALUES(minimum_fl),minimum_fl),maximum_fl=COALESCE(VALUES(maximum_fl),maximum_fl),effective_start=COALESCE(VALUES(effective_start),effective_start),effective_end=COALESCE(VALUES(effective_end),effective_end),effective_end_raw=COALESCE(VALUES(effective_end_raw),effective_end_raw),estimated=COALESCE(VALUES(estimated),estimated),schedule=COALESCE(VALUES(schedule),schedule),lower_limit=COALESCE(VALUES(lower_limit),lower_limit),upper_limit=COALESCE(VALUES(upper_limit),upper_limit),coordinates_raw=COALESCE(VALUES(coordinates_raw),coordinates_raw),radius_nm=COALESCE(VALUES(radius_nm),radius_nm),notam_text=COALESCE(VALUES(notam_text),notam_text),last_updated=COALESCE(VALUES(last_updated),last_updated),status=VALUES(status),source=VALUES(source),environment=VALUES(environment),updated_at=UTC_TIMESTAMP()');$stmt->execute($r);}
function nmsFullDate(mixed $value): ?string {
    $raw=trim((string)($value??''));
    if($raw===''||strtoupper($raw)==='PERM')return null;
    try{
        $format=match(strlen($raw)){10=>'!ymdHi',12=>'!YmdHi',14=>'!YmdHis',default=>null};
        if($format!==null&&ctype_digit($raw)){
            $d=DateTimeImmutable::createFromFormat($format,$raw,new DateTimeZone('UTC'));
            $errors=DateTimeImmutable::getLastErrors();
            return $d instanceof DateTimeImmutable&&($errors===false||(!$errors['warning_count']&&!$errors['error_count']))?$d->format('Y-m-d H:i:s'):null;
        }
        return nmsValidatedDate($raw);
    }catch(Throwable){return null;}
}
function nmsEstimatedEndRaw(?string $raw): bool{return preg_match('/EST$/iD',trim((string)$raw))===1;}
function nmsEffectiveDate(?string $raw,string $field,string $id): ?string {
    if($raw===null||trim($raw)==='')return null;
    $value=trim($raw);$isEnd=$field==='effectiveEnd';
    if($isEnd&&strtoupper($value)==='PERM')return null;
    if($isEnd&&nmsEstimatedEndRaw($value))$value=rtrim(substr($value,0,-3));
    $date=null;
    if(preg_match('/^(?:\d{10}|\d{12}|\d{14}|\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2}| UTC)?)$/iD',$value))$date=nmsFullDate($value);
    if($date===null)throw new RuntimeException('Invalid NOTAM '.$field.'; ID='.substr($id,0,120).'; raw='.json_encode(substr($raw,0,160),JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES));
    return $date;
}
function nmsFullClass(?string$value):?string{$value=strtoupper(trim((string)$value));if($value==='')return null;return match($value){'DOM'=>'DOMESTIC','INTL'=>'INTERNATIONAL','MIL'=>'MILITARY','LMIL','LOCAL_MIL'=>'LOCAL_MILITARY',default=>$value};}
function nmsFullChildText(DOMNode$parent,string$localName):?string{foreach($parent->childNodes as$child)if($child instanceof DOMElement&&$child->localName===$localName){$v=trim($child->textContent);return$v===''?null:$v;}return null;}
function nmsFullFirstText(DOMXPath$xp,string$localName,?DOMNode$context=null):?string{$nodes=$xp->query('.//*[local-name()="'.$localName.'"][1]',$context);if(!$nodes||$nodes->length===0)return null;$v=trim((string)$nodes->item(0)?->textContent);return$v===''?null:$v;}
function nmsFullNormalizeMessage(string$xml,string$environment,array$namespaces=[]):?array{if(stripos($xml,'<!DOCTYPE')!==false||stripos($xml,'<!ENTITY')!==false)throw new RuntimeException('Unexpected XML declaration.');if(!class_exists(DOMDocument::class))throw new RuntimeException('PHP DOM extension is not enabled.');$attributes='';foreach(array_replace(['xmlns'=>'http://www.aixm.aero/schema/5.1/message','xmlns:aixm'=>'http://www.aixm.aero/schema/5.1','xmlns:event'=>'http://www.aixm.aero/schema/5.1/event','xmlns:xlink'=>'http://www.w3.org/1999/xlink','xmlns:xsi'=>'http://www.w3.org/2001/XMLSchema-instance','xmlns:gml'=>'http://www.opengis.net/gml/3.2','xmlns:fnse'=>'http://www.aixm.aero/schema/5.1/extensions/FAA/FNSE','xmlns:fns'=>'urn:us.gov.dot.faa.aim.fns'],$namespaces)as$key=>$uri){if($key!=='xmlns'&&!preg_match('/^xmlns:[A-Za-z_][A-Za-z0-9_.-]*$/D',(string)$key))continue;$attributes.=' '.$key.'="'.htmlspecialchars((string)$uri,ENT_QUOTES|ENT_XML1,'UTF-8').'"';}$wrapped='<nmswrap'.$attributes.'>'.$xml.'</nmswrap>';$doc=new DOMDocument();$prev=libxml_use_internal_errors(true);$loaded=$doc->loadXML($wrapped,LIBXML_NONET|LIBXML_COMPACT);libxml_clear_errors();libxml_use_internal_errors($prev);if(!$loaded||!$doc->documentElement)return null;$xp=new DOMXPath($doc);$messages=$xp->query('//*[local-name()="AIXMBasicMessage"]');if(!$messages||$messages->length===0)return null;$root=$messages->item(0);if(!$root instanceof DOMElement)return null;$nmsId=trim($root->getAttributeNS('http://www.opengis.net/gml/3.2','id'));if($nmsId==='')$nmsId=trim($root->getAttribute('gml:id'));if($nmsId==='')return null;$notams=$xp->query('.//*[local-name()="NOTAM"]',$root);if(!$notams||$notams->length===0)return null;$notam=$notams->item(0);if(!$notam instanceof DOMNode)return null;$extensions=$xp->query('.//*[local-name()="EventExtension"]',$root);$extension=($extensions&&$extensions->length>0)?$extensions->item(0):null;$startRaw=nmsFullChildText($notam,'effectiveStart');$endRaw=nmsFullChildText($notam,'effectiveEnd');$start=nmsEffectiveDate($startRaw,'effectiveStart',$nmsId);$end=nmsEffectiveDate($endRaw,'effectiveEnd',$nmsId);$type=nmsFullChildText($notam,'type');$lastUpdated=$extension instanceof DOMNode?nmsFullFirstText($xp,'lastUpdated',$extension):null;$class=$extension instanceof DOMNode?nmsFullFirstText($xp,'classification',$extension):null;$core=['id'=>$nmsId];foreach($notam->childNodes as$child)if($child instanceof DOMElement)$core[$child->localName]=trim($child->textContent);$core['publisherNOF']=$notams->length===1&&$notam instanceof DOMElement?notamXmlPublisher($notam):null;if($extension instanceof DOMNode)foreach(['accountId','icaoLocation','classification','lastUpdated']as$key)$core[$key]=nmsFullFirstText($xp,$key,$extension);$issued=nmsFullDate($core['issued']??null);if($issued!==null)$core['issued']=str_replace(' ','T',$issued).'Z';$raw=json_encode(['type'=>'Feature','geometry'=>null,'properties'=>['coreNOTAMData'=>['notam'=>$core]],'aixm'=>$xml],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);return['raw_json'=>$raw,'nms_id'=>$nmsId,'series'=>nmsFullChildText($notam,'series'),'number'=>nmsFullChildText($notam,'number'),'year'=>nmsStoreInt(nmsFullChildText($notam,'year')),'notam_type'=>$type,'classification'=>nmsFullClass($class),'affected_fir'=>nmsFullChildText($notam,'affectedFir'),'location'=>nmsFullChildText($notam,'location'),'icao_location'=>$extension instanceof DOMNode?nmsFullFirstText($xp,'icaoLocation',$extension):null,'account_id'=>$extension instanceof DOMNode?nmsFullFirstText($xp,'accountId',$extension):null,'selection_code'=>nmsFullChildText($notam,'selectionCode'),'traffic'=>nmsFullChildText($notam,'traffic'),'purpose'=>nmsFullChildText($notam,'purpose'),'scope'=>nmsFullChildText($notam,'scope'),'minimum_fl'=>nmsStoreInt(nmsFullChildText($notam,'minimumFl')),'maximum_fl'=>nmsStoreInt(nmsFullChildText($notam,'maximumFl')),'effective_start'=>$start,'effective_end'=>$end,'effective_end_raw'=>$endRaw,'estimated'=>nmsEstimatedEndRaw($endRaw)?'true':nmsFullChildText($notam,'estimated'),'schedule'=>nmsFullChildText($notam,'schedule'),'lower_limit'=>nmsFullChildText($notam,'lowerLimit'),'upper_limit'=>nmsFullChildText($notam,'upperLimit'),'coordinates_raw'=>nmsFullChildText($notam,'coordinates'),'radius_nm'=>nmsStoreFloat(nmsFullChildText($notam,'radius')),'notam_text'=>nmsFullChildText($notam,'text'),'last_updated'=>nmsFullDate($lastUpdated),'status'=>nmsRecordStatus($type,$start,$endRaw,$end),'source'=>'FAA_NMS','environment'=>$environment];}

function nmsFullProgressPath(string$environment):string{return nmsCacheDir().DIRECTORY_SEPARATOR.'initial_progress_'.$environment.'.json';}
function nmsFullReadProgress(string$environment):?array{$path=nmsFullProgressPath($environment);if(!is_file($path))return null;$raw=@file_get_contents($path);$data=$raw===false?null:json_decode($raw,true);if(!is_array($data)||empty($data['xmlPath'])||!is_file((string)$data['xmlPath']))return null;return$data;}
function nmsFullWriteProgress(string$environment,array$state):void{ycRuntimeWriteJson(nmsFullProgressPath($environment),$state);}
// Stream the complete document. SOAP is the documented legacy IL envelope.
function nmsFullSnapshotInfo(string $xmlPath,string $environment):array{
    if(!class_exists(XMLReader::class))throw new RuntimeException('PHP XMLReader extension is required for FAA SOAP Initial Load.');
    $recordsPath=$xmlPath.'.records';$tmp=$recordsPath.'.tmp';
    if(is_link($recordsPath)||is_link($tmp))throw new RuntimeException('Unsafe snapshot record path.');
    $out=@fopen($tmp,'wb');if(!$out)throw new RuntimeException('Snapshot record spool could not be opened.');
    $reader=new XMLReader();$previous=libxml_use_internal_errors(true);libxml_clear_errors();
    $root=null;$soap=false;$bodyDepth=null;$bodySeen=false;$bodyClosed=false;$rootClosed=false;$scopes=[];$count=0;$collections=[];$declaredTotal=0;$covered=0;$allDeclared=true;$allStamped=true;$stamps=[];$lastBeat=time();$shape=[];
    try{
        if(!$reader->open($xmlPath,null,LIBXML_NONET|LIBXML_COMPACT))throw new RuntimeException('FAA snapshot XML could not be opened.');
        $reader->setParserProperty(XMLReader::LOADDTD,false);$reader->setParserProperty(XMLReader::SUBST_ENTITIES,false);
        while($reader->read()){
            $type=$reader->nodeType;$depth=$reader->depth;$name=$reader->localName;
            if($type===XMLReader::DOC_TYPE||$type===XMLReader::ENTITY_REF)throw new RuntimeException('Snapshot contains a prohibited DTD or entity.');
            if($type===XMLReader::END_ELEMENT){
                if(isset($collections[$depth])){
                    $col=$collections[$depth];unset($collections[$depth]);
                    if($col['declared']!==null&&$col['declared']!==$col['actual'])throw new RuntimeException('FAA FeatureCollection count differs from its AIXM message count.');
                    if($col['declared']===null)$allDeclared=false;else $declaredTotal+=$col['declared'];
                    if($col['stamp']===null)$allStamped=false;else $stamps[]=$col['stamp'];
                    $covered+=$col['actual'];
                }
                if($soap&&$bodyDepth===$depth&&$name==='Body'){$bodyClosed=true;$bodyDepth=null;}
                if($depth===0)$rootClosed=true;
                continue;
            }
            if($type!==XMLReader::ELEMENT)continue;
            if(count($shape)<20&&$depth<=5&&!in_array($reader->name,$shape,true))$shape[]=$reader->name;
            $scope=$scopes[$depth-1]??[];
            $empty=$reader->isEmptyElement;$namespace=$reader->namespaceURI;
            if($reader->hasAttributes){
                $reader->moveToFirstAttribute();
                do{if($reader->name==='xmlns'||$reader->prefix==='xmlns')$scope[$reader->name]=$reader->value;}while($reader->moveToNextAttribute());
                $reader->moveToElement();
            }
            $scopes[$depth]=$scope;
            if($depth===0){
                if($root!==null)throw new RuntimeException('Snapshot has multiple XML roots.');
                $root=$name;
                $soap=$name==='Envelope'&&in_array($namespace,['http://schemas.xmlsoap.org/soap/envelope/','http://www.w3.org/2003/05/soap-envelope'],true);
                if(!$soap&&$name!=='FeatureCollection')throw new RuntimeException('Unsupported FAA snapshot root: '.$reader->name.'.');
                if($empty)throw new RuntimeException('FAA snapshot root is empty.');
            }
            if($soap&&$depth===1&&$name==='Body'&&in_array($namespace,['http://schemas.xmlsoap.org/soap/envelope/','http://www.w3.org/2003/05/soap-envelope'],true)){
                if($bodySeen||$empty)throw new RuntimeException('FAA SOAP Body is empty or duplicated.');
                $bodySeen=true;$bodyDepth=$depth;
            }
            if($soap&&$bodyDepth!==null&&$name==='Fault'&&in_array($namespace,['http://schemas.xmlsoap.org/soap/envelope/','http://www.w3.org/2003/05/soap-envelope'],true)){
                $fault=$reader->readOuterXml();$message='FAA returned a SOAP Fault.';
                $doc=new DOMDocument();
                if(is_string($fault)&&strlen($fault)<65536&&$doc->loadXML($fault,LIBXML_NONET)){
                    $xp=new DOMXPath($doc);$reason=trim((string)$xp->evaluate('string((//*[local-name()="faultstring"]|//*[local-name()="Reason"]/*[local-name()="Text"])[1])'));
                    if($reason!=='')$message.=' '.nmsSafeError($reason);
                }
                throw new RuntimeException($message);
            }
            $inData=!$soap||($bodyDepth!==null&&$depth>$bodyDepth);
            if($name==='FeatureCollection'&&$inData){
                if($collections)throw new RuntimeException('Nested FAA FeatureCollections are ambiguous.');
                $declared=$reader->getAttribute('numberReturned')??$reader->getAttribute('numberOfFeatures');
                $matched=$reader->getAttribute('numberMatched');
                if($declared!==null&&!ctype_digit($declared))throw new RuntimeException('Invalid FAA FeatureCollection count.');
                if($matched!==null&&ctype_digit($matched)&&$declared!==null&&(int)$matched!==(int)$declared)throw new RuntimeException('FAA snapshot declares a partial result.');
                $stamp=$reader->getAttribute('timeStamp');
                if($stamp!==null){
                    if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$stamp)||nmsValidatedDate($stamp)===null)throw new RuntimeException('Invalid FAA snapshot timestamp.');
                    $ts=strtotime($stamp);if($ts===false||$ts>time()+30)throw new RuntimeException('FAA snapshot timestamp is in the future.');
                }else $ts=null;
                if(!$empty)$collections[$depth]=['declared'=>$declared===null?null:(int)$declared,'stamp'=>$ts,'actual'=>0];
                elseif($declared!==null&&(int)$declared!==0)throw new RuntimeException('Empty FAA FeatureCollection has a nonzero count.');
            }
            if($name==='AIXMBasicMessage'){
                if(!$inData)throw new RuntimeException('AIXM NOTAM was found outside the SOAP Body.');
                $xml=$reader->readOuterXml();
                if(!is_string($xml)||$xml===''||strlen($xml)>16777216)throw new RuntimeException('Invalid or oversized AIXM message in snapshot.');
                $line=json_encode(['xml'=>$xml,'namespaces'=>$scope],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
                if(fwrite($out,$line)!==strlen($line))throw new RuntimeException('Snapshot record spool write failed.');
                $count++;
                foreach($collections as &$col)$col['actual']++;
                unset($col);
                // readOuterXml does not consume the element; the reader still validates all descendants.
            }
            if(time()-$lastBeat>=30){
                nmsCronWriteState($environment,['ok'=>null,'mode'=>'initial-load','phase'=>'validating-snapshot','running'=>true,'complete'=>false,'scanned'=>$count,'processed'=>0]);
                $lastBeat=time();
            }
        }
        $errors=libxml_get_errors();
        foreach($errors as $err)if($err->level>=LIBXML_ERR_ERROR)throw new RuntimeException('FAA snapshot XML is incomplete or malformed near line '.$err->line.'.');
        if(!$rootClosed||($soap&&(!$bodySeen||!$bodyClosed))||$collections||$count<1)throw new RuntimeException('No complete AIXM NOTAM payload was found. XML structure: '.implode(' > ',$shape));
        if(!fflush($out))throw new RuntimeException('Snapshot record spool flush failed.');
        fclose($out);$out=null;
        if(!@rename($tmp,$recordsPath))throw new RuntimeException('Snapshot record spool could not be committed.');
        @chmod($recordsPath,0600);
        $declared=$allDeclared&&$covered===$count?$declaredTotal:null;
        $stamp=$allStamped&&$covered===$count&&$stamps?min($stamps):null;
        return ['recordsPath'=>$recordsPath,'expected'=>$count,'declaredExpected'=>$declared,'snapshotAt'=>$stamp===null?null:gmdate('Y-m-d\TH:i:s\Z',$stamp),'catchupSince'=>$stamp===null?null:gmdate('Y-m-d\TH:i:s\Z',$stamp-120),'format'=>$soap?'SOAP/AIXM':'AIXM','recordsBytes'=>filesize($recordsPath)];
    }finally{
        $reader->close();if(is_resource($out))fclose($out);if(is_file($tmp))@unlink($tmp);
        libxml_clear_errors();libxml_use_internal_errors($previous);
    }
}

function nmsFullOwnedFile(string $path,string $environment):bool{
    return dirname($path)===nmsCacheDir()&&!is_link($path)&&preg_match('/^initial_'.preg_quote($environment,'/').'_[0-9]+_[0-9]+\.bin(?:\.xml(?:\.records(?:\.tmp)?|\.checklist(?:\.tmp)?)?)?$/D',basename($path))===1;
}
function nmsFullCleanupState(string $environment,array $state):void{
    @unlink(nmsFullProgressPath($environment));
    $xml=(string)($state['xmlPath']??'');
    foreach([$xml,(string)($state['downloadPath']??''),$xml.'.records',$xml.'.records.tmp',$xml.'.checklist',$xml.'.checklist.tmp']as $path)
        if(nmsFullOwnedFile($path,$environment)&&is_file($path))@unlink($path);
}
function nmsFullPrepareState(string $environment):array{
    $state=nmsFullReadProgress($environment);
    if($state!==null){
        if(!nmsFullOwnedFile((string)$state['xmlPath'],$environment))throw new RuntimeException('Unsafe saved FAA snapshot path.');
        if(($state['phase']??'')==='invalid'){
            $retry=nmsPullLimits($environment)['lastBulkAt']+86400;
            if($retry>time())throw new NmsPullWait($retry,'bulk');
            nmsFullCleanupState($environment,$state);$state=null;
        }elseif(($state['formatVersion']??null)!==3){
            // Reparse any already-downloaded legacy snapshot instead of making another bulk request.
            $state=['formatVersion'=>3,'environment'=>$environment,'xmlPath'=>$state['xmlPath'],'downloadPath'=>$state['downloadPath']??null,'phase'=>'downloaded','startedAt'=>gmdate('Y-m-d\TH:i:s\Z'),'processed'=>0,'byteOffset'=>0,'skipped'=>0];
            nmsFullWriteProgress($environment,$state);
        }
    }
    if($state===null){
        nmsReservePull($environment,true);
        $base=nmsCacheDir().DIRECTORY_SEPARATOR.'initial_'.$environment.'_'.getmypid().'_'.time();
        $downloadPath=$base.'.bin';$xmlPath=$downloadPath.'.xml';
        try{
            $meta=nmsGet('/notams/il',['allowRedirect'=>'false'],null,false);
            if(!($meta['ok']??false))throw new RuntimeException((string)($meta['error']??'FAA Initial Load request failed.'));
            $requestId=$meta['requestId']??null;$GLOBALS['nmsRequestId']=$requestId;
            if(!nmsResponseSuccess($meta['data']??null))throw new RuntimeException(nmsResponseError($meta['data']??null,'FAA Initial Load metadata was not successful',$requestId));
            $contentUrl=$meta['data']['data']['url']??null;
            if(!is_string($contentUrl)||trim($contentUrl)==='')throw new RuntimeException('FAA Initial Load response did not contain data.url.');
            $download=nmsDownloadToFile(nmsFullContentApiPath($contentUrl),$downloadPath);
            if(!($download['ok']??false))throw new RuntimeException(nmsSafeError((string)($download['error']??'FAA snapshot download failed.')));
            $xmlPath=nmsFullMaterializeXml($downloadPath);
            $state=['formatVersion'=>3,'environment'=>$environment,'xmlPath'=>$xmlPath,'downloadPath'=>$downloadPath,'phase'=>'downloaded','startedAt'=>gmdate('Y-m-d\TH:i:s\Z'),'requestId'=>$requestId,'byteOffset'=>0,'processed'=>0,'skipped'=>0];
            nmsFullWriteProgress($environment,$state);
        }catch(Throwable $e){
            foreach([$downloadPath,$xmlPath]as $path)if(nmsFullOwnedFile($path,$environment)&&is_file($path))@unlink($path);
            throw $e;
        }
    }
    if(($state['phase']??'')==='downloaded'){
        try{
            $info=nmsFullSnapshotInfo((string)$state['xmlPath'],$environment);
            $state=array_replace($state,$info,['phase'=>'import','startedAt'=>gmdate('Y-m-d\TH:i:s\Z'),'byteOffset'=>0,'processed'=>0,'skipped'=>0]);
            nmsFullWriteProgress($environment,$state);
        }catch(Throwable $e){
            $state['phase']='invalid';$state['error']=nmsSafeError($e->getMessage());nmsFullWriteProgress($environment,$state);
            throw $e;
        }
    }
    $records=(string)($state['recordsPath']??'');
    if(!nmsFullOwnedFile($records,$environment)||!is_file($records)||(int)filesize($records)!==(int)($state['recordsBytes']??-1))throw new RuntimeException('Saved FAA snapshot record spool is missing or incomplete.');
    return $state;
}
function nmsFullNextMessage($fh,int $offset):?array{
    if(fseek($fh,$offset)!==0)throw new RuntimeException('Initial load cursor could not seek to its saved position.');
    $line=fgets($fh,33554433);
    if($line===false){if(feof($fh))return null;throw new RuntimeException('Snapshot record read failed.');}
    if(!str_ends_with($line,"\n"))throw new RuntimeException('Snapshot record spool contains a truncated message.');
    $record=json_decode($line,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($record)||!is_string($record['xml']??null)||!is_array($record['namespaces']??null))throw new RuntimeException('Snapshot record spool is invalid.');
    $next=ftell($fh);if($next===false)throw new RuntimeException('Snapshot record offset is unavailable.');
    return $record+['nextOffset'=>$next];
}
function nmsFullFetchChecklist(string $environment,array $state):array{
    nmsReservePull($environment);
    $at=gmdate('Y-m-d\TH:i:s\Z');$result=nmsGet('/notams/checklist',[],null,false);
    $GLOBALS['nmsRequestId']=$result['requestId']??null;
    if(!($result['ok']??false))throw new RuntimeException((string)($result['error']??'FAA checklist request failed.'));
    $api=$result['data']??null;
    if(!nmsResponseSuccess($api)||!is_array($api['data']['checklist']??null)||!array_is_list($api['data']['checklist'])||!empty($api['data']['hasMore'])||!empty($api['data']['nextPage'])||!empty($api['data']['truncated']))throw new RuntimeException(nmsResponseError($api,'FAA checklist response is incomplete or invalid',$result['requestId']??null));
    $items=$api['data']['checklist'];
    if(!$items)throw new RuntimeException('FAA returned an empty active checklist; baseline completeness cannot be verified.');
    $path=(string)$state['xmlPath'].'.checklist';$tmp=$path.'.tmp';
    if(is_link($path)||is_link($tmp))throw new RuntimeException('Unsafe checklist spool path.');
    $out=@fopen($tmp,'wb');if(!$out)throw new RuntimeException('FAA checklist spool could not be opened.');
    $seen=[];$count=0;
    try{
        foreach($items as $item){
            $id=$item['id']??null;$last=$item['lastUpdated']??null;
            if(!is_string($id)||trim($id)!==$id||$id===''||strlen($id)>100||isset($seen[$id])||!is_string($last)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D',$last)||($last=nmsValidatedDate($last))===null)throw new RuntimeException('FAA checklist contains an invalid or duplicate NOTAM identity/update time.');
            $seen[$id]=true;$count++;$line=json_encode([$id,$last],JSON_THROW_ON_ERROR)."\n";
            if(fwrite($out,$line)!==strlen($line))throw new RuntimeException('FAA checklist spool write failed.');
        }
        foreach(['totalCount','totalRecords','numberReturned']as$key)if(isset($api['data'][$key])&&(!is_numeric($api['data'][$key])||(int)$api['data'][$key]!==$count))throw new RuntimeException('FAA checklist count mismatch.');
        if(!fflush($out))throw new RuntimeException('FAA checklist flush failed.');
        fclose($out);$out=null;
        if(!@rename($tmp,$path))throw new RuntimeException('FAA checklist spool could not be committed.');
        @chmod($path,0600);
        $state['checklistAt']=$at;$state['checklistCount']=$count;$state['checklistPath']=$path;$state['phase']='catchup';
        nmsFullWriteProgress($environment,$state);return $state;
    }finally{if(is_resource($out))fclose($out);if(is_file($tmp))@unlink($tmp);}
}
function nmsFullVerifyChecklist(PDO $pdo,string $environment,array $state):array{
    $path=(string)($state['checklistPath']??'');
    if(!nmsFullOwnedFile($path,$environment)||!is_file($path))throw new RuntimeException('FAA checklist verification file is missing.');
    $fh=@fopen($path,'rb');if(!$fh)throw new RuntimeException('FAA checklist could not be read.');
    $total=0;$missing=0;$older=0;$examples=[];$allIds=[];
    try{
        while(!feof($fh)){
            $batch=[];
            for($i=0;$i<500;$i++){
                $line=fgets($fh,4096);if($line===false)break;
                if(!str_ends_with($line,"\n"))throw new RuntimeException('FAA checklist spool is truncated.');
                $pair=json_decode($line,true,512,JSON_THROW_ON_ERROR);
                if(!is_array($pair)||count($pair)!==2||!is_string($pair[0])||!is_string($pair[1]))throw new RuntimeException('FAA checklist spool contains invalid data.');
                $batch[$pair[0]]=$pair[1];$allIds[$pair[0]]=true;$total++;
            }
            if(!$batch)break;
            $ids=array_map('strval',array_keys($batch));
            $stmt=$pdo->prepare("SELECT nms_id,last_updated FROM notams WHERE source='FAA_NMS' AND environment=? AND nms_id IN (".implode(',',array_fill(0,count($ids),'?')).')');
            $stmt->execute([$environment,...$ids]);$found=[];
            foreach($stmt->fetchAll(PDO::FETCH_ASSOC)as$row)$found[(string)$row['nms_id']]=$row['last_updated'];
            foreach($batch as$id=>$last){
                if(!array_key_exists($id,$found)){$missing++;if(count($examples)<5)$examples[]=(string)$id;}
                elseif(!is_string($found[$id])||strcmp($found[$id],$last)<0){$older++;if(count($examples)<5)$examples[]=(string)$id;}
            }
        }
    }finally{fclose($fh);}
    if($total!==(int)($state['checklistCount']??-1))throw new RuntimeException('FAA checklist verification count changed.');
    $checkTime=nmsValidatedDate((string)($state['checklistAt']??''));
    if($checkTime===null)throw new RuntimeException('FAA checklist time is invalid.');
    $unconfirmed=0;$cursor='';$referenceIndex=null;
    do{
        $stmt=$pdo->prepare("SELECT nms_id FROM notams WHERE source='FAA_NMS' AND environment=? AND nms_id>? AND (notam_type IS NULL OR notam_type<>'C') AND (effective_end_raw='PERM' OR effective_end IS NULL OR effective_end>=UTC_TIMESTAMP()) AND (last_updated IS NULL OR last_updated<=?) ORDER BY nms_id LIMIT 1000");
        $stmt->execute([$environment,$cursor,$checkTime]);$ids=$stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach($ids as $id){
            $cursor=(string)$id;
            if(isset($allIds[$cursor]))continue;
            if($referenceIndex===null)$referenceIndex=referenceBundle($pdo,new DateTimeImmutable('now',new DateTimeZone('UTC')));
            if(isset($referenceIndex['replacement'][$cursor])||isset($referenceIndex['cancellation'][$cursor]))continue;
            $unconfirmed++;
            if(count($examples)<5)$examples[]=$cursor;
        }
    }while(count($ids)===1000);
    return ['checked'=>$total,'missing'=>$missing,'older'=>$older,'unconfirmedLocal'=>$unconfirmed,'examples'=>$examples];
}

function nmsRunFullLoadSlice(int $limit=500,int $maxSeconds=10):array{
    $environment=nmsPrivateConfig()['env'];$pdo=nmsDb();$sync=nmsSyncState($pdo,$environment);$fh=null;$state=null;
    $limit=max(25,min(500,$limit));$maxSeconds=max(2,min(10,$maxSeconds));$started=microtime(true);
    try{
        $state=nmsFullPrepareState($environment);
        if(($state['phase']??'')==='verification-failed'){
            $retry=nmsPullLimits($environment)['lastBulkAt']+86400;
            if($retry>time())throw new NmsPullWait($retry,'bulk');
            nmsFullCleanupState($environment,$state);
            $state=nmsFullPrepareState($environment);
        }
        if(($state['phase']??'')==='import'){
            $fh=@fopen((string)$state['recordsPath'],'rb');if(!$fh)throw new RuntimeException('Initial Load record spool could not be opened.');
            $offset=(int)$state['byteOffset'];$slice=0;$eof=false;$archiveFailed=false;$pdo->beginTransaction();
            while($slice<$limit&&(microtime(true)-$started)<$maxSeconds){
                $next=nmsFullNextMessage($fh,$offset);if($next===null){$eof=true;break;}
                $recordNumber=(int)$state['processed']+$slice+1;
                $record=null;
                try{
                    $record=nmsFullNormalizeMessage($next['xml'],$environment,$next['namespaces']);
                    if($record===null)throw new RuntimeException('AIXM NOTAM could not be normalized.');
                    if(is_string($record['raw_json']??null)&&!ycArchiveRawNmsJson($record['raw_json']))$archiveFailed=true;
                    nmsFullUpsert($pdo,$record);
                }catch(Throwable $e){
                    $id=is_array($record)?'; ID='.substr((string)$record['nms_id'],0,120):'';
                    throw new RuntimeException('Snapshot record '.$recordNumber.$id.': '.$e->getMessage(),0,$e);
                }
                $offset=$next['nextOffset'];$slice++;
            }
            $pdo->commit();fclose($fh);$fh=null;
            if($archiveFailed)nmsCronLog('WARNING raw NMS archive write failure during Initial Load slice.');
            $state['byteOffset']=$offset;$state['processed']=(int)$state['processed']+$slice;$state['updatedAt']=gmdate('Y-m-d\TH:i:s\Z');
            $expected=(int)$state['expected'];
            nmsFullWriteProgress($environment,$state);
            if(!$eof)return ['ok'=>true,'complete'=>false,'environment'=>$environment,'phase'=>'import','processed'=>$state['processed'],'skipped'=>0,'expected'=>$expected,'progressPercent'=>min(99.9,round($state['processed']/$expected*100,1)),'format'=>$state['format'],'declaredExpected'=>$state['declaredExpected']];
            if($expected<1||$state['processed']!==$expected){$state['phase']='verification-failed';nmsFullWriteProgress($environment,$state);throw new RuntimeException('Initial Load record count mismatch; baseline was not marked complete.');}
            $startedUtc=nmsValidatedDate((string)$state['startedAt']);
            if($startedUtc===null)throw new RuntimeException('Initial Load checkpoint start time is invalid.');
            $verify=$pdo->prepare("SELECT COUNT(*) FROM notams WHERE source='FAA_NMS' AND environment=:environment AND updated_at>=:started");
            $verify->execute(['environment'=>$environment,'started'=>$startedUtc]);
            if((int)$verify->fetchColumn()!==$expected){$state['phase']='verification-failed';nmsFullWriteProgress($environment,$state);throw new RuntimeException('Unique stored NOTAM count does not match the parsed snapshot.');}
            $verify=$pdo->prepare("SELECT COUNT(*) FROM notams WHERE source='FAA_NMS' AND environment=:environment AND updated_at<:started AND status<>'cancelled' AND (notam_type IS NULL OR notam_type<>'C') AND (effective_end_raw='PERM' OR effective_end IS NULL OR effective_end>=UTC_TIMESTAMP())");
            $verify->execute(['environment'=>$environment,'started'=>$startedUtc]);$older=(int)$verify->fetchColumn();
            $since=isset($state['catchupSince'])?strtotime((string)$state['catchupSince']):false;
            $state['requiresChecklist']=$state['declaredExpected']===null||$since===false||time()-$since>23*3600||$older>0;
            $state['phase']=$state['requiresChecklist']?'checklist':'catchup';
            nmsFullWriteProgress($environment,$state);
        }
        if(($state['phase']??'')==='checklist')$state=nmsFullFetchChecklist($environment,$state);
        if(($state['phase']??'')==='catchup'){
            $useChecklist=!empty($state['requiresChecklist']);
            $since=isset($state['catchupSince'])?strtotime((string)$state['catchupSince']):false;
            if($since===false||time()-$since>23*3600){
                if(!$useChecklist){$state['requiresChecklist']=true;$state['phase']='checklist';nmsFullWriteProgress($environment,$state);return ['ok'=>true,'complete'=>false,'phase'=>'checklist','processed'=>$state['processed'],'expected'=>$state['expected'],'pausedForNextCron'=>true];}
                $since=time()-23*3600+60;
            }
            if($useChecklist){
                $checkAt=strtotime((string)($state['checklistAt']??''));
                if($checkAt===false||$checkAt<$since){$state['phase']='checklist';nmsFullWriteProgress($environment,$state);return ['ok'=>true,'complete'=>false,'phase'=>'checklist','processed'=>$state['processed'],'expected'=>$state['expected'],'pausedForNextCron'=>true];}
            }
            $catchup=nmsRunDeltaSync(600,gmdate('Y-m-d\TH:i:s\Z',$since),!$useChecklist);
            if(!($catchup['ok']??false)){
                return $catchup+['complete'=>false,'phase'=>'catchup','expected'=>$state['expected'],'snapshotProcessed'=>$state['processed'],'processed'=>$state['processed'],'format'=>$state['format']];
            }
            if(!$useChecklist){
                $completed=(string)$catchup['baselineCompletedAt'];nmsFullCleanupState($environment,$state);
                return ['ok'=>true,'complete'=>true,'environment'=>$environment,'phase'=>'complete','processed'=>$state['processed'],'expected'=>$state['expected'],'skipped'=>0,'progressPercent'=>100,'format'=>$state['format'],'declaredExpected'=>$state['declaredExpected'],'snapshotAt'=>$state['snapshotAt'],'completedAt'=>$completed.'Z','received'=>$catchup['received'],'geometryDiagnostics'=>$catchup['geometryDiagnostics']??null,'referenceResolution'=>$catchup['referenceResolution']??null,'catchup'=>$catchup];
            }
            $state['phase']='verify';$state['catchupThrough']=$catchup['syncThrough'];$state['catchupReceived']=$catchup['received'];$state['catchupProcessed']=$catchup['processed'];nmsFullWriteProgress($environment,$state);
        }
        if(($state['phase']??'')==='verify'){
            $verification=nmsFullVerifyChecklist($pdo,$environment,$state);
            if($verification['missing']>0||$verification['older']>0||$verification['unconfirmedLocal']>0){
                $message='FAA checklist verification failed: '.$verification['missing'].' missing, '.$verification['older'].' older, '.$verification['unconfirmedLocal'].' local records absent from the FAA checklist without a verified subsequent change. Baseline remains unverified.';
                if($verification['examples'])$message.=' Example NMS IDs: '.implode(', ',$verification['examples']);
                $state['phase']='verification-failed';$state['error']=$message;$state['verification']=$verification;nmsFullWriteProgress($environment,$state);throw new RuntimeException($message);
            }
            $through=nmsValidatedDate((string)$state['catchupThrough']);
            if($through===null||strtotime($through.' UTC')<strtotime((string)$state['checklistAt']))throw new RuntimeException('Delta cursor has not covered the FAA checklist time.');
            $completed=gmdate('Y-m-d H:i:s');
            $q=$pdo->prepare("UPDATE notam_sync_state SET last_full_load=:completed,last_error=NULL WHERE source='FAA_NMS' AND environment=:environment AND last_successful_sync>=:through");
            $q->execute(['completed'=>$completed,'environment'=>$environment,'through'=>$through]);
            if($q->rowCount()!==1)throw new RuntimeException('Verified baseline completion could not be recorded.');
            nmsFullCleanupState($environment,$state);
            return ['ok'=>true,'complete'=>true,'environment'=>$environment,'phase'=>'complete','processed'=>$state['processed'],'expected'=>$state['expected'],'skipped'=>0,'progressPercent'=>100,'format'=>$state['format'],'declaredExpected'=>$state['declaredExpected'],'snapshotAt'=>$state['snapshotAt'],'completedAt'=>$completed.'Z','received'=>$state['catchupReceived'],'batchProcessed'=>$state['catchupProcessed'],'syncThrough'=>$state['catchupThrough'],'checklistVerification'=>$verification];
        }
        throw new RuntimeException('Unexpected Initial Load checkpoint phase.');
    }catch(NmsPullWait $e){
        $current=$state??nmsFullReadProgress($environment)??[];
        return nmsWaitResult($e,$environment,['complete'=>false,'phase'=>$current['phase']??'waiting-for-bulk','processed'=>(int)($current['processed']??0),'expected'=>$current['expected']??null,'format'=>$current['format']??null]);
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        $message='Initial Load: '.nmsSafeError($e->getMessage());
        try{nmsStoreSyncError($pdo,$environment,$message);}catch(Throwable){}
        $current=$state??nmsFullReadProgress($environment)??[];
        return ['ok'=>false,'complete'=>false,'environment'=>$environment,'phase'=>$current['phase']??'initial-download','processed'=>(int)($current['processed']??0),'expected'=>$current['expected']??null,'error'=>$message,'detail'=>$message,'format'=>$current['format']??null];
    }finally{if(is_resource($fh))fclose($fh);}
}

// Called only while holding the existing exclusive NMS cron lock.
function nmsCleanupOrphanedSnapshots(string $environment,array &$result): void {
    $dir=nmsCacheDir();
    if(!is_dir($dir)||is_link($dir)||!is_readable($dir))return;
    $pattern='/^(initial_'.preg_quote($environment,'/').'_[0-9]+_[0-9]+\.bin)(?:\.xml(?:\.(?:records|checklist)(?:\.tmp)?)?)?$/D';
    $protected=[];$checkpoint=nmsFullProgressPath($environment);
    clearstatcache(true,$checkpoint);
    // A missing checkpoint is normal after a completed load. An unreadable or
    // invalid checkpoint is not: leave all snapshots intact in that case.
    if(file_exists($checkpoint)||is_link($checkpoint)){
        if(is_link($checkpoint)||!is_file($checkpoint)){$result['error']='Snapshot cleanup skipped: unsafe initial load checkpoint.';return;}
        $raw=@file_get_contents($checkpoint,false,null,0,1048577);
        $state=is_string($raw)&&strlen($raw)<=1048576?json_decode($raw,true):null;
        if(!is_array($state)||empty($state['xmlPath'])||(isset($state['environment'])&&$state['environment']!==$environment)){
            $result['error']='Snapshot cleanup skipped: unreadable initial load checkpoint.';return;
        }
        foreach(['xmlPath','downloadPath','recordsPath','checklistPath'] as $key){
            $path=$state[$key]??null;if($path===null||$path==='')continue;
            if(!is_string($path)||dirname($path)!==$dir||!preg_match($pattern,basename($path),$m)){
                $result['error']='Snapshot cleanup skipped: invalid initial load checkpoint path.';return;
            }
            // Protect the whole snapshot family, including missing or unfinished spools.
            $protected[$m[1]]=true;
        }
    }
    $cutoff=time()-86400;$started=microtime(true);$visited=0;
    try{foreach(new DirectoryIterator($dir)as $file){
        if($file->isDot())continue;
        if(++$visited>10000||microtime(true)-$started>2){$result['truncated']=true;break;}
        if(!preg_match($pattern,$file->getFilename(),$m)||isset($protected[$m[1]])||$file->isLink()||!$file->isFile()||$file->getMTime()>=$cutoff)continue;
        $path=$file->getPathname();$fh=@fopen($path,'rb');if(!$fh)continue;
        try{
            if(!flock($fh,LOCK_EX|LOCK_NB))continue;
            clearstatcache(true,$path);$stat=fstat($fh);$current=@lstat($path);
            if(!is_array($stat)||!is_array($current)||($current['mode']&0170000)!==0100000||$current['dev']!==$stat['dev']||$current['ino']!==$stat['ino']||$current['mtime']>=$cutoff||$stat['mtime']>=$cutoff)continue;
            if(@unlink($path)){$result['removed']++;$result['freedBytes']+=(int)$stat['size'];}
            else $result['error']='Some retired FAA snapshot files could not be removed.';
        }finally{flock($fh,LOCK_UN);fclose($fh);}
    }}catch(Throwable){$result['error']='Some retired FAA snapshot files could not be cleaned.';}
}

function nmsCleanupTransientCaches(string $environment): array {
    $result=['removed'=>0,'freedBytes'=>0,'truncated'=>false,'completedAt'=>gmdate('Y-m-d\TH:i:s\Z')];
    nmsCleanupOrphanedSnapshots($environment,$result);
    $tmp=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR);$started=microtime(true);$visited=0;
    $rules=[['yulcaribe_metartaf','/^(?:metar|taf)_[A-Za-z0-9_-]+\.json$/D',0],['yulcaribe_wafs_png','/^[a-f0-9]{40}\.png$/D',1800],['yulcaribe_nms','/^adsb_\d{2}\.bin$/D',1800]];
    foreach($rules as[$name,$pattern,$ttl]){
        $dir=$tmp.DIRECTORY_SEPARATOR.$name;if(!is_dir($dir)||is_link($dir))continue;
        try{foreach(new DirectoryIterator($dir)as$file){
            if($file->isDot())continue;
            if(++$visited>10000||microtime(true)-$started>2){$result['truncated']=true;break 2;}
            if($file->isLink()||!$file->isFile()||!preg_match($pattern,$file->getFilename()))continue;
            if($ttl>0&&time()-$file->getMTime()<=$ttl)continue;
            $path=$file->getPathname();$fh=@fopen($path,'r+b');if(!$fh)continue;
            try{if(!flock($fh,LOCK_EX|LOCK_NB))continue;$stat=fstat($fh);$bytes=(int)($stat['size']??0);
                if($ttl>0&&time()-(int)($stat['mtime']??time())<=$ttl)continue;
                if($name==='yulcaribe_nms'){$done=$bytes>0&&ftruncate($fh,0);}else{$done=@unlink($path);}
                if($done){$result['removed']++;$result['freedBytes']+=$bytes;}
            }finally{flock($fh,LOCK_UN);fclose($fh);}
        }}catch(Throwable $e){nmsCronLog('WARNING cache cleanup: '.$e->getMessage());$result['error']='Some temporary files could not be cleaned.';}
        if($name==='yulcaribe_metartaf')@rmdir($dir);
    }
    return $result;
}

function nmsCronStatePath(string$environment):string{return ycNmsStatePath($environment);}
function nmsCronLogDir():string{return ycRuntimeDir('nms');}
function nmsCronCleanupLogs(int$days=3):void{ycRuntimeCleanup($days);}
function nmsCronCleanupLegacyLog(int$days=3):void{
    $path=dirname(__DIR__,2).'/nms_cron.log';
    if(!is_file($path)||is_link($path))return;
    $mtime=@filemtime($path);$cutoff=time()-max(1,$days)*86400;
    if($mtime!==false&&$mtime<$cutoff)@unlink($path);
}
function nmsCronLog(string$message):void{
    static$cleaned=false;
    if(!$cleaned){nmsCronCleanupLogs(3);nmsCronCleanupLegacyLog(3);$cleaned=true;}
    $level='INFO';$clean=trim($message);
    if(preg_match('/^(ERROR|WARNING|RECOVERED)\b:?\s*/',$clean,$m)){$level=$m[1];$clean=preg_replace('/^(ERROR|WARNING|RECOVERED)\b:?\s*/','',$clean)??$clean;}
    ycRuntimeLog('nms',$level,$clean);
    $line='['.gmdate('Y-m-d\TH:i:s\Z').'] '.$level.' '.$clean.PHP_EOL;
    fwrite(STDOUT,$line);fflush(STDOUT);
}

function nmsRecentIssueTimestamp(array $issue): int {
    $raw=(string)($issue['lastAt']??$issue['time']??'');
    $ts=$raw!==''?strtotime($raw):false;
    return $ts===false?0:$ts;
}
function nmsPruneRecentIssues(array $issues): array {
    $cutoff=time()-3*86400;$keep=[];
    foreach($issues as$issue){if(!is_array($issue))continue;if(nmsRecentIssueTimestamp($issue)<$cutoff)continue;$keep[]=$issue;}
    usort($keep,fn(array$a,array$b):int=>nmsRecentIssueTimestamp($b)<=>nmsRecentIssueTimestamp($a));
    return array_slice($keep,0,300);
}
function nmsStateIssues(array $state): array {
    $issues=[];$now=gmdate('Y-m-d\TH:i:s\Z');
    $error=trim((string)($state['error']??''));
    if(($state['ok']??null)===false&&$error!==''&&empty($state['rateLimitedLocally']))$issues[]=['type'=>'error','severity'=>'error','summary'=>$error,'details'=>['mode'=>$state['mode']??null,'phase'=>$state['phase']??null,'requestId'=>$state['requestId']??null]];
    $skipped=(int)($state['skipped']??0);
    if($skipped>0)$issues[]=['type'=>'skipped','severity'=>'warning','summary'=>$skipped.' NOTAM(s) skipped in the cron run.','details'=>['count'=>$skipped,'mode'=>$state['mode']??null]];
    $geometry=(int)($state['geometryWarnings']??0);
    if($geometry>0){$ids=[];foreach((array)($state['geometryIssues']??[])as$item){if(!is_array($item))continue;$id=trim((string)($item['ident']??$item['nmsId']??''));if($id!==''&&count($ids)<10)$ids[]=$id;}$issues[]=['type'=>'geometry','severity'=>'warning','summary'=>$geometry.' geometry warning(s) in the cron run.','details'=>['count'=>$geometry,'ids'=>$ids]];}
    $diagError=trim((string)($state['geometryDiagnostics']['error']??''));
    if($diagError!=='')$issues[]=['type'=>'geometry-diagnostics','severity'=>'warning','summary'=>$diagError,'details'=>[]];
    if(($state['referenceIndex']['status']??null)==='error'&&!empty($state['referenceIndex']['error']))$issues[]=['type'=>'reference-index','severity'=>'error','summary'=>$state['referenceIndex']['error'],'details'=>[]];
    if(($state['mapping']['status']??null)==='error'&&!empty($state['mapping']['error']))$issues[]=['type'=>'mapping','severity'=>'error','summary'=>$state['mapping']['error'],'details'=>[]];
    foreach($issues as&$issue){$issue['firstAt']=$now;$issue['lastAt']=$now;$issue['occurrences']=1;$issue['lastRunId']=$state['runId']??null;$basis=[$issue['type'],$issue['summary'],$issue['details']];$issue['fingerprint']=hash('sha256',json_encode($basis,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)?:serialize($basis));}unset($issue);
    return$issues;
}
function nmsMergeRecentIssues(array $old,array $new): array {
    $merged=nmsPruneRecentIssues($old);
    foreach($new as$issue){$found=false;foreach($merged as&$existing){if(($existing['fingerprint']??'')!==($issue['fingerprint']??''))continue;$existing['lastAt']=$issue['lastAt'];$existing['occurrences']=(int)($existing['occurrences']??1)+1;$existing['lastRunId']=$issue['lastRunId']??null;$found=true;break;}unset($existing);if(!$found)$merged[]=$issue;}
    usort($merged,fn(array$a,array$b):int=>nmsRecentIssueTimestamp($b)<=>nmsRecentIssueTimestamp($a));
    return array_slice($merged,0,300);
}
function nmsCronWriteState(string $environment,array $state): void {
    $path=nmsCronStatePath($environment);$old=ycReadNmsState($environment);
    if(is_array($old)&&(!is_array($state['geometryDiagnostics']??null)||isset($state['geometryDiagnostics']['error']))) {
        if(is_array($old['geometryDiagnostics']??null))$state['geometryDiagnostics']=$old['geometryDiagnostics'];
    }
    if(isset($GLOBALS['nmsCacheCleanup']))$state['cacheCleanup']=$GLOBALS['nmsCacheCleanup'];
    $state['runId']=$GLOBALS['nmsCronRunId']??null;
    $state['updatedAt']=gmdate('Y-m-d\TH:i:s\Z');
    if(!isset($state['requestId'])&&isset($GLOBALS['nmsRequestId']))$state['requestId']=$GLOBALS['nmsRequestId'];
    $state['recentIssues']=nmsMergeRecentIssues(is_array($old)?(array)($old['recentIssues']??[]):[],nmsStateIssues($state));
    if(!isset($state['referenceIndex'])&&is_array($old['referenceIndex']??null))$state['referenceIndex']=$old['referenceIndex'];
    if(!isset($state['mapping'])&&is_array($old['mapping']??null))$state['mapping']=$old['mapping'];
    ycRuntimeWriteJson($path,$state);
}
function nmsCronResultSummary(array$result):array{
    return[
        'ok'=>$result['ok']??null,'mode'=>$result['mode']??null,'environment'=>$result['environment']??null,
        'received'=>$result['received']??null,'processed'=>$result['processed']??null,'skipped'=>$result['skipped']??null,
        'geometryWarnings'=>$result['geometryWarnings']??null,'unresolvedGeometry'=>$result['geometryDiagnostics']['unresolvedCount']??null,
        'rawArchiveFailures'=>$result['rawArchiveFailures']??null,'syncThrough'=>$result['syncThrough']??null,
        'needsFullLoad'=>$result['needsFullLoad']??null,'rateLimitedLocally'=>$result['rateLimitedLocally']??null,
        'error'=>$result['error']??$result['detail']??null,
    ];
}

function nmsCronFullLoad(string $environment,string $mode='initial-load',int $maxRuntimeSeconds=900):array{
    $started=microtime(true);$rounds=0;$last=[];
    while(microtime(true)-$started<$maxRuntimeSeconds){
        $rounds++;$last=nmsRunFullLoadSlice(500,10);
        if(!($last['ok']??false)||!empty($last['complete'])||!empty($last['pausedForNextCron']))return ['rounds'=>$rounds]+$last;
        nmsCronWriteState($environment,[
            'ok'=>null,'mode'=>$mode,'phase'=>$last['phase']??'import','running'=>true,'complete'=>false,
            'processed'=>(int)($last['processed']??0),'skipped'=>(int)($last['skipped']??0),
            'expected'=>$last['expected']??null,'declaredExpected'=>$last['declaredExpected']??null,
            'progressPercent'=>$last['progressPercent']??null,'format'=>$last['format']??null,'rounds'=>$rounds
        ]);
        usleep(100000);
    }
    return ['ok'=>true,'complete'=>false,'pausedForNextCron'=>true,'environment'=>$environment,'rounds'=>$rounds,
        'phase'=>$last['phase']??'import','processed'=>(int)($last['processed']??0),'skipped'=>(int)($last['skipped']??0),
        'expected'=>$last['expected']??null,'progressPercent'=>$last['progressPercent']??null,'format'=>$last['format']??null];
}

$GLOBALS['nmsCronRunId']=gmdate('Ymd\THis\Z').'-'.getmypid();
$cfg=nmsPrivateConfig();$environment=$cfg['env'];$lockPath=nmsCacheDir().DIRECTORY_SEPARATOR.'cron_'.$environment.'.lock';
$lock=@fopen($lockPath,'c+');
if(!$lock){try{nmsCronWriteState($environment,['ok'=>false,'mode'=>'exception','running'=>false,'error'=>'NMS cron lock could not be opened.']);}catch(Throwable){}nmsCronLog('ERROR: NMS cron lock could not be opened.');exit(1);}
if(!flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);exit(0);}
$pdo=null;$mode='blocked';
try{
    if($environment!=='production')throw new RuntimeException('Automatic NMS cron is enabled only for production.');
    ycRuntimeMigrateLegacy();
    ycRemoveRetiredNotamCache();
    $GLOBALS['nmsCacheCleanup']=nmsCleanupTransientCaches($environment);
    $pdo=nmsDb();$sync=nmsSyncState($pdo,$environment);
    // Initialize before replacing the legacy cron heartbeat; preserve recent failed bulk attempts.
    nmsInitPullGuard($pdo,$environment,$sync);
    $check=$pdo->prepare("SELECT 1 FROM notams WHERE source='FAA_NMS' AND environment=:environment LIMIT 1");
    $check->execute(['environment'=>$environment]);$hasRows=$check->fetchColumn()!==false;
    $checkpoint=nmsFullReadProgress($environment);
    if(!$hasRows&&is_array($checkpoint)&&(int)($checkpoint['processed']??0)>0&&!in_array($checkpoint['phase']??'',['invalid','verification-failed'],true)){
        $checkpoint['phase']='downloaded';$checkpoint['processed']=0;$checkpoint['byteOffset']=0;$checkpoint['startedAt']=gmdate('Y-m-d\TH:i:s\Z');
        nmsFullWriteProgress($environment,$checkpoint);
    }
    if($checkpoint!==null||!$hasRows||empty($sync['last_full_load'])){
        $mode=empty($sync['last_full_load'])?'initial-load':'recovery-full-load';
        nmsCronWriteState($environment,['ok'=>null,'mode'=>$mode,'phase'=>$checkpoint['phase']??'initial-download','running'=>true,'complete'=>false,
            'processed'=>(int)($checkpoint['processed']??0),'expected'=>$checkpoint['expected']??null,'format'=>$checkpoint['format']??null,'skipped'=>0]);
        $result=nmsCronFullLoad($environment,$mode);
    }else{
        $mode='delta';nmsCronWriteState($environment,['ok'=>null,'mode'=>$mode,'phase'=>'delta','running'=>true]);
        $result=nmsRunDeltaSync();
        if(!empty($result['needsFullLoad'])){
            $mode='recovery-full-load';
            nmsCronWriteState($environment,['ok'=>null,'mode'=>$mode,'phase'=>'initial-download','running'=>true,'complete'=>false]);
            $result=nmsCronFullLoad($environment,$mode);
        }
    }
    $waiting=!empty($result['rateLimitedLocally']);$ok=($result['ok']??false)===true;
    $error=null;
    if(!$ok&&!$waiting){
        $error=nmsSafeError((string)($result['detail']??$result['error']??'NOTAM sync failed.'));
        nmsStoreSyncError($pdo,$environment,$error);
    }
    $limits=nmsPullLimits($environment);$checkpoint=nmsFullReadProgress($environment);
    $final=[
        'ok'=>$waiting?null:$ok,'mode'=>$mode,'phase'=>$result['phase']??($mode==='delta'?'delta':($checkpoint['phase']??'initial-download')),
        'running'=>false,'complete'=>$result['complete']??null,'processed'=>$result['processed']??null,'received'=>$result['received']??null,
        'batchProcessed'=>$result['batchProcessed']??$result['catchup']['processed']??($mode==='delta'?($result['processed']??null):null),
        'skipped'=>$result['skipped']??0,'expected'=>$result['expected']??$checkpoint['expected']??null,'declaredExpected'=>$result['declaredExpected']??$checkpoint['declaredExpected']??null,
        'format'=>$result['format']??$checkpoint['format']??null,'progressPercent'=>$result['progressPercent']??null,
        'pausedForNextCron'=>!empty($result['pausedForNextCron']),'rateLimitedLocally'=>$waiting,
        'retryAt'=>$result['retryAt']??(isset($result['retryAfterSeconds'])?gmdate('Y-m-d\TH:i:s\Z',time()+max(1,(int)$result['retryAfterSeconds'])):null),
        'retryAfterSeconds'=>$result['retryAfterSeconds']??null,'waitKind'=>$result['waitKind']??null,'message'=>$waiting?($result['error']??'Waiting for FAA request limit.'):null,
        'lastBulkAttemptAt'=>$limits['lastBulkAt']>0?gmdate('Y-m-d\TH:i:s\Z',$limits['lastBulkAt']):null,
        'nextBulkAllowedAt'=>$limits['lastBulkAt']>0?gmdate('Y-m-d\TH:i:s\Z',$limits['lastBulkAt']+86400):null,
        'lastDataAttemptAt'=>$limits['lastDataAt']>0?gmdate('Y-m-d\TH:i:s\Z',$limits['lastDataAt']):null,
        'requestId'=>$result['requestId']??$result['catchup']['requestId']??$GLOBALS['nmsRequestId']??$checkpoint['requestId']??null,
        'syncThrough'=>$result['syncThrough']??$result['catchup']['syncThrough']??null,
        'olderReplayed'=>$result['olderReplayed']??0,'rawArchiveFailures'=>$result['rawArchiveFailures']??0,
        'geometryWarnings'=>$result['geometryWarnings']??$result['catchup']['geometryWarnings']??0,
        'geometryIssues'=>$result['geometryIssues']??$result['catchup']['geometryIssues']??[],
        'geometryDiagnostics'=>$result['geometryDiagnostics']??$result['catchup']['geometryDiagnostics']??null,
        'referenceResolution'=>$result['referenceResolution']??$result['catchup']['referenceResolution']??null,
        'checklistVerification'=>$result['checklistVerification']??$checkpoint['verification']??null,'error'=>$error
    ];
    if($ok&&(!array_key_exists('complete',$result)||$result['complete']===true)){
        try{$result['retentionCleanup']=nmsCleanupOldNotams($pdo,$environment,3,false);}catch(Throwable $e){$final['maintenanceWarning']='NOTAM retention cleanup failed: '.nmsSafeError($e->getMessage());}
    }
    // Build the reference timeline once per committed sync, before announcing completion.
    if($ok&&(!array_key_exists('complete',$result)||$result['complete']===true)){
        try{$final['referenceIndex']=notamBuildPreparedIndex($pdo);}
        catch(Throwable $e){
            $message=nmsSafeError($e->getMessage());
            $final['referenceIndex']=['status'=>'error','attemptedAt'=>gmdate('c'),'error'=>$message];
            try{nmsCronLog('WARNING: NOTAM reference index: '.$message);}catch(Throwable){error_log('[notam-index] '.$message);}
        }
    }
    // Prepare a bounded batch after the existing FAA sync and reference index.
    // Publish BUILDING before any derived writes; only a completed, matching revision is served.
    if(($ok&&(!array_key_exists('complete',$result)||$result['complete']===true))||($waiting&&$mode==='delta'&&$checkpoint===null)){
        $mappingSync=nmsSyncState($pdo,$environment);
        if(!empty($mappingSync['last_full_load'])){
            $previousMapping=ycReadNmsState($environment)['mapping']??[];
            $building=is_array($previousMapping)?$previousMapping:[];
            unset($building['error']);
            $building['status']='building';$building['algorithm']=YC_NOTAM_MAP_ALGORITHM;
            $running=['ok'=>null,'mode'=>$mode,'phase'=>'mapping','running'=>true,'complete'=>$final['complete'],'mapping'=>$building];
            if(isset($final['referenceIndex']))$running['referenceIndex']=$final['referenceIndex'];
            try{
                nmsCronWriteState($environment,$running);
                $final['mapping']=notamMapBuild($pdo,$mappingSync);
            }catch(Throwable $e){
                $message=nmsSafeError($e->getMessage());
                $final['mapping']=['status'=>'error','algorithm'=>YC_NOTAM_MAP_ALGORITHM,'attemptedAt'=>gmdate('c'),'error'=>$message];
            }
        }
    }
    nmsCronWriteState($environment,$final);
    nmsCronLog('Result: '.json_encode(nmsCronResultSummary($result),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    exit($ok||$waiting?0:1);
}catch(Throwable $e){
    $message=nmsSafeError($e->getMessage());
    if($pdo instanceof PDO)try{if($pdo->inTransaction())$pdo->rollBack();nmsStoreSyncError($pdo,$environment,$message);}catch(Throwable){}
    $result=['ok'=>false,'mode'=>$mode==='blocked'?'blocked':'exception','environment'=>$environment,'running'=>false,'error'=>$message,'requestId'=>$GLOBALS['nmsRequestId']??null];
    try{nmsCronWriteState($environment,$result);}catch(Throwable){}
    nmsCronLog('ERROR: '.json_encode(nmsCronResultSummary($result),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));exit(1);
}finally{flock($lock,LOCK_UN);fclose($lock);}
