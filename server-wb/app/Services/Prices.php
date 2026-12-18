<?php
declare(strict_types=1);
namespace App\Services;
final class Prices {
 public static function defaults(): array {
  return ['url'=>'','interval'=>60,'enabled'=>true,'monitorAll'=>false,'watch'=>[],'cards'=>null,'template'=>'','first'=>false,'nullChanges'=>false,'destinations'=>[],'minSeconds'=>300,'dailyLimit'=>48,'minChangePercent'=>0.0,'allowDegraded'=>false];
 }
 private static function cards(mixed $cards): ?array {
  if($cards===null)return null;
  if(!is_array($cards)||!array_is_list($cards)||count($cards)>24)throw new \InvalidArgumentException('اختر حتى 24 بطاقة');
  $out=[];
  foreach($cards as $row){
   if(!is_array($row))throw new \InvalidArgumentException('بطاقة غير صالحة');
   $item=[];
   foreach(['value','name','unit'] as $key){
    $v=$row[$key]??'';
    if(!is_string($v)||strlen($v)>512||($v===''?$key==='value':(!str_starts_with($v,'/')||preg_match('/[\x00-\x1f]/',$v))))throw new \InvalidArgumentException('اختر مسارًا صالحًا من المصدر');
    $item[$key]=$v;
   }
   $title=$row['title']??'';
   if(!is_string($title)||strlen($title)>240||preg_match('/[{}\r\n]/',$title))throw new \InvalidArgumentException('اسم بطاقة غير صالح');
   $item['title']=trim($title);
   $out[]=$item;
  }
  return $out;
 }
 public static function fieldInfo(string $path,array $fields): array {
  $i=strrpos($path,'/');$leaf=substr($path,$i+1);$parent=substr($path,0,$i);
  $root=substr($parent,0,(int)strrpos($parent,'/'));
  $label=$fields['/labels/'.$leaf]??$fields[$parent.'/label']??strtr($leaf,['~1'=>'/','~0'=>'~']);
  $state=$fields[$root.'/metric_details/'.$leaf.'/freshness_state']??null;
  $scope=$parent;
  while($state===null){
   $state=$fields[$scope.'/freshness_state']??null;
   if($scope==='')break;
   $scope=substr($scope,0,(int)strrpos($scope,'/'));
  }
  return [(string)$label,$state];
 }
 public static function host(string $url): string { $p=parse_url($url); if(strlen($url)>2048||!is_array($p)||($p['scheme']??'')!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||($p['port']??443)!==443||!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/iD',$p['host'])) throw new \InvalidArgumentException('استخدم رابط HTTPS عامًا صالحًا'); return strtolower($p['host']); }
 public static function publicIp(string $ip): bool { return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false && (!defined('FILTER_FLAG_GLOBAL_RANGE')||filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)!==false) && !preg_match('/^(100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|169\.254\.|192\.0\.0\.|198\.(18|19)\.|22[4-9]\.|23[0-9]\.)/',$ip); }
 public static function fetch(string $url): array { $host=self::host($url); $ips=gethostbynamel($host); if(!$ips) throw new \RuntimeException('تعذر الوصول إلى مصدر الأسعار'); foreach($ips as $ip) if(!self::publicIp($ip)) throw new \InvalidArgumentException('عنوان API غير مسموح'); if(!function_exists('curl_init')) throw new \RuntimeException('امتداد PHP cURL مطلوب'); $ch=curl_init($url); $body=''; curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_RESOLVE=>[$host.':443:'.$ips[0]],CURLOPT_PROXY=>'',CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_WRITEFUNCTION=>function($c,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>524288)return 0;$body.=$chunk;return strlen($chunk);}]); $ok=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch); if($ok===false||$status<200||$status>=300)throw new \RuntimeException('تعذر جلب API (HTTP '.$status.')'); $d=json_decode($body,true,32,JSON_THROW_ON_ERROR); if(!is_array($d)||($d['ok']??true)===false)throw new \RuntimeException('استجابة API غير صالحة'); $f=self::flatten($d); if(!$f)throw new \RuntimeException('لا توجد قيم في API'); return $f; }
 public static function flatten(array $d,string $prefix='',int $depth=0): array { if($depth>20)throw new \RuntimeException('JSON عميق جدًا'); $out=[];foreach($d as $k=>$v){$p=$prefix.'/'.str_replace(['~','/'],['~0','~1'],(string)$k); if(is_array($v))$out+=self::flatten($v,$p,$depth+1);else $out[$p]=$v;if(count($out)>3000)throw new \RuntimeException('عدد الحقول كبير جدًا');}return $out; }
 private static function watchValue(string $key, mixed $value,bool $automatic=true): bool {
  if(!$automatic)return is_numeric($value)&&is_finite((float)$value);
  if(preg_match('~(?:^|/)(?:contributors|purity|api_version)(?:/|$)~i',$key))return false;
  if(preg_match('~(?:^|/)(?:time|date|timestamp|updated|generated|fetched|created|as_of|server_time|poll_seconds|price_revision|data_revision|refresh)(?:[_-][^/]+)?(?:/|$)~i',$key))return false;
  return is_int($value)||is_float($value)||(is_string($value)&&is_numeric($value));
 }
 public static function compare(array $f,?array $old,array $c): array {
  $keys=$c['monitorAll']?array_unique(array_merge(array_keys($f),array_keys($old??[]))):$c['watch'];
  $next=[];$changed=[];$threshold=(float)($c['minChangePercent']??0);
  foreach($keys as $k){$v=$f[$k]??null;$previous=$old[$k]??null;
   if(!self::watchValue($k,$v,$c['monitorAll'])&&!self::watchValue($k,$previous,$c['monitorAll']))continue;
   if(!self::watchValue($k,$v,$c['monitorAll']))$v=null;$has=array_key_exists($k,$old??[]);
   if($v===null&&!$c['nullChanges']){if($has)$next[$k]=$previous;continue;}
   $next[$k]=$v;
   if($old===null)continue;
   if($has&&$v!==null&&$previous!==null){
    if((float)$v===(float)$previous)continue;
    if($threshold>0&&abs((float)$previous)>0&&abs((float)$v-(float)$previous)/abs((float)$previous)*100<$threshold){$next[$k]=$previous;continue;}
   }elseif($has&&$v===$previous)continue;
   $changed[]=$k;
  }
  return [$next,$old===null?($c['first']&&count($next)>0):count($changed)>0,$changed];
 }
 public static function render(string $template,array $f): string {return preg_replace_callback('/\{\{\s*(\/[^{}|\r\n]+?)\s*(?:\|round:([0-6]))?\s*\}\}/u',static function($m)use($f){$v=$f[trim($m[1])]??null;if(isset($m[2])&&is_numeric($v))return number_format((float)$v,(int)$m[2],'.','');return $v===null?'غير متاح':(is_bool($v)?($v?'نعم':'لا'):(string)$v);},$template)??$template;}
 /** Explain the first rejected template value without exposing source URLs or raw payloads. */
 public static function publicationIssue(array $c,array $f): ?string {
  if(($f['/ok']??true)===false)return 'مصدر الأسعار أعاد حالة غير ناجحة';
  preg_match_all('/\{\{\s*(\/[^{}|\r\n]+?)(?:\|round:[0-6])?\s*\}\}/u',$c['template'],$matches);
  if(trim($c['template'])==='')return 'اختر الحقول وأنشئ قالب الرسالة أولًا';
  foreach($matches[1] as $key){
   $key=trim($key);[$label,$state]=self::fieldInfo($key,$f);
   $isPrice=str_contains($key,'/prices/')||preg_match('~/(?:buy|sell|mid|price|rate|amount)$~iD',$key)||in_array($key,array_column($c['cards']??[],'value'),true)||in_array($key,$c['watch']??[],true);
   if(!isset($f[$key]))return $label.': القيمة غير متاحة';
   if($isPrice&&(!is_numeric($f[$key])||!is_finite((float)$f[$key])||(float)$f[$key]<=0))return $label.': قيمة سعر غير صالحة';
   if($state!==null&&$state!=='live'&&!($state==='degraded'&&($c['allowDegraded']??false)))return $label.': '.match($state){'degraded'=>'البيانات متأخرة جزئيًا؛ النشر غير مسموح حسب الإعدادات','stale'=>'البيانات قديمة','offline'=>'البيانات غير متاحة حاليًا',default=>'حالة حداثة البيانات غير معتمدة'};
  }return null;
 }
 /** Production price publication continues to enforce exactly the configured policy. */
 public static function publishable(array $c,array $f): bool {return self::publicationIssue($c,$f)===null;}
 /** Explicit tests can diagnose the transport independently, never publish rejected prices. */
 public static function testPayload(array $c,?array $f): array {
  $issue=$f===null?'تعذر جلب الأسعار من المصدر':self::publicationIssue($c,$f);
  if($issue===null)return ['mode'=>'prices','message'=>self::render($c['template'],$f),'notice'=>'تم تجهيز اختبار بأحدث قراءة صالحة حسب إعدادات النشر.'];
  return ['mode'=>'connection','message'=>"رسالة اختبار اتصال من HA WhatsApp Price Publisher.\nهذه الرسالة لا تتضمن أسعار السوق ولا تُعد تحديثًا للأسعار.",'notice'=>'اختبار اتصال فقط دون أسعار: '.$issue.'؛ سياسة النشر التلقائي لم تتغير.'];
 }
 /** Exercise the actual comparator without changing the stored baseline or sending anything. */
 public static function testDelivery(array $c, array $f): array {
  [$base]=self::compare($f,null,$c);
  if(!$base) return ['changed'=>false,'would_prepare'=>false,'reason'=>'لا توجد قيم قابلة للمراقبة؛ اختر الحقول واجلب الأسعار','fields'=>[],'message'=>self::render($c['template'],$f),'destinations'=>count($c['destinations'])];
  $key=array_key_first($base); $simulated=$base; unset($simulated[$key]);
  [, $changed, $fields]=self::compare($f,$simulated,$c);
  $reason=!$c['enabled']?'المراقبة متوقفة':(!$c['destinations']?'لا توجد وجهات محفوظة':($changed?'نجح اكتشاف تغير افتراضي وتجهيز النص؛ لم يتم الإرسال':'لم يكتشف تغير'));
  return ['changed'=>$changed,'would_prepare'=>$changed&&$c['enabled']&&count($c['destinations'])>0,'reason'=>$reason,'fields'=>$fields,'message'=>self::render($c['template'],$f),'destinations'=>count($c['destinations'])];
 }
 public static function validate(array $a): array { $d=self::defaults(); $url=(string)($a['url']??'');if($url!=='')self::host($url);$interval=filter_var($a['interval']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>60,'max_range'=>86400]]);if($interval===false)throw new \InvalidArgumentException('الفترة من 60 إلى 86400 ثانية');$template=$a['template']??null;if(!is_string($template)||strlen($template)>12000)throw new \InvalidArgumentException('نص الرسالة غير صالح');$watch=$a['watch']??[];if(!is_array($watch)||count($watch)>3000)throw new \InvalidArgumentException('حقول غير صالحة');foreach($watch as $k)if(!is_string($k)||!str_starts_with($k,'/')||strlen($k)>512)throw new \InvalidArgumentException('حقل غير صالح');$ds=$a['destinations']??[];if(!is_array($ds)||count($ds)>20)throw new \InvalidArgumentException('حد الوجهات 20');$out=[];foreach($ds as $x){if(!is_array($x))throw new \InvalidArgumentException('وجهة غير صالحة');$id=(string)($x['id']??'');$name=trim((string)($x['name']??''));$type=$x['type']??'';$target=trim((string)($x['target']??''));if(!preg_match('/^[a-f0-9]{16,64}$/D',$id)||isset($out[$id])||$name===''||strlen($name)>200||!in_array($type,['chat','group','channel'],true))throw new \InvalidArgumentException('بيانات الوجهة غير صالحة');if($type==='chat'&&!preg_match('/^[1-9][0-9]{6,14}$/D',$target))throw new \InvalidArgumentException('رقم الهاتف الدولي دون +');if($type!=='chat'&&!preg_match($type==='group'?'~^https://chat\.whatsapp\.com/[A-Za-z0-9_-]+/?$~D':'~^https://(?:www\.)?whatsapp\.com/channel/[A-Za-z0-9_-]+/?$~D',$target))throw new \InvalidArgumentException('رابط واتساب غير صالح');$target=rtrim($target,'/');if($type==='channel')$target=str_replace('https://www.whatsapp.com/','https://whatsapp.com/',$target);foreach($out as $existing)if($existing['type']===$type&&$existing['target']===$target)throw new \InvalidArgumentException('رابط أو رقم الوجهة مكرر');$out[$id]=compact('id','name','type','target');}return ['cards'=>self::cards($a['cards']??null),'url'=>$url,'interval'=>$interval,'template'=>$template,'watch'=>array_values(array_unique($watch)),'destinations'=>array_values($out),'enabled'=>(bool)($a['enabled']??false),'first'=>(bool)($a['first']??false),'nullChanges'=>(bool)($a['nullChanges']??false),'monitorAll'=>(bool)($a['monitorAll']??false),'minSeconds'=>max(60,min(86400,(int)($a['minSeconds']??300))),'dailyLimit'=>max(1,min(200,(int)($a['dailyLimit']??48))),'minChangePercent'=>max(0,min(100,(float)($a['minChangePercent']??0))),'allowDegraded'=>(bool)($a['allowDegraded']??false)]; }
}
