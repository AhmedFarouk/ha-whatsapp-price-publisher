<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require dirname(__DIR__).'/bootstrap.php';
try {
    $env=\App\Core\Bootstrap::env();
    $db=\App\Core\Bootstrap::db($env);
    \App\Core\Schema::ensure($db);
    echo 'Schema version: '.(int)$db->query('SELECT version FROM ha_schema WHERE id=1')->fetchColumn().PHP_EOL;
} catch(Throwable $e) {fwrite(STDERR,'Migration failed ('.get_class($e).'). Check private server logs; restore backup if necessary.'.PHP_EOL);exit(1);}
