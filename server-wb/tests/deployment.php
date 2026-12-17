<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
use App\Core\Bootstrap;
use App\Core\Schema;
use App\Models\Bridge;
function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
foreach([[],['DB_HOST'=>'localhost','DB_PORT'=>'','DB_DATABASE'=>'test','DB_USERNAME'=>'test','DB_PASSWORD'=>''],['DB_HOST'=>'localhost','DB_PORT'=>'65536','DB_DATABASE'=>'test','DB_USERNAME'=>'test','DB_PASSWORD'=>'']] as $env){
    try{Bootstrap::db($env);throw new LogicException('invalid environment accepted');}
    catch(RuntimeException $e){check(!$e instanceof PDOException,'invalid DB configuration rejected before connection');}
}
check(Schema::VERSION===4 && Bridge::PROTOCOL_VERSION===334 && Bridge::WEB_RELEASE==='3.3.7','release and schema constants');
$manifest=json_decode(file_get_contents(dirname(__DIR__).'/extension/manifest.json'),true,16,JSON_THROW_ON_ERROR);
check($manifest['version']===Bridge::WEB_RELEASE,'manifest release matches server');
check(str_contains(file_get_contents(dirname(__DIR__).'/extension/worker.js'),"'X-HA-Protocol':'".Bridge::PROTOCOL_VERSION."'"),'extension protocol matches server');
check(!file_exists(dirname(__DIR__).'/.env'),'deployment source does not contain credentials');
$downloadDir = dirname(__DIR__).'/downloads/';
if(is_file($downloadDir.Bridge::DESKTOP_DOWNLOAD))check(file_get_contents($downloadDir.Bridge::DESKTOP_DOWNLOAD, false, null, 0, 2) === 'MZ','Windows package is a PE executable');else echo "SKIP Windows executable not built\n";
check(file_get_contents($downloadDir.Bridge::EXTENSION_DOWNLOAD, false, null, 0, 4) === "PK\x03\x04",'extension package is a ZIP archive');
