<?php
declare(strict_types=1);
namespace App\Core;
use PDO;
final class Bootstrap {
 /** Generate the installation secret once, without exposing it over HTTP. */
 public static function env(?string $path=null): array {
  $path ??= (getenv('HA_ENV_FILE') ?: dirname(__DIR__,2).'/.env');
  $read=static function() use($path): array {
   $raw=@file_get_contents($path);
   if($raw===false) throw new \RuntimeException('ملف .env غير متاح');
   $data=@parse_ini_string($raw,false,INI_SCANNER_RAW);
   if(!is_array($data)) throw new \RuntimeException('صيغة ملف .env غير صحيحة');
   return [$raw,$data];
  };
  $valid=static fn(array $data): bool => preg_match('/^[a-f0-9]{48}$/D',(string)($data['SETUP_KEY']??''))===1;
  [$raw,$data]=$read();
  if($valid($data)) return $data;
  // Stable lock file prevents concurrent requests from creating different keys.
  $lock=@fopen($path.'.lock','c');
  if($lock===false) throw new \RuntimeException('تعذر توليد مفتاح التهيئة: تحقق من صلاحية كتابة مجلد .env');
  $tmp=null;
  try {
   @chmod($path.'.lock',0600);
   if(!flock($lock,LOCK_EX)) throw new \RuntimeException('تعذر قفل إعدادات التهيئة');
   [$raw,$data]=$read();
   if($valid($data)) return $data;
   $key=bin2hex(random_bytes(24));
   $pattern='/^[ \t]*SETUP_KEY[ \t]*=[^\r\n]*/m';
   $updated=preg_replace($pattern,'SETUP_KEY='.$key,$raw,-1,$count);
   if($updated===null) throw new \RuntimeException('تعذر تحديث مفتاح التهيئة');
   if($count===0) $updated=$raw.(str_ends_with($raw,"\n")?'':"\n").'SETUP_KEY='.$key."\n";
   // Write privately, then replace atomically so readers never see partial credentials.
   $tmp=dirname($path).'/.env.tmp.'.bin2hex(random_bytes(12));
   $handle=@fopen($tmp,'xb');
   if($handle===false) throw new \RuntimeException('تعذر كتابة مفتاح التهيئة؛ راجع صلاحيات المجلد');
   try {
    if(!@chmod($tmp,0600)||fwrite($handle,$updated)!==strlen($updated)||!fflush($handle)) throw new \RuntimeException('تعذر حفظ مفتاح التهيئة بأمان');
    if(function_exists('fsync')&&!fsync($handle)) throw new \RuntimeException('تعذر مزامنة ملف التهيئة');
   } finally { fclose($handle); }
   if(!@rename($tmp,$path)) throw new \RuntimeException('تعذر تحديث ملف .env؛ راجع صلاحيات المجلد');
   $tmp=null;
   [, $data]=$read();
   if(!$valid($data)||!hash_equals($key,(string)$data['SETUP_KEY'])) throw new \RuntimeException('تعذر التحقق من مفتاح التهيئة المحفوظ');
   return $data;
  } finally {
   if($tmp!==null) @unlink($tmp);
   flock($lock,LOCK_UN);fclose($lock);
  }
 }
 public static function db(array $e): PDO { foreach(['DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','DB_PASSWORD'] as $key) if(!array_key_exists($key,$e)||($key!=='DB_PASSWORD'&&trim((string)$e[$key])==='')) throw new \RuntimeException('أكمل إعدادات اتصال قاعدة البيانات في ملف .env'); if(!ctype_digit((string)$e['DB_PORT'])||(int)$e['DB_PORT']<1||(int)$e['DB_PORT']>65535)throw new \RuntimeException('منفذ قاعدة البيانات غير صالح'); $p=new PDO('mysql:host='.$e['DB_HOST'].';port='.$e['DB_PORT'].';dbname='.$e['DB_DATABASE'].';charset=utf8mb4',$e['DB_USERNAME'],$e['DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]); $p->exec("SET time_zone = '+00:00'"); return $p; }
 public static function install(PDO $p): void { foreach(explode(';',file_get_contents(dirname(__DIR__,2).'/database/schema.sql')) as $s) if(trim($s)!=='') $p->exec($s); }
 public static function session(): void { ini_set('session.use_strict_mode','1'); session_name('HA_PRICE_V2'); session_set_cookie_params(['path'=>rtrim(dirname($_SERVER['SCRIPT_NAME']??'/index.php'),'/').'/','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Strict']); session_start(); $_SESSION['csrf']??=bin2hex(random_bytes(32)); }
 public static function json(array $a,int $status=200): never { http_response_code($status); header('Content-Type: application/json; charset=UTF-8'); echo json_encode($a,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR); exit; }
 public static function input(): array { $raw=file_get_contents('php://input',false,null,0,262145); if(strlen($raw)>262144) self::json(['error'=>'الطلب كبير'],413); if(!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json')) self::json(['error'=>'JSON required'],415); try {$a=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(\Throwable){self::json(['error'=>'JSON غير صالح'],400);} if(!is_array($a)) self::json(['error'=>'طلب غير صالح'],400); return $a; }
}
