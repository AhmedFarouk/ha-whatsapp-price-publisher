<?php
declare(strict_types=1);

namespace App\Models;

use App\Services\Prices;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

final class Store
{
    private ?\Closure $workerGuard=null;

    public function requireWorker(\Closure $guard): void {$this->workerGuard=$guard;}

    public function __construct(public PDO $db, public readonly int $ownerId)
    {
        if ($this->ownerId < 1) throw new \InvalidArgumentException('حساب غير صالح');
    }

    public function sql(string $sql, array $parameters = []): PDOStatement
    {
        $q = $this->db->prepare($sql);
        $q->execute($parameters);
        return $q;
    }

    public static function enc(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function init(): void
    {
        $config = Prices::defaults();
        $config['enabled'] = false;
        $this->sql('INSERT IGNORE INTO ha_settings(id,config) VALUES(?,?)', [$this->ownerId,self::enc($config)]);
        $this->sql('INSERT IGNORE INTO ha_bridge(id) VALUES(?)', [$this->ownerId]);
    }

    public function row(): array
    {
        $r = $this->sql('SELECT * FROM ha_settings WHERE id=?', [$this->ownerId])->fetch();
        if (!$r) throw new RuntimeException('إعدادات الحساب غير متاحة');
        foreach (['config','snapshot','baseline'] as $key) {
            $r[$key] = $r[$key] === null ? null : json_decode($r[$key], true, 64, JSON_THROW_ON_ERROR);
            if ($key === 'config') $r[$key] += Prices::defaults();
        }
        return $r;
    }

    public function lock(callable $work, string $purpose = ""): mixed
    {
        $dbName = (string)$this->db->query('SELECT DATABASE()')->fetchColumn();
        // Keep the original lock key for owner 1 during upgrades.
        $scope = $this->ownerId === 1 ? $dbName : $dbName . ':' . $this->ownerId;
        $key = 'ha_price_' . substr(hash('sha256', $scope.$purpose), 0, 32);
        $lock = $this->sql('SELECT GET_LOCK(?, 0)', [$key]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('هناك عملية تحديث أخرى لهذا الحساب، أعد المحاولة');
        $lock->closeCursor();
        try {
            if($this->workerGuard!==null)($this->workerGuard)();
            return $work();
        } finally {
            $this->sql('SELECT RELEASE_LOCK(?)', [$key]);
        }
    }

    public function event(string $kind, string $detail): void
    {
        $this->sql('INSERT INTO ha_events(owner_id,kind,detail) VALUES(?,?,?)', [$this->ownerId,$kind,$detail]);
    }

    public function state(): array
    {
        $r = $this->row();
        unset($r['baseline']);
        $r['drafts'] = $this->sql('SELECT id,destination_id,destination,message,status,updated_at FROM ha_drafts WHERE owner_id=? ORDER BY updated_at DESC LIMIT 20', [$this->ownerId])->fetchAll();
        foreach ($r['drafts'] as &$draft) $draft['destination'] = json_decode($draft['destination'], true);
        unset($draft);
        $r['events'] = $this->sql('SELECT id,kind,detail,created_at FROM ha_events WHERE owner_id=? ORDER BY id DESC LIMIT 50', [$this->ownerId])->fetchAll();
        return $r;
    }

    public function save(array $config): void
    {
        $this->lock(function () use ($config) {
            $old = $this->row()['config'];
            $previous=$old;$incoming=$config;
            unset($previous['cards'],$incoming['cards']);
            if($previous==$incoming){
                $this->sql('UPDATE ha_settings SET config=? WHERE id=?',[self::enc($config),$this->ownerId]);
                return;
            }
            $sourceChanged = $old['url'] !== $config['url'];
            $reset = $sourceChanged || $old['watch'] !== $config['watch'] || $old['monitorAll'] !== $config['monitorAll'] || $old['nullChanges'] !== $config['nullChanges'] || $old['minChangePercent'] !== $config['minChangePercent'] || $old['allowDegraded'] !== $config['allowDegraded'];
            $this->db->beginTransaction();
            try {
                $this->sql('UPDATE ha_settings SET config=?,baseline=IF(?,NULL,baseline),snapshot=IF(?,NULL,snapshot),checked_at=IF(?,0,checked_at),error_text=NULL WHERE id=?', [self::enc($config),(int)$reset,(int)$sourceChanged,(int)$reset,$this->ownerId]);
                $destinations = array_column($config['destinations'], null, 'id');
                foreach ($old['destinations'] as $destination) {
                    if ($sourceChanged || ($destinations[$destination['id']] ?? null) !== $destination) {
                        $this->sql('DELETE FROM ha_drafts WHERE owner_id=? AND destination_id=?', [$this->ownerId,$destination['id']]);
                    }
                }
                (new Bridge($this))->cancel();
                $this->event('settings', 'تم حفظ الإعدادات');
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        });
    }

    public function poll(bool $force = false): array
    {
        return $this->lock(function () use ($force) {
            $r = $this->row(); $config = $r['config'];
            if(trim($config['url'])===''){if($force)throw new \RuntimeException('أدخل رابط المصدر في الإعدادات أولًا');return ['skipped'=>true];}
            $elapsed = time() - (int)$r['checked_at'];
            if ($force ? $elapsed < 10 : (!$config['enabled'] || $elapsed < $config['interval'])) return ['skipped'=>true];
            $fields = null;
            try { $fields = Prices::fetch($config['url']); } catch (Throwable $e) {}
            return $this->lock(function () use ($r,$config,$fields) {
            $current = $this->row();
            if ($current['config'] !== $config || $current['checked_at'] !== $r['checked_at']) return ['skipped'=>true];
            if ($fields === null) {
                $detail = 'تعذر جلب بيانات API؛ تحقق من الرابط واتصال السيرفر';
                $this->sql('UPDATE ha_settings SET checked_at=?,error_text=? WHERE id=?', [time(),$detail,$this->ownerId]);
                $this->event('error','فشل جلب API');
                throw new RuntimeException($detail);
            }
            [$baseline,$changed,$changedFields] = Prices::compare($fields,$r['baseline'],$config);
            $issue=Prices::publicationIssue($config,$fields);$publishable=$issue===null;
            if(!$publishable){$baseline=$r['baseline'];$changed=false;$changedFields=[];}
            $this->db->beginTransaction();
            try {
                $this->sql('UPDATE ha_settings SET snapshot=?,baseline=?,checked_at=?,error_text=NULL WHERE id=?', [self::enc($fields),$baseline===null?null:self::enc($baseline),time(),$this->ownerId]);
                // Claim and start both require a publishable snapshot. Retain queued intent
                // so the next valid poll can refresh it even if the price has not changed.
                if (!$publishable) {
                    $this->sql('UPDATE ha_settings SET error_text=? WHERE id=?', [$issue.'؛ تم إيقاف نشر الأسعار',$this->ownerId]);
                }
                if ($changed && $config['enabled']) {
                    $this->drafts($config,$fields);
                    $this->event('change','تغير القيم؛ تم تجهيز المسودات');
                }
                if($publishable&&$config['enabled'])(new Bridge($this))->auto($config,$fields,$changed);
                $this->sql('DELETE FROM ha_events WHERE owner_id=? AND created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY', [$this->ownerId]);
                $this->db->commit();
                return ['changed'=>$changed,'fields'=>$changedFields];
            } catch (Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
            });
        }, ':poll');
    }

    private function drafts(array $config, array $fields): void
    {
        $q = $this->db->prepare("INSERT INTO ha_drafts(owner_id,destination_id,destination,message,status) VALUES(?,?,?,?,'pending') ON DUPLICATE KEY UPDATE destination=VALUES(destination),message=VALUES(message),status='pending',updated_at=CURRENT_TIMESTAMP");
        $message = Prices::render($config['template'],$fields);
        foreach ($config['destinations'] as $destination) {
            $q->execute([$this->ownerId,$destination['id'],self::enc($destination),$message]);
        }
    }

    public function prepare(): void
    {
        $this->lock(function () {
            $r = $this->row();
            if ($r['snapshot'] === null) throw new RuntimeException('اجلب الأسعار أولًا');
            $this->drafts($r['config'],$r['snapshot']);
            $this->event('draft','تم تجهيز المسودات يدويًا');
        });
    }

    public function confirm(int $id, string $message): void
    {
        $q = $this->sql("UPDATE ha_drafts SET status='confirmed' WHERE owner_id=? AND id=? AND status='pending' AND BINARY message=?", [$this->ownerId,$id,$message]);
        if (!$q->rowCount()) throw new RuntimeException('المسودة تغيرت أو تم تأكيدها؛ حدّث الصفحة');
        $this->event('confirmed','تأكيد إرسال يدوي من المستخدم');
    }
}
