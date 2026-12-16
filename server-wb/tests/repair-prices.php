<?php
require dirname(__DIR__).'/bootstrap.php';
use App\Services\Prices as P;
function verify($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$c=P::defaults();$c['monitorAll']=true;
$f=['/metals/gold/prices/average_sell'=>5772.905306,'/metals/gold/contributors'=>2,'/official_fx/mid'=>50];
[$base]=P::compare($f,null,$c);
[, $changed]=P::compare(array_replace($f,['/metals/gold/contributors'=>3]),$base,$c);
verify(!$changed,'source count must not trigger automatic publishing');
verify(P::render('{{/metals/gold/prices/average_sell|round:2}}',$f)==='5772.91','round filter');
$c['destinations']=[['id'=>str_repeat('a',24),'name'=>'Test','type'=>'channel','target'=>'']];
try{P::validate($c);$rejected=false;}catch(InvalidArgumentException){$rejected=true;}
verify($rejected,'channel requires matching official link');

$c=P::defaults();$c['template']='{{/metals/gold/prices/average_sell|round:2}}';
verify(P::publishable($c,$f),'formatted placeholder resolves to the real API key');
verify(!P::publishable($c,$f+['/metals/gold/freshness_state'=>'degraded']),'degraded is blocked by default');
$c['allowDegraded']=true;verify(P::publishable($c,$f+['/metals/gold/freshness_state'=>'degraded']),'degraded explicitly allowed');
verify(!P::publishable($c,$f+['/metals/gold/freshness_state'=>'stale']),'stale never allowed');
verify(!P::publishable($c,[]),'missing value blocks publishing');
$c['watch']=['/metals/gold/prices/average_sell'];$c['minChangePercent']=1;[$b]=P::compare($f,null,$c);[$b,$changed]=P::compare(array_replace($f,['/metals/gold/prices/average_sell'=>5800]),$b,$c);verify(!$changed&&$b['/metals/gold/prices/average_sell']===5772.905306,'threshold accumulates against accepted baseline');
[, $changed]=P::compare(array_replace($f,['/metals/gold/prices/average_sell'=>5900]),$b,$c);verify($changed,'large price change passes threshold');
$c['destinations']=[['id'=>str_repeat('b',24),'name'=>'Legacy','type'=>'web','target'=>'']];try{P::validate($c);$rejected=false;}catch(InvalidArgumentException){$rejected=true;}verify($rejected,'name-only legacy destinations cannot be saved for automatic sending');
