<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Bootstrap as B;
use PDO;
use PDOException;
use Throwable;

final class Accounts
{
    public function __construct(private PDO $db) {}

    public function setupRequired(): bool
    {
        return !(bool)$this->db->query('SELECT 1 FROM ha_admin LIMIT 1')->fetchColumn();
    }

    public function fromSession(): ?array
    {
        $id = $_SESSION['account_id'] ?? null;
        if (!is_int($id) || $id < 1 || ($_SESSION['expires'] ?? 0) <= time()) return null;
        $q = $this->db->prepare('SELECT id,username,role,active,session_epoch FROM ha_admin WHERE id=?');
        $q->execute([$id]);
        $user = $q->fetch();
        return $user && (int)$user['active']===1 && (int)$user['session_epoch']===(int)($_SESSION['session_epoch']??0) ? ['id'=>(int)$user['id'],'username'=>$user['username'],'manager'=>$user['role']==='manager'] : null;
    }

    public function authenticate(string $action, array $body, array $env): never
    {
        $ip = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $now = time();
        $this->db->prepare('DELETE FROM ha_attempts WHERE expires_at < ?')->execute([$now]);
        $this->db->prepare('INSERT INTO ha_attempts(ip,attempts,expires_at) VALUES(?,1,?) ON DUPLICATE KEY UPDATE attempts=attempts+1')->execute([$ip,$now+600]);
        $q = $this->db->prepare('SELECT attempts FROM ha_attempts WHERE ip=?');
        $q->execute([$ip]);
        if ((int)$q->fetchColumn() > 8) B::json(['error'=>'محاولات كثيرة؛ حاول لاحقًا'],429);
        $name = trim(is_string($body['username'] ?? null) ? $body['username'] : '');
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        if ($action === 'setup') {
            $key = (string)($env['SETUP_KEY'] ?? '');
            if (!preg_match('/^[a-f0-9]{48}$/D', $key) || !is_string($body['key'] ?? null) || !hash_equals($key,$body['key'])) {
                B::json(['error'=>'مفتاح التهيئة غير صحيح'],401);
            }
            if (!$this->setupRequired()) B::json(['error'=>'تم إنشاء المدير مسبقًا'],409);
            $id = (int)$this->create($name,$password,true)['id'];
        } else {
            $q = $this->db->prepare('SELECT id,username,password_hash,active FROM ha_admin WHERE BINARY username=?');
            $q->execute([$name]);
            $user = $q->fetch();
            // Use the same password verification path for nonexistent accounts.
            $hash = $user['password_hash'] ?? '$2y$10$F6JU.O7.0eLUgqeIV2/9f.mpxioNoXKhP.b1If94pHb1Y78ot4aIC';
            $valid = strlen($password) <= 72 && password_verify($password,$hash);
            if (!$user || !$valid || !(int)$user['active']) B::json(['error'=>'بيانات الدخول غير صحيحة'],401);
            $id = (int)$user['id'];
        }
        $this->db->prepare('DELETE FROM ha_attempts WHERE ip=?')->execute([$ip]);
        session_regenerate_id(true);
        $q=$this->db->prepare('SELECT session_epoch FROM ha_admin WHERE id=? AND active=1');$q->execute([$id]);$epoch=(int)$q->fetchColumn();if(!$epoch)B::json(['error'=>'الحساب غير نشط'],401);
        $_SESSION = ['session_epoch'=>$epoch,'account_id'=>$id,'expires'=>time()+43200,'csrf'=>bin2hex(random_bytes(32))];
        B::json(['ok'=>true,'csrf'=>$_SESSION['csrf'],'account'=>$this->fromSession()]);
    }

    public function list(): array
    {
        return $this->db->query('SELECT id,username,role,active FROM ha_admin ORDER BY id')->fetchAll();
    }

    /** Disable or reset without deleting historical data. Revoke tokens and sessions atomically. */
    public function change(int $actor,int $id,string $operation,?string $password=null): void
    {
        if($id<1||!in_array($operation,['disable','enable','reset'],true))throw new \InvalidArgumentException('عملية غير صالحة');
        if($operation==='reset'&&(!is_string($password)||strlen($password)<12||strlen($password)>72||str_contains($password,"\0")))throw new \InvalidArgumentException('كلمة المرور من 12 إلى 72 بايت');
        $store=new Store($this->db,$id);
        $store->lock(function()use($store,$actor,$id,$operation,$password){
            $this->db->beginTransaction();
            try{
                $user=$store->sql('SELECT id,role FROM ha_admin WHERE id=? FOR UPDATE',[$id])->fetch();
                if(!$user)throw new \InvalidArgumentException('الحساب غير موجود');
                if($user['role']==='manager'&&($operation!=='reset'||$actor!==$id))throw new \InvalidArgumentException('لا يمكن تعطيل المدير أو تعديل مدير آخر');
                if($operation==='reset')$store->sql('UPDATE ha_admin SET password_hash=?,session_epoch=session_epoch+1 WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
                else $store->sql('UPDATE ha_admin SET active=?,session_epoch=session_epoch+1 WHERE id=?',[(int)($operation==='enable'),$id]);
                $store->sql('UPDATE ha_bridge SET token_hash=NULL,token_expires=0,device_id=NULL,enabled=0,last_seen=0 WHERE id=?',[$id]);
                $store->sql("UPDATE ha_delivery SET status='unknown',detail='تغيير حالة الحساب؛ راجع واتساب' WHERE owner_id=? AND status IN ('leased','sending')",[$id]);
                (new Bridge($store))->cancel();$store->event('account','تم تعديل حالة الحساب وإلغاء الجلسات والمفاتيح');
                $this->db->commit();
            }catch(Throwable $e){$this->db->rollBack();throw $e;}
        });
    }

    public function create(string $name, string $password, bool $initial = false): array
    {
        $name = trim($name);
        if (strlen($name) < 3 || strlen($name) > 100 || preg_match('/[\p{C}\s]/u', $name) !== 0 || strlen($password) < 12 || strlen($password) > 72 || str_contains($password,"\0")) {
            throw new \InvalidArgumentException('اسم المستخدم من 3 إلى 100 بايت دون مسافات وكلمة المرور من 12 إلى 72 بايت');
        }

        $this->db->beginTransaction();
        try {
            $hash = password_hash($password,PASSWORD_DEFAULT);
            if ($initial) {
                $this->db->prepare("INSERT INTO ha_admin(id,username,password_hash,role) VALUES(1,?,?,'manager')")->execute([$name,$hash]);
                $id = 1;
            } else {
                $this->db->prepare('INSERT INTO ha_admin(username,password_hash) VALUES(?,?)')->execute([$name,$hash]);
                $id = (int)$this->db->lastInsertId();
            }
            (new Store($this->db,$id))->init();
            $this->db->commit();
            return ['id'=>$id,'username'=>$name];
        } catch (Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof PDOException && $e->getCode() === '23000') throw new \InvalidArgumentException('اسم المستخدم مستخدم بالفعل');
            throw $e;
        }
    }
}
