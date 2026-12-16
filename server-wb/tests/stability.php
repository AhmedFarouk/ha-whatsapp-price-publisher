<?php
require dirname(__DIR__).'/bootstrap.php';
use App\Services\Prices as P;
use App\Models\Bridge;
function verify($ok,$name){if(!$ok)throw new RuntimeException($name);echo "PASS $name\n";}
$c=P::defaults();$c['template']='{{/metals/gold/prices/average_sell|round:2}}';
$key='/metals/gold/prices/average_sell';
verify(!P::publishable($c,[$key=>'not available']),'non-numeric price is rejected');
verify(!P::publishable($c,[$key=>0]),'zero price is rejected');
verify(!P::publishable($c,[$key=>-10]),'negative price is rejected');
verify(!P::publishable($c,[$key=>INF]),'nonfinite price is rejected');
verify(P::publishable($c,[$key=>'5772.90']),'numeric price string accepted');
verify(!P::publishable($c,[$key=>5772,'/ok'=>false]),'upstream error cannot be published');
verify(!P::publishable($c,[$key=>5772,'/metals/gold/freshness_state'=>'offline']),'offline data blocked');
verify(Bridge::snapshotCurrent(['checked_at'=>time()-61,'error_text'=>null,'snapshot'=>[$key=>5772]],$c),'recent snapshot accepted');
verify(!Bridge::snapshotCurrent(['checked_at'=>time()-601,'error_text'=>null,'snapshot'=>[$key=>5772]],$c),'old snapshot rejected');
verify(!Bridge::snapshotCurrent(['checked_at'=>time(),'error_text'=>'fetch failed','snapshot'=>[$key=>5772]],$c),'failed last poll blocks send');
