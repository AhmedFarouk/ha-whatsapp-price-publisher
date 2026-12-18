<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Bootstrap as B;
use App\Models\Accounts;
use App\Models\Bridge;
use App\Models\Store;
use App\Services\Prices;
use PDO;
use RuntimeException;

final class Dashboard
{
    public function __construct(private PDO $db, private array $env) {}

    public function run(string $action): never
    {
        $accounts = new Accounts($this->db);
        $account = $accounts->fromSession();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

        if ($action === 'session' && $method === 'GET') {
            B::json(['csrf'=>$_SESSION['csrf'],'authenticated'=>$account !== null,'setup'=>$accounts->setupRequired(),'account'=>$account,'release'=>Bridge::WEB_RELEASE,'schema'=>\App\Core\Schema::VERSION]);
        }
        if ($method !== 'GET' && ($method !== 'POST' || !hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            B::json(['error'=>'طلب غير مصرح به'],403);
        }
        if ($method === 'POST' && in_array($action,['setup','login'],true)) {
            $accounts->authenticate($action,B::input(),$this->env);
        }
        if ($account === null) B::json(['error'=>'سجل الدخول أولًا'],401);
        if ($action === 'logout' && $method === 'POST') {
            $_SESSION = [];
            session_destroy();
            B::json(['ok'=>true]);
        }
        session_write_close();

        if (in_array($action,['accounts','account_create','account_change'],true)) {
            if (!$account['manager']) B::json(['error'=>'صلاحية إدارة الحسابات مطلوبة'],403);
            if ($action === 'accounts' && $method === 'GET') B::json(['accounts'=>$accounts->list()]);
            if ($action === 'account_create' && $method === 'POST') {
                $body = B::input();
                if (!is_string($body['username'] ?? null) || !is_string($body['password'] ?? null)) B::json(['error'=>'بيانات الحساب غير صالحة'],422);
                B::json(['account'=>$accounts->create($body['username'],$body['password'])],201);
            }
            if ($action === 'account_change' && $method === 'POST') {
                $body=B::input();$accounts->change((int)$account['id'],(int)($body['id']??0),(string)($body['operation']??''),is_string($body['password']??null)?$body['password']:null);
                B::json(['ok'=>true]);
            }
            B::json(['error'=>'طلب غير موجود'],404);
        }

        if ($action === 'extension_download' && $method === 'GET') $this->download(Bridge::EXTENSION_DOWNLOAD, 'application/zip');
        if ($action === 'desktop_download' && $method === 'GET') $this->download(Bridge::DESKTOP_DOWNLOAD, 'application/octet-stream');
        $store = new Store($this->db,$account['id']);
        $store->init();
        $bridge = new Bridge($store);

        if ($action === 'bridge_state' && $method === 'GET') B::json($bridge->state());
        if ($action === 'state' && $method === 'GET') B::json($store->state());
        if ($method !== 'POST') B::json(['error'=>'طلب غير موجود'],404);
        $body = B::input();

        switch ($action) {
            case 'bridge_review_details': B::json(['job'=>$bridge->reviewDetails((int)($body['id']??0))]);
            case 'bridge_review': $bridge->review((int)($body['id']??0)); break;
            case 'bridge_pair': B::json(['token'=>$bridge->pair()]);
            case 'bridge_enable': $bridge->enable(!empty($body['enabled'])); break;
            case 'bridge_send': $result=$bridge->manual($body); B::json(['ok'=>true,'state'=>$store->state()]+$result);
            case 'bridge_scan':
                $store->sql('UPDATE ha_bridge SET scan_requested=1 WHERE id=?',[$store->ownerId]);
                break;
            case 'source_preview':
                $url=trim((string)($body['url']??''));
                B::json(['ok'=>true,'fields'=>Prices::fetch($url)]);
            case 'settings':
                Prices::host((string)($body['url']??''));
                $store->save(Prices::validate($body)); break;
            case 'poll':
                $result = $store->poll(!empty($body['force']));
                B::json(['ok'=>true,'result'=>$result,'state'=>$store->state()]);
            case 'test_delivery':
                $row = $store->row();
                if ($row['snapshot'] === null) throw new RuntimeException('اجلب الأسعار أولًا');
                B::json(['ok'=>true,'test'=>Prices::testDelivery($row['config'],$row['snapshot'])]);
            case 'prepare': $store->prepare(); break;
            case 'confirm':
                $store->confirm((int)($body['id'] ?? 0),(string)($body['message'] ?? ''));
                break;
            default: B::json(['error'=>'طلب غير موجود'],404);
        }
        B::json(['ok'=>true,'state'=>$store->state()]);
    }

    private function download(string $name, string $contentType): never
    {
        $file = @fopen(dirname(__DIR__,2).'/downloads/'.$name,'rb');
        if ($file === false) B::json(['error'=>'ملف التنزيل غير متاح'],404);
        $stat = fstat($file);
        if ($stat === false || $stat['size'] <= 0) {
            fclose($file);
            B::json(['error'=>'ملف غير صالح'],500);
        }
        session_write_close();
        header('Content-Type: '.$contentType);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="'.$name.'"');
        header('Content-Length: '.(string)$stat['size']);
        header('Cache-Control: private, no-store');
        fpassthru($file);
        fclose($file);
        exit;
    }
}
