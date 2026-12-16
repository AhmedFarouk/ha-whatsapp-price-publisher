<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
use App\Models\Bridge;
use App\Models\Store;
use App\Services\Prices;
final class ReviewDb extends PDO {
    public array $calls=[];
    public ?int $blocked=41;
    public int $stopped=0;
    public array $job=[];
    public array $config=[];
    public function __construct(){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new ReviewStatement($this,$query);}
}
final class ReviewStatement extends PDOStatement {
    private mixed $value=false;
    public function __construct(private ReviewDb $db,private string $sql){}
    public function execute(?array $params=null):bool{
        $this->db->calls[]=[$this->sql,$params];
        if(str_starts_with($this->sql,'SELECT id FROM ha_delivery')){
            if($params!==[7,str_repeat('a',32),'https://whatsapp.com/channel/test'])throw new LogicException('wrong account or destination scope');
            $this->value=$this->db->blocked??false;
        }elseif(str_starts_with($this->sql,'SELECT safety_stop')){
            if($params!==[7])throw new LogicException('wrong account');
            $this->value=$this->db->stopped;
        }elseif(str_starts_with($this->sql,'SELECT id,destination,message')){
            $this->value=$params===[7,41]?$this->db->job:false;
        }elseif(str_starts_with($this->sql,'SELECT * FROM ha_settings')){
            if($params!==[7])throw new LogicException('wrong settings account');
            $this->value=['config'=>Store::enc($this->db->config),'snapshot'=>null,'baseline'=>null];
        }else{throw new LogicException('unexpected SQL '.$this->sql);}
        return true;
    }
    public function fetchColumn(int $column=0):mixed{return $this->value;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{return $this->value;}
}
function check(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);echo "PASS $label\n";}
function rejects(callable $fn,string $class,string $text,string $label):void{
    try{$fn();}catch(Throwable $e){check($e instanceof $class && str_contains($e->getMessage(),$text),$label);return;}throw new LogicException($label);
}
$db=new ReviewDb();$bridge=new Bridge(new Store($db,7));$d=['id'=>str_repeat('a',32),'name'=>'Test','type'=>'channel','target'=>'https://www.whatsapp.com/channel/test/'];
$db->config=Prices::defaults();$db->config['destinations']=[$d];
$guard=new ReflectionMethod(Bridge::class,'assertSafe');
$eligible=new ReflectionMethod(Bridge::class,'eligibleDestination');
rejects(fn()=>$guard->invoke($bridge,array_replace($d,['target'=>'bad'])),InvalidArgumentException::class,'بيانات الوجهة غير صالحة','invalid destination has its own error');
rejects(fn()=>$guard->invoke($bridge,$d),RuntimeException::class,'#41','unknown result identifies exact blocking job');
check(!$eligible->invoke($bridge,$d),'unknown destination is still ineligible for automatic sends');
rejects(fn()=>$bridge->manual(['id'=>$d['id'],'test'=>true]),RuntimeException::class,'#41','dashboard test blocked before fetching upstream');
rejects(fn()=>$bridge->freshTest(['id'=>$d['id'],'destination'=>$d]),RuntimeException::class,'#41','worker test blocked before fetching upstream');
$db->blocked=null;$db->stopped=1;
rejects(fn()=>$guard->invoke($bridge,$d),RuntimeException::class,'توقف الأمان','account safety stop remains enforced');
$db->stopped=0;$guard->invoke($bridge,$d);check($eligible->invoke($bridge,$d),'valid unblocked destination remains eligible');
$db->job=['id'=>41,'destination'=>Store::enc($d),'message'=>'original message','detail'=>'original evidence','created_at'=>'2026-01-01 10:00:00'];
check($bridge->reviewDetails(41)['message']==='original message','review shows the actual original text');
rejects(fn()=>$bridge->reviewDetails(42),RuntimeException::class,'غير متاحة','foreign or unavailable task rejected');
