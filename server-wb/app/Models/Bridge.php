<?php
declare(strict_types=1);
namespace App\Models;
use App\Services\Prices;
final class Bridge {
 public const PROTOCOL_VERSION = 334;
  public const WEB_RELEASE = '3.3.5';
  public const DESKTOP_DOWNLOAD = 'HA_WhatsApp_'.self::WEB_RELEASE.'_Win_x64.exe';
  public const EXTENSION_DOWNLOAD = 'HA_WA_Browser_Extension_v'.self::WEB_RELEASE.'.zip';
 public function __construct(private Store $s){}

 public function state(): array {$r=$this->s->sql('SELECT enabled,last_seen,chats,scan_requested,safety_stop,token_expires,(token_hash IS NOT NULL AND token_expires>UNIX_TIMESTAMP()) AS paired FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetch();$scan=json_decode($r['chats']??'[]',true);$r['channelMode']=is_array($scan)&&isset($scan['names'])&&($scan['channelMode']??false)===true;$r['chats']=is_array($scan)?($scan['names']??$scan):[];$r['jobs']=$this->s->sql("SELECT id,kind,status,detail,created_at,destination FROM ha_delivery WHERE owner_id=? ORDER BY (status='unknown') DESC,id DESC LIMIT 30",[$this->s->ownerId])->fetchAll();foreach($r['jobs'] as &$j)$j['destination']=json_decode($j['destination'],true);unset($j);$row=$this->s->row();$r['monitoring']=(bool)$row['config']['enabled'];$r['snapshotCurrent']=self::snapshotCurrent($row,$row['config']);$r['pollError']=$row['error_text'];return $r;}
 public function pair(): string {return $this->s->lock(function(){ $t=bin2hex(random_bytes(32));$this->s->sql('UPDATE ha_bridge SET token_hash=?,enabled=0,last_seen=0,chats=NULL,scan_requested=0,device_id=NULL,token_expires=UNIX_TIMESTAMP()+2592000 WHERE id=?',[hash('sha256',$t),$this->s->ownerId]);$this->cancel();$this->s->sql("UPDATE ha_delivery SET status='unknown', detail='تم تغيير مفتاح الربط' WHERE owner_id=? AND status IN ('leased','sending')",[$this->s->ownerId]);return $t;});}
 public function cancel(): void {$this->s->sql("UPDATE ha_delivery SET status='cancelled' WHERE owner_id=? AND status='pending'",[$this->s->ownerId]);}
 public function enable(bool $v): void {$this->s->lock(function()use($v){
  if($v)$this->safetyCheck();
  $db=$this->s->db;$db->beginTransaction();try{
   if($v){if(!$this->s->sql('SELECT 1 FROM ha_bridge WHERE id=? AND token_hash IS NOT NULL AND token_expires>UNIX_TIMESTAMP()',[$this->s->ownerId])->fetchColumn())throw new \RuntimeException('أنشئ مفتاح ربط صالحًا أولًا');if((int)$this->s->sql('SELECT safety_stop FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetchColumn())throw new \RuntimeException('راجع نتائج الإرسال غير المؤكدة أولًا');$c=$this->s->row()['config'];if(!$c['destinations'])throw new \InvalidArgumentException('أضف وجهة محفوظة أولًا');if(!$c['enabled']){$c['enabled']=true;$this->s->sql('UPDATE ha_settings SET config=? WHERE id=?',[Store::enc($c),$this->s->ownerId]);}}
   else $this->s->sql("UPDATE ha_delivery SET status='cancelled',detail='تم إيقاف النشر التلقائي' WHERE owner_id=? AND kind='auto' AND status='pending'",[$this->s->ownerId]);
   $this->s->sql('UPDATE ha_bridge SET enabled=? WHERE id=?',[(int)$v,$this->s->ownerId]);$db->commit();
  }catch(\Throwable $e){$db->rollBack();throw $e;}
 });}
 public function workerStatus(): array {$c=$this->s->row()['config'];return ['protocol'=>self::PROTOCOL_VERSION,'serverVersion'=>self::WEB_RELEASE,'accountId'=>$this->s->ownerId,'enabled'=>(bool)$this->s->sql('SELECT enabled FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetchColumn(),'monitoring'=>(bool)$c['enabled'],'destinations'=>$c['destinations']];}
 public function diagnostics(): array {$c=$this->s->row()['config'];try{$f=Prices::fetch($c['url']);}catch(\Throwable $e){throw new \RuntimeException('تعذر جلب API في اختبار التشغيل؛ لم يتم إرسال أي رسالة');}return ['apiFields'=>count($f),'availableFields'=>count(array_filter($f,static fn($v)=>$v!==null))];}
 public function workerControl(array $b): array {if(!isset($b['enabled'])||!is_bool($b['enabled']))throw new \InvalidArgumentException('حالة تشغيل غير صالحة');$this->enable($b['enabled']);return $this->workerStatus();}
 public function addDestination(array $b): array {return $this->s->lock(function()use($b){$c=$this->s->row()['config'];$name=trim((string)($b['name']??''));$type=(string)($b['type']??'');$target=trim((string)($b['target']??''));if(!in_array($type,['chat','group','channel'],true))throw new \InvalidArgumentException('نوع وجهة غير صالح');foreach($c['destinations'] as $d)if(($type==='chat'&&$d['type']==='chat'&&$d['target']===$target)||($type!=='chat'&&$d['type']===$type&&rtrim($d['target'],'/')===rtrim($target,'/')))throw new \InvalidArgumentException('الوجهة محفوظة بالفعل؛ اخترها من القائمة');$c['destinations'][]=['id'=>bin2hex(random_bytes(16)),'name'=>$name,'type'=>$type,'target'=>$target];$c=Prices::validate($c);$this->s->sql('UPDATE ha_settings SET config=? WHERE id=?',[Store::enc($c),$this->s->ownerId]);return $this->workerStatus();});}

 public function auto(array $c,array $f,bool $create=true): void {if(!Prices::publishable($c,$f)){ $this->s->sql("UPDATE ha_delivery SET status='cancelled',detail='بيانات غير حديثة أو ناقصة' WHERE owner_id=? AND kind='auto' AND status='pending'",[$this->s->ownerId]);return;}if(!(int)$this->s->sql('SELECT enabled FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetchColumn())return;$pending=[];foreach($this->s->sql("SELECT id,destination FROM ha_delivery WHERE owner_id=? AND kind='auto' AND status='pending' ORDER BY id",[$this->s->ownerId])->fetchAll() as $j){$d=json_decode($j['destination'],true);$pending[$d['id']]=$j['id'];}$m=Prices::render($c['template'],$f);if(trim($m)===''||strlen($m)>16000)return;foreach($c['destinations'] as $d){if(!$this->eligibleDestination($d))continue;if(isset($pending[$d['id']])){$this->s->sql('UPDATE ha_delivery SET destination=?,message=?,created_at=CURRENT_TIMESTAMP WHERE owner_id=? AND id=?',[Store::enc($d),$m,$this->s->ownerId,$pending[$d['id']]]);}elseif($create) $this->add($d,$m,'auto');}}
 private function add(array $d,string $m,string $kind): void {if(trim($m)===''||strlen($m)>16000)return;$this->s->sql('INSERT INTO ha_delivery(owner_id,destination,message,kind) VALUES(?,?,?,?)',[$this->s->ownerId,Store::enc($d),$m,$kind]);}
 public function manual(array $b): array {$initial=$this->s->row()['config'];$selected=null;foreach($initial['destinations'] as $x)if($x['id']===($b['id']??''))$selected=$x;if(!$selected)throw new \InvalidArgumentException('[DESTINATION_NOT_APPROVED] اختر وجهة محفوظة ومعتمدة');$this->assertSafe($selected);$f=null;if(!empty($b['test'])||trim((string)($b['message']??''))===''){try{$f=Prices::fetch($initial['url']);}catch(\Throwable $e){if(empty($b['test']))throw new \RuntimeException('فشل جلب أحدث الأسعار؛ لم يتم إنشاء مهمة');}}return $this->s->lock(function()use($b,$initial,$f){$r=$this->s->row();if($r['config']!==$initial)throw new \RuntimeException('تغيرت الإعدادات؛ أعد المحاولة');$d=null;foreach($r['config']['destinations'] as $x)if($x['id']===($b['id']??''))$d=$x;if(!$d)throw new \InvalidArgumentException('[DESTINATION_NOT_APPROVED] اختر وجهة محفوظة ومعتمدة');$this->assertSafe($d);$kind=!empty($b['test'])?'test':'manual';$m=(string)($b['message']??'');if($kind==='test'&&$this->s->sql("SELECT 1 FROM ha_delivery WHERE owner_id=? AND kind='test' AND created_at >= UTC_TIMESTAMP()-INTERVAL 20 SECOND LIMIT 1",[$this->s->ownerId])->fetchColumn())throw new \RuntimeException('انتظر 20 ثانية بين اختبارات الإرسال');$test=null;if($kind==='test'){$test=Prices::testPayload($r['config'],$f);$m="[اختبار إرسال HA]\n".$test['message'];}elseif(trim($m)===''){$issue=Prices::publicationIssue($r['config'],$f??[]);if($issue!==null)throw new \RuntimeException($issue);$m=Prices::render($r['config']['template'],$f);}if(trim($m)===''||strlen($m)>16000)throw new \InvalidArgumentException('نص غير صالح');if((int)$this->s->sql("SELECT COUNT(*) FROM ha_delivery WHERE owner_id=? AND status IN ('pending','leased','sending')",[$this->s->ownerId])->fetchColumn()>=40)throw new \RuntimeException('طابور الإرسال ممتلئ');$this->add($d,$m,$kind);return ['testMode'=>$test['mode']??null,'notice'=>$test['notice']??null];});}
 /** Return only destination metadata, never price source secrets or message history. */
 private static function sameDestination(array $a,mixed $b): bool {if(!is_array($b)||count($b)!==4)return false;foreach(['id','name','type','target'] as $k)if(!array_key_exists($k,$b)||$a[$k]!==$b[$k])return false;return true;}
 public function testDestinations(): array {return $this->s->row()['config']['destinations'];}
 /** A fresh, explicitly selected test is leased directly, without consuming queued jobs. */
 public function freshTest(array $b, bool $manual=false): array {
  $initial=$this->s->row()['config'];$f=null;$custom=$manual?($b['message']??''):'';if(!is_string($custom))throw new \InvalidArgumentException('نص غير صالح');
  $selected=null;foreach($initial['destinations'] as $candidate)if($candidate['id']===($b['id']??null))$selected=$candidate;
  if(!$selected||!self::sameDestination($selected,$b['destination']??null))throw new \InvalidArgumentException('تغيرت الوجهة أو لم تعد محفوظة؛ اجلب الوجهات مرة أخرى');
  $this->assertSafe($selected);
  if(trim($custom)===''){try{$f=Prices::fetch($initial['url']);}catch(\Throwable $e){if($manual)throw new \RuntimeException('فشل جلب الأسعار الحديثة من API؛ لم يتم إنشاء مهمة إرسال');}}
  return $this->s->lock(function()use($b,$manual,$initial,$f,$custom){
  $r=$this->s->row();$c=$r['config'];if($c!==$initial)throw new \RuntimeException('تغيرت الإعدادات؛ أعد المحاولة');$d=null;
  foreach($c['destinations'] as $x)if($x['id']===($b['id']??null)){$d=$x;break;}
  if(!$d||!self::sameDestination($d,$b['destination']??null))throw new \InvalidArgumentException('تغيرت الوجهة أو لم تعد محفوظة؛ اجلب الوجهات مرة أخرى');
  $db=$this->s->db;
  $this->s->sql("UPDATE ha_delivery SET status='unknown',detail='انتهت مهلة التنفيذ؛ لا إعادة تلقائية' WHERE owner_id=? AND status IN ('leased','sending') AND leased_at < UNIX_TIMESTAMP()-120",[$this->s->ownerId]);
  if($this->s->sql("SELECT 1 FROM ha_delivery WHERE owner_id=? AND status IN ('leased','sending') LIMIT 1",[$this->s->ownerId])->fetchColumn())throw new \RuntimeException('هناك مهمة قيد التنفيذ؛ حاول بعد انتهائها');
  if(!$manual&&$this->s->sql("SELECT 1 FROM ha_delivery WHERE owner_id=? AND kind='test' AND created_at >= UTC_TIMESTAMP()-INTERVAL 20 SECOND LIMIT 1",[$this->s->ownerId])->fetchColumn())throw new \RuntimeException('انتظر 20 ثانية بين اختبارات الإرسال');
  $this->safetyCheck();$this->assertSafe($d);
  $test=null;if(!$manual){$test=Prices::testPayload($c,$f);$text=$test['message'];}elseif(trim($custom)!=='')$text=$custom;else{$issue=Prices::publicationIssue($c,$f??[]);if($issue!==null)throw new \RuntimeException($issue);$text=Prices::render($c['template'],$f);}
  $kind=$manual?'manual':'test';$m=$manual?$text:"[اختبار إرسال HA]\n".$text;
  if(trim($text)===''||strlen($m)>16000)throw new \RuntimeException('نص الرسالة غير صالح');
  $lease=bin2hex(random_bytes(24));$q=$db->prepare("INSERT INTO ha_delivery(owner_id,destination,message,kind,status,lease,leased_at) VALUES(?,?,?,?,'leased',?,UNIX_TIMESTAMP())");
  $q->execute([$this->s->ownerId,Store::enc($d),$m,$kind,$lease]);
  return ['id'=>$db->lastInsertId(),'destination'=>$d,'message'=>$m,'kind'=>$kind,'lease'=>$lease,'testMode'=>$test['mode']??null,'notice'=>$test['notice']??null];
 });}
 public static function authenticate(\PDO $db,string $token): int {
  if(!preg_match('/^[a-f0-9]{64}$/D',$token))\App\Core\Bootstrap::json(['error'=>'مفتاح الربط غير صالح'],401);
  $q=$db->prepare('SELECT b.id FROM ha_bridge b INNER JOIN ha_admin a ON a.id=b.id WHERE b.token_hash=? AND a.active=1');
  $q->execute([hash('sha256',$token)]);
  $id=(int)$q->fetchColumn();
  if($id<1)\App\Core\Bootstrap::json(['error'=>'مفتاح الربط غير صالح'],401);
  return $id;
 }
 public function bindDevice(string $token,string $device): void {
  if(!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',$device))throw new \InvalidArgumentException('معرف الجهاز غير صالح؛ احفظ الربط بالإصدار الجديد');
  $hash=hash('sha256',$token);
  $this->s->sql('UPDATE ha_bridge SET device_id=? WHERE id=? AND token_hash=? AND token_expires>UNIX_TIMESTAMP() AND device_id IS NULL',[$device,$this->s->ownerId,$hash]);
  if(!$this->s->sql('SELECT 1 FROM ha_bridge WHERE id=? AND token_hash=? AND device_id=? AND token_expires>UNIX_TIMESTAMP()',[$this->s->ownerId,$hash,$device])->fetchColumn())throw new \RuntimeException('مفتاح منتهي أو جهاز آخر مرتبط؛ أصدر مفتاحًا جديدًا من اللوحة');
 }
 public function verifyDevice(string $token,string $device): void {
  if(!$this->s->sql('SELECT 1 FROM ha_bridge b JOIN ha_admin a ON a.id=b.id WHERE b.id=? AND b.token_hash=? AND b.device_id=? AND b.token_expires>UNIX_TIMESTAMP() AND a.active=1',[$this->s->ownerId,hash('sha256',$token),$device])->fetchColumn())throw new \RuntimeException('انتهى الربط أو تغير الجهاز؛ أعد الربط من اللوحة');
 }
 private function validDestination(array $d): bool {
  try { $c=Prices::defaults();$c['destinations']=[$d];Prices::validate($c);return true; }catch(\InvalidArgumentException){return false;}
 }
 private function blockingJob(array $d): ?int {
  $id=$this->s->sql("SELECT id FROM ha_delivery WHERE owner_id=? AND status='unknown' AND (JSON_UNQUOTE(JSON_EXTRACT(destination,'$.id'))=? OR TRIM(TRAILING '/' FROM REPLACE(JSON_UNQUOTE(JSON_EXTRACT(destination,'$.target')),'https://www.whatsapp.com/','https://whatsapp.com/'))=?) ORDER BY id DESC LIMIT 1",[$this->s->ownerId,$d['id'],rtrim(str_replace('https://www.whatsapp.com/','https://whatsapp.com/',$d['target']),'/')])->fetchColumn();
  return $id===false?null:(int)$id;
 }
 private function eligibleDestination(array $d): bool {
  return $this->validDestination($d)&&$this->blockingJob($d)===null;
 }
 private function assertSafe(array $d): void {
  if(!$this->validDestination($d))throw new \InvalidArgumentException('بيانات الوجهة غير صالحة؛ تحقق من الرقم الدولي أو رابط المجموعة أو القناة ثم احفظ الوجهة.');
  $id=$this->blockingJob($d);
  if($id!==null)throw new \RuntimeException('الإرسال متوقف لهذه الوجهة بسبب المهمة رقم #'.$id.' ذات النتيجة غير المؤكدة. افتح سجل الإرسال الفعلي واضغط مراجعة النتيجة بعد فحص واتساب.');
  if((int)$this->s->sql('SELECT safety_stop FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetchColumn())throw new \RuntimeException('توقف الأمان للحساب مفعّل؛ راجع جميع المهام غير المؤكدة في سجل الإرسال الفعلي أولًا.');
 }
 /** Only the authenticated dashboard account may inspect its own unresolved message. */
 public function reviewDetails(int $id): array {
  $job=$this->s->sql("SELECT id,destination,message,detail,created_at FROM ha_delivery WHERE owner_id=? AND id=? AND status='unknown'",[$this->s->ownerId,$id])->fetch();
  if(!$job)throw new \RuntimeException('المهمة غير متاحة للمراجعة أو تمت مراجعتها بالفعل');
  $job['destination']=json_decode($job['destination'],true);
  return $job;
 }
 private function safetyCheck(): void {
  $last=$this->s->sql("SELECT status FROM ha_delivery WHERE owner_id=? AND status IN ('observed','unknown','failed','reviewed') ORDER BY id DESC LIMIT 2",[$this->s->ownerId])->fetchAll(\PDO::FETCH_COLUMN);
  if($last===['unknown','unknown'])$this->s->sql('UPDATE ha_bridge SET enabled=0,safety_stop=1 WHERE id=?',[$this->s->ownerId]);
 }
 public function review(int $id): void { $this->s->lock(function()use($id){
  $q=$this->s->sql("UPDATE ha_delivery SET status='reviewed' WHERE owner_id=? AND id=? AND status='unknown'",[$this->s->ownerId,$id]);
  if(!$q->rowCount())throw new \RuntimeException('المهمة غير متاحة للمراجعة');
  if(!$this->s->sql("SELECT 1 FROM ha_delivery WHERE owner_id=? AND status='unknown' LIMIT 1",[$this->s->ownerId])->fetchColumn())$this->s->sql('UPDATE ha_bridge SET safety_stop=0 WHERE id=?',[$this->s->ownerId]);
  $this->cancel();$this->s->event('review','مراجعة مهمة غير مؤكدة رقم '.$id);
 });}
 public static function snapshotCurrent(array $row,array $c): bool {
  $age=time()-(int)($row['checked_at']??0);
  return $age>=-5 && $age<=max(120,min(86400,(int)$c['interval']+60)) && empty($row['error_text']) && is_array($row['snapshot']??null) && Prices::publishable($c,$row['snapshot']);
 }
 public function start(array $b): void { $this->s->lock(function()use($b){
  $q=$this->s->sql("SELECT destination,kind,message FROM ha_delivery WHERE owner_id=? AND id=? AND lease=? AND status='leased' AND leased_at>=UNIX_TIMESTAMP()-120",[$this->s->ownerId,$b['id']??0,$b['lease']??'']);$j=$q->fetch();
  if(!$j)throw new \RuntimeException('انتهت صلاحية المهمة قبل الإرسال');
  $d=json_decode($j['destination'],true);$this->assertSafe($d);
  $row=$this->s->row();$c=$row['config'];$found=false;foreach($c['destinations'] as $x)if(self::sameDestination($x,$d))$found=true;
  if(!$found||($j['kind']==='auto'&&(!(int)$this->s->sql('SELECT enabled FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetchColumn()||!$c['enabled']||!self::snapshotCurrent($row,$c)||$j['message']!==Prices::render($c['template'],$row['snapshot']))))throw new \RuntimeException('الوجهة تغيرت أو توقف النشر قبل الإرسال');
  $this->s->sql("UPDATE ha_delivery SET status='sending',leased_at=UNIX_TIMESTAMP() WHERE owner_id=? AND id=? AND lease=? AND status='leased'",[$this->s->ownerId,$b['id'],$b['lease']]);
 });}
 public function tick(): array {return $this->s->lock(function(){ $this->s->sql("UPDATE ha_delivery SET status='unknown',detail='انتهت مهلة التنفيذ؛ لا إعادة تلقائية' WHERE owner_id=? AND status IN ('leased','sending') AND leased_at < UNIX_TIMESTAMP()-120",[$this->s->ownerId]);$this->s->sql("UPDATE ha_delivery SET status='cancelled',detail='تحديث قديم' WHERE owner_id=? AND status='pending' AND ((kind<>'auto' AND created_at < UTC_TIMESTAMP()-INTERVAL 10 MINUTE) OR (kind='auto' AND created_at < UTC_TIMESTAMP()-INTERVAL 1 DAY))",[$this->s->ownerId]);$this->safetyCheck();$this->s->sql('UPDATE ha_bridge SET last_seen=UNIX_TIMESTAMP() WHERE id=?',[$this->s->ownerId]);$this->s->sql("DELETE FROM ha_delivery WHERE owner_id=? AND created_at < UTC_TIMESTAMP()-INTERVAL 30 DAY AND status NOT IN ('leased','sending','pending','unknown')",[$this->s->ownerId]);$r=$this->s->sql('SELECT scan_requested FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetchColumn();return ['scan'=>(bool)$r];});}
 public function claim(): ?array {return $this->s->lock(function(){
  if((int)$this->s->sql('SELECT safety_stop FROM ha_bridge WHERE id=?',[$this->s->ownerId])->fetchColumn())return null;
  if($this->s->sql("SELECT 1 FROM ha_delivery WHERE owner_id=? AND status IN ('leased','sending') LIMIT 1",[$this->s->ownerId])->fetchColumn())return null;
  $row=$this->s->row();$c=$row['config'];
  $jobs=$this->s->sql("SELECT id,destination,message,kind FROM ha_delivery WHERE owner_id=? AND status='pending' AND ((kind<>'auto' AND created_at >= UTC_TIMESTAMP()-INTERVAL 10 MINUTE) OR (kind='auto' AND created_at >= UTC_TIMESTAMP()-INTERVAL 1 DAY AND (SELECT enabled FROM ha_bridge WHERE id=?)=1)) ORDER BY (kind='auto'),id LIMIT 40",[$this->s->ownerId,$this->s->ownerId])->fetchAll();
  foreach($jobs as $j){$d=json_decode($j['destination'],true);if(!is_array($d)||!$this->eligibleDestination($d))continue;
   $found=false;foreach($c['destinations'] as $x)if(self::sameDestination($x,$d))$found=true;
   if(!$found)continue;
   if($j['kind']==='auto'){
    if(!$c['enabled']||!self::snapshotCurrent($row,$c)||$j['message']!==Prices::render($c['template'],$row['snapshot']))continue;
    $count=(int)$this->s->sql("SELECT COUNT(*) FROM ha_delivery WHERE owner_id=? AND kind='auto' AND leased_at>=UNIX_TIMESTAMP()-86400 AND status IN ('leased','sending','observed','unknown','reviewed')",[$this->s->ownerId])->fetchColumn();
    if($count>=$c['dailyLimit'])continue;
    $recent=(int)$this->s->sql("SELECT MAX(leased_at) FROM ha_delivery WHERE owner_id=? AND TRIM(TRAILING '/' FROM REPLACE(JSON_UNQUOTE(JSON_EXTRACT(destination,'$.target')),'https://www.whatsapp.com/','https://whatsapp.com/'))=? AND status IN ('leased','sending','observed','unknown','reviewed')",[$this->s->ownerId,rtrim(str_replace('https://www.whatsapp.com/','https://whatsapp.com/',$d['target']),'/')])->fetchColumn();
    if(time()-$recent<$c['minSeconds'])continue;
   }
   $j['lease']=bin2hex(random_bytes(24));$q=$this->s->sql("UPDATE ha_delivery SET status='leased',lease=?,leased_at=UNIX_TIMESTAMP() WHERE owner_id=? AND id=? AND status='pending'",[$j['lease'],$this->s->ownerId,$j['id']]);if(!$q->rowCount())continue;$j['destination']=$d;return $j;
  }return null;
 });}
 public static function detail(string $s): string {$s=preg_replace('/(?:[a-f0-9]{48,}|(?<![0-9])[+0-9][0-9 ()-]{7,}[0-9])/i','[محجوب]',$s)??'تعذر قراءة التفاصيل';return preg_match('/\A.{0,250}/us',$s,$m)===1?$m[0]:'تعذر قراءة تفاصيل النتيجة';}
 /** An acknowledgement can be repeated safely after a lost HTTP response.
  * Keep the random lease on terminal jobs solely to authenticate that retry.
  * Never allow a different result or a new send from an acknowledged lease. */
 public function ack(array $b): void { $this->s->lock(fn()=>$this->ackLocked($b)); }
 private function ackLocked(array $b): void {
  $status=(string)($b['status']??'');$id=filter_var($b['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$lease=(string)($b['lease']??'');
  if($id===false||!preg_match('/^[a-f0-9]{48}$/D',$lease)||!in_array($status,['observed','failed','unknown'],true))throw new \InvalidArgumentException('بيانات تأكيد المهمة غير صالحة');
  $detail=self::detail((string)($b['detail']??''));
  $q=$this->s->sql("UPDATE ha_delivery SET status=?,detail=? WHERE owner_id=? AND id=? AND lease=? AND (status='sending' OR (status='leased' AND ?<>'observed') OR (status='unknown' AND ?='observed'))",[$status,$detail,$this->s->ownerId,$id,$lease,$status,$status]);if($q->rowCount()){$this->safetyCheck();return;}
  $q=$this->s->sql('SELECT 1 FROM ha_delivery WHERE owner_id=? AND id=? AND lease=? AND status=? AND BINARY detail=?',[$this->s->ownerId,$id,$lease,$status,$detail]);if($q->fetchColumn())return;
  throw new \RuntimeException('[ACK_REJECTED] مهمة غير صالحة أو منتهية أو نتيجة متعارضة');
 }
 public function chats(array $b): void {$this->s->lock(fn()=>$this->saveChats($b));}
 private function saveChats(array $b): void {$names=[];foreach(array_slice(is_array($b['names']??null)?$b['names']:[],0,100) as $n)if(is_string($n)&&trim($n)!==''&&strlen($n)<=200)$names[]=trim($n);$this->s->sql('UPDATE ha_bridge SET chats=?,scan_requested=0 WHERE id=?',[Store::enc(['names'=>array_values(array_unique($names)),'channelMode'=>($b['channelMode']??false)===true]),$this->s->ownerId]);}
}
