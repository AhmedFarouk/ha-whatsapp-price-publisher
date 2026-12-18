<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
use App\Services\Prices as P;
function verify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$c=P::defaults();$c['template']='{{/metals/gold/prices/average_sell|round:2}} {{/metals/silver/prices/average_sell}} {{/official_fx/mid}}';
$f=['/labels/average_sell'=>'الذهب','/labels/mid'=>'الدولار','/ok'=>true,'/metals/gold/prices/average_sell'=>5772.905306,'/metals/silver/prices/average_sell'=>74.754998,'/official_fx/mid'=>54.2566,'/metals/gold/metric_details/average_sell/freshness_state'=>'degraded','/metals/silver/metric_details/average_sell/freshness_state'=>'degraded','/official_fx/freshness_state'=>'live'];
verify(!P::publishable($c,$f),'original degraded snapshot remains blocked for automatic publication');
$t=P::testPayload($c,$f);
verify($t['mode']==='connection' && str_contains($t['message'],'لا تتضمن أسعار') && !str_contains($t['message'],'5772'),'degraded snapshot permits connection-only test without price');
verify(str_contains($t['notice'],'الذهب')&&str_contains($t['notice'],'متأخرة جزئيًا'),'specific field and degraded state explained');
$c['allowDegraded']=true;$t=P::testPayload($c,$f);
verify($t['mode']==='prices'&&str_contains($t['message'],'5772.91'),'explicit degraded policy permits formatted price test');
$f['/metals/gold/metric_details/average_sell/freshness_state']='stale';$t=P::testPayload($c,$f);
verify($t['mode']==='connection'&&!P::publishable($c,$f),'stale cannot be published even when degraded is allowed');
$f['/metals/gold/metric_details/average_sell/freshness_state']='live';$f['/metals/silver/metric_details/average_sell/freshness_state']='live';
verify(P::testPayload($c,$f)['mode']==='prices','valid live data use actual template');
$f['/official_fx/mid']=null;$t=P::testPayload($c,$f);
verify($t['mode']==='connection'&&str_contains($t['notice'],'الدولار'),'missing FX does not prevent connection test');
verify(!P::publishable($c,$f),'missing value still blocks automatic price publication');
verify(P::testPayload($c,null)['mode']==='connection','unreachable API does not prevent connection test');
verify(P::testPayload($c,['/ok'=>false])['mode']==='connection','API error never includes market data');
$f['/official_fx/mid']=0;verify(P::testPayload($c,$f)['mode']==='connection','invalid zero does not appear in test');
