<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
use App\Core\Bootstrap as B;
function verify(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
if(($argv[1]??'')==='worker'){echo B::env($argv[2])['SETUP_KEY'];exit;}
$dir=sys_get_temp_dir().'/.ha-env-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);$path=$dir.'/.env';
try{
 $base="APP_ENV=production\nDB_PASSWORD=\"test#[]+,\"\n";
 file_put_contents($path,$base."SETUP_KEY=\n");$a=B::env($path);$k=$a['SETUP_KEY'];
 verify(preg_match('/^[a-f0-9]{48}$/D',$k)===1,'generate random 48 hex characters');
 verify(file_get_contents($path)===$base.'SETUP_KEY='.$k."\n",'preserve settings and persist key');
 verify(B::env($path)['SETUP_KEY']===$k,'stable on later requests');
 if (PHP_OS_FAMILY !== 'Windows') verify((fileperms($path)&0777)===0600,'private permissions');
 file_put_contents($path,$base);$b=B::env($path);verify($b['SETUP_KEY']!==$k&&str_contains(file_get_contents($path),'SETUP_KEY='.$b['SETUP_KEY']),'missing key generated');
 file_put_contents($path,$base."SETUP_KEY=REPLACE_WITH_RANDOM_48_HEX_CHARACTERS\n");$c=B::env($path);verify($c['SETUP_KEY']!==$b['SETUP_KEY'],'placeholder replaced');
 file_put_contents($path,$base."SETUP_KEY=\n");$workers=[];
 for($i=0;$i<8;$i++){ $p=proc_open([PHP_BINARY,__FILE__,'worker',$path],[1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($p))throw new RuntimeException('process');$workers[]=[$p,$pipes]; }
 $keys=[];foreach($workers as [$p,$pipes]){$keys[]=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($p)!==0)throw new RuntimeException($error);}
 verify(count(array_unique($keys))===1&&$keys[0]===B::env($path)['SETUP_KEY'],'8 concurrent requests share one key');
 verify(count(glob($dir.'/.env.tmp.*'))===0,'no temporary files left');
}finally{foreach(glob($dir.'/.*') as $file){if(is_file($file))unlink($file);}rmdir($dir);}
