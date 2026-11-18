<?php
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');
$input=json_decode(file_get_contents($folder.'/income-worker-input.json'),true,512,JSON_THROW_ON_ERROR);
require $folder.'/source/src/ticket_finance.php';
$pdo=new PDO('mysql:host=127.0.0.1;port=13308;dbname='.$input['database'].';charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
file_put_contents($folder.'/income-worker-ready','ready');$owned=finance_gate_enter($pdo);
try{$pdo->beginTransaction();$locked=finance_ticket_locked($pdo,(int)$input['ticket']);$pdo->commit();file_put_contents($folder.'/income-worker-result.json',json_encode(['locked'=>$locked]));}
finally{finance_gate_leave($pdo,$owned);}
