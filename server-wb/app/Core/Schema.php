<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

final class Schema
{
    public const VERSION = 4;

    public static function ensure(PDO $db): void
    {
        if (self::ready($db)) return;
        $key = 'ha_schema_' . substr(hash('sha256', (string)$db->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
        $lock = $db->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$key]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('ترقية قاعدة البيانات قيد التنفيذ، أعد المحاولة');
        $lock->closeCursor();
        try {
            if (self::ready($db)) return;
            $version=self::current($db);
            self::preflight($db,$version);
            if($version===2 || $version===3){
                self::finishUpgrade($db);
                return;
            }
            foreach (['schema.sql'] as $file) {
                $sql = file_get_contents(dirname(__DIR__, 2) . '/database/' . $file);
                if ($sql === false) throw new RuntimeException('ملف مخطط قاعدة البيانات غير متاح');
                foreach (explode(';', $sql) as $statement) {
                    if (trim($statement) !== '') $db->exec($statement);
                }
            }

            foreach (['ha_admin', 'ha_settings', 'ha_bridge'] as $table) {
                $column = self::column($db, $table, 'id');
                if ($column['DATA_TYPE'] !== 'int' || ($table === 'ha_admin' && $column['EXTRA'] !== 'auto_increment')) {
                    $auto = $table === 'ha_admin' ? ' AUTO_INCREMENT' : '';
                    $db->exec("ALTER TABLE $table MODIFY id INT UNSIGNED NOT NULL$auto");
                }
            }
            self::addIndex($db, 'ha_admin', 'uq_ha_username', 'UNIQUE INDEX uq_ha_username (username)');
            self::addIndex($db, 'ha_bridge', 'uq_ha_token', 'UNIQUE INDEX uq_ha_token (token_hash)');
            foreach (['ha_drafts', 'ha_events', 'ha_delivery'] as $table) {
                if (!self::column($db, $table, 'owner_id')) {
                    // All rows in the original single-account schema belong to the original administrator.
                    $db->exec("ALTER TABLE $table ADD owner_id INT UNSIGNED NOT NULL DEFAULT 1");
                }
                if (!in_array(self::column($db, $table, 'owner_id')['COLUMN_DEFAULT'], [null,'NULL'], true)) {
                    $db->exec("ALTER TABLE $table ALTER COLUMN owner_id DROP DEFAULT");
                }
            }
            self::addIndex($db, 'ha_drafts', 'uq_ha_owner_destination', 'UNIQUE INDEX uq_ha_owner_destination (owner_id,destination_id)');
            // The original inline UNIQUE uses destination_id as its index name.
            if (self::indexExists($db, 'ha_drafts', 'destination_id')) {
                $db->exec('ALTER TABLE ha_drafts DROP INDEX destination_id');
            }
            self::addIndex($db, 'ha_events', 'idx_ha_owner_events', 'INDEX idx_ha_owner_events (owner_id,id)');
            self::addIndex($db, 'ha_delivery', 'idx_ha_owner_delivery', 'INDEX idx_ha_owner_delivery (owner_id,status,id)');
            if(!self::column($db,'ha_admin','role')) {
                $db->exec("ALTER TABLE ha_admin ADD role VARCHAR(16) NOT NULL DEFAULT 'member'");
            }
            $db->exec("UPDATE ha_admin SET role='manager' WHERE id=1");
            foreach(['active'=>'TINYINT NOT NULL DEFAULT 1','session_epoch'=>'INT UNSIGNED NOT NULL DEFAULT 1'] as $name=>$definition){
                if(!self::column($db,'ha_admin',$name))$db->exec("ALTER TABLE ha_admin ADD $name $definition");
            }
            // Additive, resumable migration. Never import a production dump here.
            foreach (['device_id'=>'CHAR(36) NULL','token_expires'=>'BIGINT UNSIGNED NOT NULL DEFAULT 0','safety_stop'=>'TINYINT NOT NULL DEFAULT 0'] as $name=>$definition) {
                if (!self::column($db,'ha_bridge',$name)) $db->exec("ALTER TABLE ha_bridge ADD $name $definition");
            }
            // Preserve destinations and templates. Migrate the old noisy monitoring mode to the
            // numeric values actually used by the template, never guess a phone from a name.
            foreach ($db->query('SELECT id,config FROM ha_settings')->fetchAll() as $row) {
                $c=json_decode($row['config'],true,64,JSON_THROW_ON_ERROR);
                if(!is_array($c))throw new RuntimeException('إعدادات قديمة غير صالحة؛ راجع النسخة الاحتياطية');
                if(!empty($c['monitorAll'])) {
                    preg_match_all('~\{\{\s*(/metals/[^/{}|]+/prices/[^/{}|\s]+|/official_fx/(?:mid|buy|sell))(?:\|round:[0-6])?\s*\}\}~u',$c['template']??'',$matches);
                    if($matches[1]){$c['watch']=array_values(array_unique($matches[1]));$c['monitorAll']=false;}
                }
                $c['first']=false;$c['nullChanges']=false;
                $c['template']=preg_replace('~\{\{\s*(/metals/[^/{}|]+/prices/[^/{}|\s]+|/official_fx/(?:mid|buy|sell))\s*\}\}~u','{{$1|round:2}}',$c['template']??'');
                foreach($c['destinations']??[] as $i=>$d){if(($d['type']??'')==='web'&&preg_match('/^[1-9][0-9]{6,14}$/D',$d['target']??''))$c['destinations'][$i]['type']='chat';}
                $c += \App\Services\Prices::defaults();
                $db->prepare('UPDATE ha_settings SET config=?,baseline=NULL WHERE id=?')->execute([json_encode($c,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$row['id']]);
            }
            self::finishUpgrade($db);
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }

    /** Refuse unknown structures before any DDL. Partial HA installs can resume. */
    private static function preflight(PDO $db, int $version): void
    {
        $legacy=[
            'ha_admin'=>['id','username','password_hash'],
            'ha_settings'=>['id','config','snapshot','baseline','checked_at','error_text'],
            'ha_bridge'=>['id','token_hash','enabled','last_seen','chats','scan_requested'],
            'ha_delivery'=>['id','destination','message','kind','status','lease','leased_at','detail','created_at'],
            'ha_drafts'=>['id','destination_id','destination','message','status','updated_at'],
            'ha_events'=>['id','kind','detail','created_at'],
            'ha_attempts'=>['ip','attempts','expires_at'],
            'ha_schema'=>['id','version'],
        ];
        $tables=$db->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll();
        $seen=[];
        foreach($tables as $row){
            $name=$row['TABLE_NAME'];
            if(!isset($legacy[$name]))continue;
            if($row['TABLE_TYPE']!=='BASE TABLE'||strcasecmp((string)$row['ENGINE'],'InnoDB')!==0)throw new RuntimeException('بنية قاعدة البيانات غير متوافقة؛ راجع نسخة الاختبار');
            $seen[$name]=true;
            foreach($legacy[$name] as $field)if(!self::column($db,$name,$field))throw new RuntimeException('مخطط HA غير مكتمل أو غير معروف؛ لا يمكن ترقيته تلقائيًا');
        }
        if($tables&&!$seen)throw new RuntimeException('قاعدة البيانات المحددة ليست قاعدة HA فارغة أو معروفة؛ لم يتم تعديلها');
        if($version>=2){
            if(count($seen)!==count($legacy))throw new RuntimeException('مخطط HA غير مكتمل؛ راجع النسخة الاحتياطية');
            foreach(['ha_admin'=>['role','active','session_epoch'],'ha_bridge'=>['device_id','token_expires','safety_stop'],'ha_delivery'=>['owner_id'],'ha_drafts'=>['owner_id'],'ha_events'=>['owner_id']] as $table=>$fields)
                foreach($fields as $field)if(!self::column($db,$table,$field))throw new RuntimeException('مخطط HA لا يطابق رقم الإصدار المسجل');
        }
        // Validate legacy configuration before altering tables; never guess ownership of multi-account rows.
        if($version<2 && isset($seen['ha_admin']) && (int)$db->query('SELECT COUNT(*) FROM ha_admin')->fetchColumn()>1){
            foreach(['ha_delivery','ha_drafts','ha_events'] as $table)if(isset($seen[$table])&&!self::column($db,$table,'owner_id'))throw new RuntimeException('تعذر تحديد ملكية السجلات القديمة؛ يلزم ترحيل يدوي');
        }
        if(isset($seen['ha_settings']))foreach($db->query('SELECT config FROM ha_settings')->fetchAll(PDO::FETCH_COLUMN) as $raw){
            if(!is_array(json_decode($raw,true,64)))throw new RuntimeException('إعدادات قديمة غير صالحة؛ راجع النسخة الاحتياطية');
        }
    }

    /** The version marker and send safety fence commit together; reruns do not reset settings. */
    private static function finishUpgrade(PDO $db): void
    {
        $db->beginTransaction();
        try{
            $db->exec("UPDATE ha_bridge SET enabled=0,last_seen=0");
            $db->exec("UPDATE ha_delivery SET status='cancelled',detail='إلغاء المهمة المعلقة عند تحديث الإصدار' WHERE status='pending'");
            $db->exec("UPDATE ha_delivery SET status='unknown',detail='تحديث أثناء مهمة؛ راجع واتساب' WHERE status IN ('leased','sending')");
            $db->prepare('INSERT INTO ha_schema(id,version) VALUES(1,?) ON DUPLICATE KEY UPDATE version=VALUES(version)')->execute([self::VERSION]);
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    private static function ready(PDO $db): bool
    {
        $version=self::current($db);
        if($version>self::VERSION)throw new RuntimeException('قاعدة البيانات بإصدار أحدث من التطبيق؛ لا تستخدم إصدارًا أقدم');
        return $version===self::VERSION;
    }

    private static function current(PDO $db): int
    {
        try {
            return (int)$db->query('SELECT version FROM ha_schema WHERE id=1')->fetchColumn();
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
            return 0;
        }
    }

    private static function column(PDO $db, string $table, string $name): array|false
    {
        $q = $db->prepare('SELECT DATA_TYPE, EXTRA, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
        $q->execute([$table, $name]);
        return $q->fetch();
    }

    private static function indexExists(PDO $db, string $table, string $name): bool
    {
        $q = $db->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? LIMIT 1');
        $q->execute([$table, $name]);
        return (bool)$q->fetchColumn();
    }

    private static function addIndex(PDO $db, string $table, string $name, string $definition): void
    {
        if (!self::indexExists($db, $table, $name)) $db->exec("ALTER TABLE $table ADD $definition");
    }
}
