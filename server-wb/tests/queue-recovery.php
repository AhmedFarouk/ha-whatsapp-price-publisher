<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
use App\Models\{Bridge,Store};
use App\Services\Prices;
$db=new PDO('sqlite::memory:');
$db->sqliteCreateFunction('JSON_UNQUOTE',fn($v)=>$v,1);
$db->sqliteCreateFunction('UTC_TIMESTAMP',fn()=>gmdate('Y-m-d H:i:s'),0);
$db->exec("CREATE TABLE ha_bridge(id INTEGER,enabled INTEGER,safety_stop INTEGER);
INSERT INTO ha_bridge VALUES(7,1,0);
CREATE TABLE ha_delivery(id INTEGER PRIMARY KEY,owner_id INTEGER,destination TEXT,message TEXT,kind TEXT,status TEXT DEFAULT 'pending',detail TEXT,created_at TEXT);");
$b=new Bridge(new Store($db,7));
$c=Prices::defaults();
$c['enabled']=true;
$c['destinations']=[['id'=>str_repeat('a',32),'name'=>'Test','type'=>'channel','target'=>'https://whatsapp.com/channel/test']];
$c['template']='{{/metals/gold/prices/average_buy}}';
function pollNow(int $v,bool $changed=false,string $state='live'):void{
 global $b,$c;
 $b->auto($c,['/metals/gold/prices/average_buy'=>$v,'/metals/gold/metric_details/average_buy/freshness_state'=>$state],$changed);
}
function pending(array $expected,string $test):void{
 global $db;
 $got=$db->query("SELECT message FROM ha_delivery WHERE owner_id=7 AND status='pending'")->fetchAll(PDO::FETCH_COLUMN);
 if($got!==$expected)throw new LogicException($test.json_encode($got));
 echo "PASS $test\n";
}
pollNow(10,true);
pending(['10'],'initial change');
$db->exec("UPDATE ha_delivery SET status='failed',detail='[FIND_DESTINATION] timeout'");
pollNow(10,false,'stale');pending([],'no stale retry');
pollNow(10);pending(['10'],'fresh retry before click');
$db->exec("UPDATE ha_delivery SET status='unknown' WHERE status='pending'");
pollNow(10,true);pending([],'no replay after unknown');
pollNow(11);pending(['11'],'new value despite unknown');
pollNow(12,false,'stale');pending(['11'],'retain during outage');
pollNow(12);pending(['12'],'coalesce after recovery');
pollNow(10);pending([],'cancel pending return to uncertain price');
$db->exec("UPDATE ha_bridge SET enabled=0");
pollNow(13,true);pending([],'respect manual stop');
