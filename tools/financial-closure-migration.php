<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
date_default_timezone_set('America/Sao_Paulo');
[$mode,$evidence]=[$argv[1]??'',$argv[2]??''];
if(!in_array($mode,['antes','preparar','depois'],true)||!is_dir($evidence))exit(1);
$test=($argv[3]??'')==='--test';
if($test){if(getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);$d=['host'=>'127.0.0.1','port'=>13308,'name'=>'closure_test','charset'=>'utf8mb4','user'=>'root','pass'=>''];$helper=getenv('HELPDESK_MATERIAL_MYSQL_TEST_FOLDER').'/helpers';}
else{$c=require 'C:/xampp/htdocs/helpdesk_php/config/config.php';$d=$c['db'];$helper=dirname(__DIR__).'/src';}
require $helper.'/financial_closure.php';
$pdo=new PDO('mysql:host='.$d['host'].';port='.$d['port'].';dbname='.$d['name'].';charset='.$d['charset'],$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function closureFingerprint(PDO $p,bool $lock=false):array{
    $out=[];foreach($p->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table,$kind]){
        if($kind!=='BASE TABLE'||str_starts_with($table,'financial_'))continue;$q='`'.str_replace('`','``',$table).'`';
        $columns=$p->query('SHOW COLUMNS FROM '.$q)->fetchAll();$keys=$p->query('SHOW INDEX FROM '.$q." WHERE Key_name='PRIMARY'")->fetchAll();usort($keys,static fn($a,$b)=>$a['Seq_in_index']<=>$b['Seq_in_index']);$order=$keys?' ORDER BY '.implode(',',array_map(static fn($k)=>'`'.$k['Column_name'].'`',$keys)):'';
        $s=$p->query('SELECT * FROM '.$q.$order.($lock?' FOR UPDATE':''));$h=hash_init('sha256');$immutable=hash_init('sha256');$count=0;
        while($row=$s->fetch()){hash_update($h,serialize($row)."\n");if($table==='receivables')unset($row['closed_at']);hash_update($immutable,serialize($row)."\n");$count++;}
        $out[$table]=['rows'=>$count,'columns'=>$columns,'sha256'=>hash_final($h),'immutable_sha256'=>hash_final($immutable),'schema_sha256'=>hash('sha256',$p->query('SHOW CREATE TABLE '.$q)->fetch(PDO::FETCH_NUM)[1])];
    }ksort($out);if(count($out)!==36)throw new RuntimeException('Inventário diferente das36 tabelas esperadas.');return $out;
}
function closureCompare(array $before,array $after,bool $allowClosure):void{
    if(array_keys($before)!==array_keys($after))throw new RuntimeException('Inventário original mudou.');
    foreach($before as $table=>$row){$actual=$after[$table];if($allowClosure&&$table==='receivables'){unset($row['sha256'],$actual['sha256']);}if($row!==$actual)throw new RuntimeException('Dados/schema anteriores mudaram: '.$table);}
}
$owned=finance_gate_enter($pdo);
try{
    $baseline=$evidence.'/baseline.json';
    if($mode==='antes'){
        if(file_exists($baseline)||financial_closure_active($pdo))throw new RuntimeException('Baseline/ativação preexistente.');
        $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();$before=closureFingerprint($pdo);$accounts=$pdo->query('SELECT id,competence,closed_at FROM receivables ORDER BY id')->fetchAll();$pdo->commit();
        file_put_contents($baseline,json_encode(['tables'=>$before,'accounts'=>$accounts],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Baseline das36 tabelas preservado.\n";
    }else{
        $before=json_decode(file_get_contents($baseline),true,512,JSON_THROW_ON_ERROR);
        if($mode==='preparar'){
            closureCompare($before['tables'],closureFingerprint($pdo),false);
            $exists=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='financial_closure_state'")->fetchColumn();
            if(!$exists)$pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/20261127_financial_closure.sql'));
            if($pdo->query('SELECT id FROM financial_closure_state')->fetchColumn())throw new RuntimeException('Estado preexistente; não repetir ativação.');
            $pdo->beginTransaction();try{
                foreach(['materials','payables','users','clients','tickets'] as $table)$pdo->query('SELECT id FROM '.$table.' ORDER BY id FOR UPDATE')->fetchAll();
                closureCompare($before['tables'],closureFingerprint($pdo,true),false);financial_closure_initialize($pdo);
                if(file_exists($evidence.'/activation-ready')||file_exists($evidence.'/activate'))throw new RuntimeException('Sinal de ativação preexistente.');
                file_put_contents($evidence.'/activation-ready','ready');$deadline=microtime(true)+45;
                while(!file_exists($evidence.'/activate')){if(microtime(true)>$deadline)throw new RuntimeException('Código não confirmou instalação.');usleep(100000);}
                $pdo->commit();file_put_contents($evidence.'/activation-committed','committed');
            }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        }
        closureCompare($before['tables'],closureFingerprint($pdo),true);
        $changes=0;$month=ticket_financial_today()->format('Y-m');
        foreach($before['accounts'] as $row){$r=finance_account($pdo,(int)$row['id']);$shouldClose=$row['competence']>='2026-09'&&$row['competence']<$month;
            if($shouldClose&&$r['closed_at']===null)throw new RuntimeException('Fechamento inicial incompleto.');
            if(!$shouldClose&&$r['closed_at']!==$row['closed_at'])throw new RuntimeException('Encerramento alterado fora do escopo.');
            if($r['closed_at']!==$row['closed_at'])$changes++;
        }
        $counts=[];foreach(['financial_closure_state','financial_carry_bases','financial_closures','financial_carry_origins'] as $table)$counts[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
        if(!financial_closure_active($pdo))throw new RuntimeException('Ativação não confirmada.');
        file_put_contents($evidence.'/preservacao.json',json_encode(['original_tables'=>36,'all_business_values_dates_installments_and_schema_unchanged'=>true,'only_closed_at_metadata_changed'=>$changes,'new_table_counts'=>$counts,'august_recharged'=>false,'legacy_competences_redistributed'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        echo "Valores, datas, parcelas e schemas das36 tabelas preservados; $changes encerramentos formais registrados.\n";
    }
}finally{if($pdo->inTransaction())$pdo->rollBack();finance_gate_leave($pdo,$owned);}
