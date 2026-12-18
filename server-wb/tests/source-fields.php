<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
use App\Services\Prices as P;
function checkSource(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$c=P::defaults();
checkSource($c['url']===''&&$c['template']===''&&!$c['watch'],'no preset price provider');
$c['url']='https://example.org/feed';
$c['template']='{{/items/0/name}} — {{/items/0/value}} {{/items/0/unit}}';
$c['cards']=[['value'=>'/items/0/value','name'=>'/items/0/name','unit'=>'/items/0/unit','title'=>'']];
$c['monitorAll']=true;
$f=P::flatten(['items'=>[['name'=>'نحاس','unit'=>'طن','value'=>23.45,'freshness_state'=>'live']]]);
checkSource(P::validate($c)['cards']===$c['cards'],'card paths persist');
checkSource(P::render($c['template'],$f)==='نحاس — 23.45 طن','dynamic name, value and unit');
checkSource(P::publishable($c,$f),'valid alternative source');
[$base]=P::compare($f,null,$c);$f['/items/0/value']=24;
checkSource(P::compare($f,$base,$c)[1],'arbitrary numeric path monitored');
$f['/items/0/freshness_state']='stale';
checkSource(!P::publishable($c,$f),'parent stale blocks publish');
unset($f['/items/0/value']);checkSource(!P::publishable($c,$f),'missing value blocked');
$c['cards'][0]['value']='bad';try{P::validate($c);throw new RuntimeException('invalid path accepted');}catch(InvalidArgumentException){echo "PASS invalid path rejected\n";}
