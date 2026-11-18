<?php
if(PHP_SAPI!=='cli'||getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
$folder=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER');$label=$argv[1]??'';if(!in_array($label,['a','b'],true))exit(1);
require dirname(__DIR__).'/src/material_cost.php';
$input=json_decode(file_get_contents($folder.'/cost-worker-'.$label.'-input.json'),true,512,JSON_THROW_ON_ERROR);
$p=new PDO('mysql:host=127.0.0.1;port=13308;dbname=material_cost_test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
file_put_contents($folder.'/cost-worker-'.$label.'-ready','ready');$error=null;
try{
    $p->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');$p->beginTransaction();material_lock($p,$input['material']);
    $s=$p->prepare("INSERT INTO stock_movements(material_id,movement_type,quantity,ticket_id,created_by) VALUES(?,'saida',1,?,1)");$s->execute([$input['material'],$input['ticket']]);$movement=(int)$p->lastInsertId();
    material_cost_issue($p,$input['ticket'],$input['material'],1,$movement);
    $s=$p->prepare("INSERT INTO ticket_materials(ticket_id,material_id,description,quantity,unit_price) VALUES(?,?,'Concorrencia ficticia',1,0)");$s->execute([$input['ticket'],$input['material']]);$p->commit();
}catch(Throwable $e){if($p->inTransaction())$p->rollBack();$error=$e->getMessage();}
file_put_contents($folder.'/cost-worker-'.$label.'-result.json',json_encode(['error'=>$error]));
