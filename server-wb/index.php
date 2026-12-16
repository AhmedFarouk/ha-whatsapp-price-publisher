<?php
declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use App\Core\Bootstrap as B;
use App\Core\Schema;
use App\Controllers\Dashboard;
use App\Models\Bridge;
use App\Models\Store;

ini_set('display_errors','0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

try {
    $env = B::env();
    date_default_timezone_set($env['APP_TIMEZONE'] ?? 'Africa/Cairo');
    if (($env['APP_REQUIRE_HTTPS'] ?? '1') === '1' && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')) {
        B::json(['error'=>'HTTPS مطلوب'],403);
    }
    if (!isset($_GET['action'])) {
        require __DIR__.'/app/Views/dashboard.php';
        exit;
    }
    if (!is_string($_GET['action'])) B::json(['error'=>'طلب غير صالح'],400);
    $action = $_GET['action'];
    $db = B::db($env);
    Schema::ensure($db);
    if (str_starts_with($action,'worker_')) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') B::json(['error'=>'POST required'],405);
        if (($_SERVER['HTTP_X_HA_PROTOCOL'] ?? '') !== (string)Bridge::PROTOCOL_VERSION) B::json(['error'=>'الإصدار القديم غير متوافق؛ حدّث عامل الإرسال','code'=>'PROTOCOL_MISMATCH','protocol'=>Bridge::PROTOCOL_VERSION],426);
        $id = Bridge::authenticate($db,$_SERVER['HTTP_X_HA_TOKEN'] ?? '');
        $expected=$_SERVER['HTTP_X_HA_ACCOUNT']??'';
        if(($expected===''&&$action!=='worker_status')||($expected!==''&&$expected!==(string)$id))B::json(['error'=>'ملف التشغيل لا يطابق الحساب','code'=>'ACCOUNT_MISMATCH'],403);
        $body = B::input();
        $store = new Store($db,$id);
        $bridge = new Bridge($store);
        $token=$_SERVER['HTTP_X_HA_TOKEN']??'';$device=$_SERVER['HTTP_X_HA_DEVICE']??'';
        $bridge->bindDevice($token,$device);
        $store->requireWorker(fn()=>$bridge->verifyDevice($token,$device));
        switch ($action) {
            case 'worker_tick':
                $tick = $bridge->tick();
                try {
                    $poll = $store->poll();
                    $tick['skipped'] = (bool)($poll['skipped'] ?? false);
                    $tick['changed'] = (bool)($poll['changed'] ?? false);
                } catch (PDOException $e) { throw $e;
                } catch (RuntimeException $e) {
                    $tick['pollError'] = '[POLL_ERROR] '.$e->getMessage();
                }
                $tick['pollError'] = $store->row()['error_text'] ?? $tick['pollError'] ?? null;
                B::json($tick);
            case 'worker_status': B::json($bridge->workerStatus());
            case 'worker_diagnostics': B::json($bridge->diagnostics());
            case 'worker_control': B::json($bridge->workerControl($body));
            case 'worker_destination_add': B::json($bridge->addDestination($body));
            case 'worker_manual_send': B::json(['job'=>$bridge->freshTest($body,true)]);
            case 'worker_test_destinations': B::json(['destinations'=>$bridge->testDestinations()]);
            case 'worker_test_send': B::json(['job'=>$bridge->freshTest($body)]);
            case 'worker_claim': B::json(['job'=>$bridge->claim()]);
            case 'worker_start': $bridge->start($body); break;
            case 'worker_ack': $bridge->ack($body); break;
            case 'worker_chats': $bridge->chats($body); break;
            default: B::json(['error'=>'Not found'],404);
        }
        B::json(['ok'=>true]);
    }
    B::session();
    (new Dashboard($db,$env))->run($action);
} catch (InvalidArgumentException $e) {
    B::json(['error'=>$e->getMessage()],422);
} catch (PDOException $e) {
    error_log('HA Price DB: '.$e->getCode());
    B::json(['error'=>'تعذر الاتصال أو تهيئة MySQL. راجع إعدادات اتصال قاعدة البيانات وصلاحياتها'],503);
} catch (RuntimeException $e) {
    B::json(['error'=>$e->getMessage(),'code'=>str_starts_with($e->getMessage(),'[ACK_REJECTED]')?'ACK_REJECTED':'CONFLICT'],409);
} catch (Throwable $e) {
    error_log('HA Price: '.get_class($e));
    B::json(['error'=>'حدث خطأ داخلي؛ راجع سجل PHP'],500);
}
