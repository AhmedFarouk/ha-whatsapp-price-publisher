<?php
declare(strict_types=1);
namespace App\Services { function gethostbynamel(string $host):false{return false;} }
namespace {
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
use App\Models\Bridge;use App\Models\Store;use App\Services\Prices;
final class FakeDb extends PDO {
 public array $config;public array $inserts=[];public bool $blocked=false;public bool $recent=false;
 public function __construct(){}
 public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs):PDOStatement|false {if($query!=='SELECT DATABASE()')throw new LogicException('unexpected query');$s=new FakeStatement($this,$query);$s->execute();return $s;}
 public function prepare(string $query,array $options=[]):PDOStatement|false{return new FakeStatement($this,$query);}
 public function lastInsertId(?string $name=null):string|false{return (string)count($this->inserts);}
}
final class FakeStatement extends PDOStatement {
 private mixed $value=false;
 public function __construct(private FakeDb $db,private string $sql){}
 public function execute(?array $params=null):bool {
  $p=$params??[];$q=$this->sql;
  if($q==='SELECT DATABASE()')$this->value='fixture';
  elseif(str_starts_with($q,'SELECT GET_LOCK')||str_starts_with($q,'SELECT RELEASE_LOCK'))$this->value=1;
  else {
   if(($p[0]??null)!==7)throw new LogicException('missing owner scope');
   if(str_starts_with($q,'SELECT * FROM ha_settings'))$this->value=['config'=>Store::enc($this->db->config),'snapshot'=>null,'baseline'=>null];
   elseif(str_starts_with($q,'SELECT id FROM ha_delivery'))$this->value=$this->db->blocked?41:false;
   elseif(str_starts_with($q,'SELECT safety_stop'))$this->value=0;
   elseif(str_starts_with($q,'SELECT COUNT(*)'))$this->value=0;
   elseif(str_starts_with($q,'SELECT 1 FROM ha_delivery'))$this->value=str_contains($q,"kind='test'")&&$this->db->recent?1:false;
   elseif(str_starts_with($q,'UPDATE ha_bridge SET enabled=1,safety_stop=0'))$this->value=0;
   elseif(str_starts_with($q,'SELECT status FROM ha_delivery'))$this->value=[];
   elseif(str_starts_with($q,'UPDATE ha_delivery SET status=\'unknown\''))$this->value=0;
   elseif(str_starts_with($q,'INSERT INTO ha_delivery')){$this->db->inserts[]=$p;$this->value=1;}
   else throw new LogicException('unexpected SQL');
  }return true;
 }
 public function fetchColumn(int $column=0):mixed{return $this->value;}
 public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return $this->value;}
 public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return $this->value;}
 public function closeCursor():bool{return true;}
}
function check(bool $condition,string $label):void{if(!$condition)throw new LogicException($label);echo "PASS $label\n";}
function rejects(callable $fn,string $fragment,string $label):void{try{$fn();}catch(RuntimeException $e){check(str_contains($e->getMessage(),$fragment),$label);return;}throw new LogicException($label);}
$db=new FakeDb();$db->config=Prices::defaults();$d=['id'=>str_repeat('a',32),'name'=>'Fixture','type'=>'chat','target'=>'201000000000'];$db->config['destinations']=[$d];$bridge=new Bridge(new Store($db,7));
$r=$bridge->manual(['id'=>$d['id'],'test'=>true]);check($r['testMode']==='connection'&&count($db->inserts)===1&&$db->inserts[0][3]==='test'&&str_contains($db->inserts[0][2],'لا تتضمن أسعار'),'dashboard test queues connection-only message when DNS fails');
$r=$bridge->freshTest(['id'=>$d['id'],'destination'=>$d]);check($r['testMode']==='connection'&&count($db->inserts)===2&&$db->inserts[1][3]==='test'&&str_contains($r['message'],'لا تتضمن أسعار'),'worker test leases connection-only message when DNS fails');
rejects(fn()=>$bridge->manual(['id'=>$d['id'],'message'=>'']),'فشل جلب','manual price send still blocked on upstream failure');
rejects(fn()=>$bridge->freshTest(['id'=>$d['id'],'destination'=>$d,'message'=>''],true),'فشل جلب','worker manual price send still blocked on upstream failure');
$db->recent=true;rejects(fn()=>$bridge->manual(['id'=>$d['id'],'test'=>true]),'20','test rate limit still enforced');$db->recent=false;
$db->blocked=true;$bridge->freshTest(['id'=>$d['id'],'destination'=>$d]);check(count($db->inserts)===3,'unknown result does not block new explicit test');
}
