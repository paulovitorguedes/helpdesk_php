<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!in_array($argv[1]??'',['antes','preparar','depois'],true))exit(1);
require dirname(__DIR__).'/src/material_cost.php';require dirname(__DIR__).'/src/ticket_finance.php';
date_default_timezone_set('America/Sao_Paulo');
$mode=$argv[1];$evidence=$argv[2]??'';$openingFile=$argv[3]??'';$appRoot=$argv[4]??dirname(__DIR__);
if(!is_dir($evidence)||!is_file($openingFile))throw new RuntimeException('Pasta de evidencias e origens conferidas sao obrigatorias.');
if(($argv[5]??'')==='--test'){
    if(getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
    $d=['host'=>'127.0.0.1','port'=>13308,'name'=>'material_cost_test','charset'=>'utf8mb4','user'=>'root','pass'=>''];
}else{$config=require $appRoot.'/config/config.php';$d=$config['db'];}
$pdo=new PDO('mysql:host='.$d['host'].';port='.(int)$d['port'].';dbname='.$d['name'].';charset='.$d['charset'],$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function costMigrationFingerprints(PDO $p,bool $lock=false):array{
    $out=[];
    foreach($p->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name,$kind]){
        if($kind!=='BASE TABLE'||str_starts_with($name,'material_cost_'))continue;
        $q='`'.str_replace('`','``',$name).'`';$columns=$p->query('SHOW COLUMNS FROM '.$q)->fetchAll(PDO::FETCH_COLUMN);
        $keys=$p->query('SHOW INDEX FROM '.$q." WHERE Key_name='PRIMARY'")->fetchAll();usort($keys,static fn($a,$b)=>$a['Seq_in_index']<=>$b['Seq_in_index']);
        $order=$keys?' ORDER BY '.implode(',',array_map(static fn($k)=>'`'.$k['Column_name'].'`',$keys)):'';
        $rows=$p->query('SELECT * FROM '.$q.$order.($lock?' FOR UPDATE':''))->fetchAll();
        $out[$name]=['rows'=>count($rows),'columns'=>$columns,'sha256'=>hash('sha256',serialize($rows)),'schema_sha256'=>hash('sha256',$p->query('SHOW CREATE TABLE '.$q)->fetch(PDO::FETCH_NUM)[1])];
    }
    ksort($out);if(count($out)!==20)throw new RuntimeException('Inventario original divergiu das 20 tabelas.');return $out;
}
$owned=finance_gate_enter($pdo);$baseline=$evidence.'/baseline-dados.json';
try{
    if($mode==='antes'){
        if(file_exists($baseline))throw new RuntimeException('Baseline ja existente.');
        if($pdo->query("SHOW TABLES LIKE 'material_cost_lots'")->fetchColumn())throw new RuntimeException('Migracao ja existe.');
        $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();$before=costMigrationFingerprints($pdo);$pdo->commit();file_put_contents($baseline,json_encode($before,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Baseline de 20 tabelas salvo.\n";
    }else{
        $before=json_decode(file_get_contents($baseline),true,512,JSON_THROW_ON_ERROR);
        if(costMigrationFingerprints($pdo)!==$before)throw new RuntimeException('Registros ou esquema original mudaram; revisar antes de prosseguir.');
        if($mode==='preparar'){
            if($pdo->query("SHOW TABLES LIKE 'material_cost_lots'")->fetchColumn())throw new RuntimeException('Migracao ja aplicada; nao repetir.');
            $pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/20261118_material_cost_origins.sql'));
            $pdo->beginTransaction();
            try{
                $opening=json_decode(file_get_contents($openingFile),true,512,JSON_THROW_ON_ERROR);if(!is_array($opening))throw new RuntimeException('Mapa de origem invalido.');
                material_cost_seed($pdo,$opening);
                if(costMigrationFingerprints($pdo,true)!==$before)throw new RuntimeException('Dados originais mudaram; ativacao recusada.');
                if(file_exists($evidence.'/activation-ready')||file_exists($evidence.'/activate'))throw new RuntimeException('Sinal de ativacao preexistente.');
                file_put_contents($evidence.'/activation-ready','ready');$deadline=microtime(true)+45;
                while(!file_exists($evidence.'/activate')){if(microtime(true)>$deadline)throw new RuntimeException('Codigo nao sinalizou ativacao a tempo.');usleep(100000);}
                $pdo->commit();file_put_contents($evidence.'/activation-committed','committed');echo "Custos ativados apos instalacao do codigo.\n";
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        }
        if(costMigrationFingerprints($pdo)!==$before)throw new RuntimeException('Conferencia final de registros/schema divergiu.');
        $counts=[];foreach(['material_cost_lots','material_cost_legacy_positions','material_cost_legacy_confirmations','material_cost_allocations','material_cost_returns'] as $t)$counts[$t]=(int)$pdo->query('SELECT COUNT(*) FROM '.$t)->fetchColumn();
        file_put_contents($evidence.'/preservacao-dados.json',json_encode(['original_tables'=>20,'all_original_rows_columns_and_schema_unchanged'=>true,'new_table_counts'=>$counts,'legacy_sales_costs_reconstructed'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Conservacao das 20 tabelas originais confirmada.\n";
    }
}finally{finance_gate_leave($pdo,$owned);}
