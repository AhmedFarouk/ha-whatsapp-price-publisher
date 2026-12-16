<?php
declare(strict_types=1);

use App\Core\Schema;
use App\Models\Accounts;
use App\Models\Bridge;
use App\Models\Store;
use App\Services\Prices;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require dirname(__DIR__).'/bootstrap.php';

function check(bool $condition,string $label): void
{
    if (!$condition) throw new RuntimeException($label);
    echo "PASS $label\n";
}
function rejects(callable $work,string $label): void
{
    try {
        $work();
    } catch (RuntimeException|InvalidArgumentException $e) {
        check(true,$label);
        return;
    }
    check(false,$label);
}

$dsn = getenv('HA_TEST_DSN') ?: '';
if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;dbname=ha_test_[a-z0-9_]+;charset=utf8mb4$/D',$dsn)) {
    throw new RuntimeException('Use an empty local ha_test_* database');
}
$db = new PDO($dsn,getenv('HA_TEST_USER') ?: 'root',getenv('HA_TEST_PASSWORD') ?: '',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec("SET time_zone = '+00:00'");
if ($db->query('SHOW TABLES')->fetchColumn()) throw new RuntimeException('Test requires an empty schema');

foreach (explode(';',file_get_contents(__DIR__.'/legacy-schema.sql')) as $sql) {
    if (trim($sql) !== '') $db->exec($sql);
}
$legacyDest = ['id'=>str_repeat('a',32),'name'=>'Owner channel','type'=>'channel','target'=>'https://whatsapp.com/channel/owner'];
$c = Prices::defaults();
$c['url'] = 'https://owner.example/prices';
$c['template'] = 'Owner {{/price}}';
$c['destinations'] = [$legacyDest];
$token1 = bin2hex(random_bytes(32));
$db->prepare('INSERT INTO ha_admin(id,username,password_hash) VALUES(1,?,?)')->execute(['parent',password_hash('a-temporary-test-pass1',PASSWORD_DEFAULT)]);
$db->prepare('INSERT INTO ha_settings(id,config,snapshot,baseline) VALUES(1,?,?,?)')->execute([Store::enc($c),'{"/price":121}','{"/price":121}']);
$db->prepare('UPDATE ha_bridge SET token_hash=? WHERE id=1')->execute([hash('sha256',$token1)]);
$db->prepare("INSERT INTO ha_drafts(destination_id,destination,message) VALUES(?,?,'owner draft')")->execute([$legacyDest['id'],Store::enc($legacyDest)]);
$db->exec("INSERT INTO ha_events(kind,detail) VALUES('test','owner event')");
$db->prepare("INSERT INTO ha_delivery(destination,message,kind) VALUES(?,'owner queued','manual')")->execute([Store::enc($legacyDest)]);

Schema::ensure($db);
Schema::ensure($db);
check((int)$db->query('SELECT version FROM ha_schema')->fetchColumn()===Schema::VERSION,'idempotent schema migration');
$accounts = new Accounts($db);
$owner = new Store($db,1);
$bridge1 = new Bridge($owner);
$user = $accounts->create('customer','a-temporary-test-pass2');
$child = new Store($db,$user['id']);
$bridge2 = new Bridge($child);
check($user['id'] > 1 && !$accounts->setupRequired(),'original account and separate user');
check(Bridge::authenticate($db,$token1)===1,'original worker token preserved');
check($owner->row()['config']['url']===$c['url'] && $owner->row()['snapshot']['/price']===121,'original source, template and snapshot preserved');
check(count($owner->state()['drafts'])===1 && count($owner->state()['events'])===1 && count($bridge1->state()['jobs'])===1,'original drafts, history and queue preserved');
check($child->state()['drafts']===[] && $child->state()['events']===[] && $bridge2->state()['jobs']===[],'new account sees no original data');

$token2 = $bridge2->pair();
check(Bridge::authenticate($db,$token2)===$user['id'] && Bridge::authenticate($db,$token1)===1,'token scopes and isolated pairing');
$other = ['id'=>$legacyDest['id'],'name'=>'Customer channel','type'=>'channel','target'=>'https://whatsapp.com/channel/customer'];
$otherConfig = Prices::defaults();
$otherConfig['url'] = 'https://customer.example/prices';
$otherConfig['template'] = 'Customer {{/price}}';
$otherConfig['destinations'] = [$other];
$child->save(Prices::validate($otherConfig));
$child->sql('UPDATE ha_settings SET snapshot=? WHERE id=?',['{"/price":321}',$child->ownerId]);
$child->prepare();
check($child->state()['drafts'][0]['message']==='Customer 321' && $owner->state()['drafts'][0]['message']==='owner draft','identical destination IDs have tenant-specific drafts');
check($owner->row()['config']['url']===$c['url'] && $child->row()['config']['url']===$otherConfig['url'],'isolated sources');
rejects(fn()=>$child->confirm((int)$owner->state()['drafts'][0]['id'],'owner draft'),'cross-account draft confirmation denied');
rejects(fn()=>$bridge2->freshTest(['id'=>$legacyDest['id'],'destination'=>$legacyDest,'message'=>'owner data'],true),'cross-account destination payload denied');
check($bridge1->state()['jobs'][0]['status']==='cancelled','legacy pending job quarantined at deployment');
$bridge1->manual(['id'=>$legacyDest['id'],'message'=>'owner queued']);
$job1 = $bridge1->claim();
check($job1['message']==='owner queued' && $bridge2->claim()===null,'claim cannot read another queue');
$job2 = $bridge2->freshTest(['id'=>$other['id'],'destination'=>$other,'message'=>'customer test'],true);
$receipt1 = ['id'=>(string)$job1['id'],'lease'=>$job1['lease'],'status'=>'observed','detail'=>'test evidence'];
rejects(fn()=>$bridge2->ack($receipt1),'cross-account acknowledgement denied');
$bridge1->start($receipt1);
$bridge1->ack($receipt1);
$bridge1->ack($receipt1);
check($bridge1->state()['jobs'][0]['status']==='observed' && $bridge2->state()['jobs'][0]['status']==='leased','idempotent acknowledgement isolated');
$bridge2->ack(['id'=>$job2['id'],'lease'=>$job2['lease'],'status'=>'unknown','detail'=>'test uncertainty']);
check($bridge2->claim()===null,'unknown send never requeued');

$bridge1->chats(['names'=>['Owner visible']]);
$bridge2->chats(['names'=>['Customer visible'],'channelMode'=>true]);
check($bridge1->state()['chats']===['Owner visible'] && $bridge2->state()['chats']===['Customer visible'],'channel discovery isolated');
$bridge2->enable(true);
check($bridge2->workerStatus()['enabled'] && !$bridge1->workerStatus()['enabled'],'automatic publishing state isolated');
$_SESSION=['account_id'=>$user['id'],'session_epoch'=>1,'expires'=>time()+100];
check($accounts->fromSession()['id']===$user['id'] && !$accounts->fromSession()['manager'],'login session identity is not administrator');
$_SESSION=['admin'=>true,'expires'=>time()+100];
check($accounts->fromSession()===null,'legacy session cannot impersonate first user');
$bridge1->manual(['id'=>$legacyDest['id'],'message'=>'stale test']);
$owner->sql("UPDATE ha_delivery SET created_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE WHERE owner_id=? AND status='pending'",[1]);
check($bridge1->claim()===null,'stale manual job cannot be leased before housekeeping');

$deviceA='12345678-1234-4321-abcd-123456789abc';
$deviceB='22345678-1234-4321-abcd-123456789abc';
$newToken=$bridge1->pair();$bridge1->bindDevice($newToken,$deviceA);$bridge1->bindDevice($newToken,$deviceA);
rejects(fn()=>$bridge1->bindDevice($newToken,$deviceB),'second worker cannot take over existing binding');
$late=$bridge1->freshTest(['id'=>$legacyDest['id'],'destination'=>$legacyDest,'message'=>'late evidence fixture'],true);
$bridge1->start($late);
$owner->sql('UPDATE ha_delivery SET leased_at=UNIX_TIMESTAMP()-121 WHERE owner_id=? AND id=?',[1,$late['id']]);
$bridge1->tick();
check($bridge1->state()['jobs'][0]['status']==='unknown','expired sending is uncertain, never requeued');
rejects(fn()=>$bridge1->freshTest(['id'=>$legacyDest['id'],'destination'=>$legacyDest,'message'=>'do not resend'],true),'uncertain destination blocks new sends');
$bridge1->ack(['id'=>$late['id'],'lease'=>$late['lease'],'status'=>'observed','detail'=>'late observed evidence']);
check($bridge1->state()['jobs'][0]['status']==='observed','late observed receipt accepted with matching lease');
$accounts->change(1,(int)$user['id'],'disable');
$_SESSION=['account_id'=>$user['id'],'session_epoch'=>1,'expires'=>time()+100];
check($accounts->fromSession()===null,'disabled account invalidates existing sessions');
check(!(bool)$child->sql('SELECT token_hash IS NOT NULL FROM ha_bridge WHERE id=?',[$child->ownerId])->fetchColumn(),'disabled account revokes worker token');

// Version 3 -> 4 upgrade fence, using only this disposable local schema.
$bridge1->verifyDevice($newToken,$deviceA);
$owner->requireWorker(fn()=>$bridge1->verifyDevice($newToken,$deviceA));
$owner->lock(fn()=>true);
$owner->requireWorker(fn()=>$bridge1->verifyDevice($newToken,$deviceB));
rejects(fn()=>$owner->lock(fn()=>throw new LogicException('must not execute unauthorized work')),'worker guard rejects changed device after owner lock');
$owner = new Store($db,1);$bridge1=new Bridge($owner);
$before=$owner->row()['config'];
$bridge1->manual(['id'=>$legacyDest['id'],'message'=>'pending during version upgrade']);
$inflight=$bridge1->freshTest(['id'=>$legacyDest['id'],'destination'=>$legacyDest,'message'=>'inflight during version upgrade'],true);
$bridge1->start($inflight);
$db->exec('UPDATE ha_schema SET version=3 WHERE id=1');
$db->exec('UPDATE ha_bridge SET enabled=1 WHERE id=1');
Schema::ensure($db);Schema::ensure($db);
check((int)$db->query('SELECT version FROM ha_schema WHERE id=1')->fetchColumn()===Schema::VERSION,'v3 upgrade is idempotent');
check(!$bridge1->workerStatus()['enabled']&&$owner->row()['config']===$before,'v3 upgrade disables sending but preserves configuration');
check($owner->sql("SELECT status FROM ha_delivery WHERE owner_id=? AND id=?",[1,$inflight['id']])->fetchColumn()==='unknown','v3 upgrade quarantines in-flight job');
check($owner->sql("SELECT COUNT(*) FROM ha_delivery WHERE owner_id=? AND status='pending'",[1])->fetchColumn()==0,'v3 upgrade cancels pending work');
