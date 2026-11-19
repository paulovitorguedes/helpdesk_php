<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!in_array($argv[1]??'',['antes','preparar','depois'],true))exit(1);
require_once dirname(__DIR__).'/src/ticket_finance.php';
date_default_timezone_set('America/Sao_Paulo');
$mode=$argv[1];$evidence=$argv[2]??'';$appRoot=$argv[3]??dirname(__DIR__);
if(!is_dir($evidence))throw new RuntimeException('Pasta de evidencias obrigatoria.');
if(($argv[4]??'')==='--test'){
    if(getenv('HELPDESK_MATERIAL_MYSQL_TEST_PORT')!=='13308')exit(1);
    $d=['host'=>'127.0.0.1','port'=>13308,'name'=>'material_cost_test','charset'=>'utf8mb4','user'=>'root','pass'=>''];
}else{$config=require $appRoot.'/config/config.php';$d=$config['db'];}
$pdo=new PDO('mysql:host='.$d['host'].';port='.(int)$d['port'].';dbname='.$d['name'].';charset='.$d['charset'],$d['user'],$d['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function statusMigrationFingerprint(PDO $p,bool $lock=false):array{
    $out=[];
    foreach($p->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name,$kind]){
        if($kind!=='BASE TABLE'||str_starts_with($name,'ticket_status_'))continue;$q='`'.str_replace('`','``',$name).'`';
        $columns=$p->query('SHOW COLUMNS FROM '.$q)->fetchAll(PDO::FETCH_COLUMN);
        $keys=$p->query('SHOW INDEX FROM '.$q." WHERE Key_name='PRIMARY'")->fetchAll();usort($keys,static fn($a,$b)=>$a['Seq_in_index']<=>$b['Seq_in_index']);$order=$keys?' ORDER BY '.implode(',',array_map(static fn($k)=>'`'.$k['Column_name'].'`',$keys)):'';
        $s=$p->query('SELECT * FROM '.$q.$order.($lock?' FOR UPDATE':''));$h=hash_init('sha256');$count=0;while($row=$s->fetch()){hash_update($h,serialize($row)."\n");$count++;}
        $out[$name]=['rows'=>$count,'columns'=>$columns,'sha256'=>hash_final($h),'schema_sha256'=>hash('sha256',$p->query('SHOW CREATE TABLE '.$q)->fetch(PDO::FETCH_NUM)[1])];
    }
    ksort($out);if(count($out)!==25)throw new RuntimeException('Inventario original divergiu das 25 tabelas.');return $out;
}
$owned=finance_gate_enter($pdo);$baseline=$evidence.'/baseline-dados.json';
try{
    if($mode==='antes'){
        if(file_exists($baseline)||$pdo->query("SHOW TABLES LIKE 'ticket_status_events'")->fetchColumn())throw new RuntimeException('Baseline/migracao ja existe; revisar.');
        $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();$before=statusMigrationFingerprint($pdo);$pdo->commit();file_put_contents($baseline,json_encode($before,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Baseline de 25 tabelas salvo.\n";
    }else{
        $before=json_decode(file_get_contents($baseline),true,512,JSON_THROW_ON_ERROR);if(statusMigrationFingerprint($pdo)!==$before)throw new RuntimeException('Registros ou schema original mudaram; revisar.');
        if($mode==='preparar'){
            if($pdo->query("SHOW TABLES LIKE 'ticket_status_events'")->fetchColumn())throw new RuntimeException('Migracao ja existe; nao repetir.');
            if((int)$pdo->query("SELECT COUNT(*) FROM ticket_billing_installments b JOIN tickets t ON t.id=b.ticket_id WHERE b.receivable_id IS NOT NULL AND (t.status NOT IN ('fechado','solucionado') OR t.deleted_at IS NOT NULL)")->fetchColumn())throw new RuntimeException('Existem vinculos de chamados nao faturaveis pendentes de conferencia.');
            foreach($pdo->query('SELECT occurred_at FROM tickets')->fetchAll(PDO::FETCH_COLUMN) as $date)ticket_status_date(substr($date,0,10));
            $pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/20261118_ticket_status_events.sql'));
            $pdo->beginTransaction();
            try{
                // Follow existing purchase/payment lock order before taking the verification snapshot.
                foreach(['materials','payables','users','clients','tickets'] as $table)$pdo->query('SELECT id FROM '.$table.' ORDER BY id FOR UPDATE')->fetchAll();
                if(statusMigrationFingerprint($pdo,true)!==$before)throw new RuntimeException('Dados originais mudaram; ativacao recusada.');
                $invalid=(int)$pdo->query('SELECT COUNT(*) FROM tickets t LEFT JOIN ticket_status_legacy_reference l ON l.ticket_id=t.id WHERE l.ticket_id IS NULL OR l.financial_reference_date<>DATE(t.occurred_at) OR l.legacy_order_at<>t.occurred_at')->fetchColumn();
                if($invalid||(int)$pdo->query('SELECT COUNT(*) FROM ticket_status_events')->fetchColumn()||(int)$pdo->query('SELECT COUNT(*) FROM ticket_status_current')->fetchColumn())throw new RuntimeException('Referencia inicial ou ausencia de eventos nao conferida.');
                if(file_exists($evidence.'/activation-ready')||file_exists($evidence.'/activate'))throw new RuntimeException('Sinal preexistente.');
                file_put_contents($evidence.'/activation-ready','ready');$deadline=microtime(true)+45;
                while(!file_exists($evidence.'/activate')){if(microtime(true)>$deadline)throw new RuntimeException('Codigo nao sinalizou ativacao a tempo.');usleep(100000);}
                $pdo->commit();file_put_contents($evidence.'/activation-committed','committed');echo "Datas de status ativadas apos instalacao do codigo.\n";
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        }
        if(statusMigrationFingerprint($pdo)!==$before)throw new RuntimeException('Conferencia final de registros/schema divergiu.');
        $counts=[];foreach(['ticket_status_events','ticket_status_current','ticket_status_legacy_reference'] as $t)$counts[$t]=(int)$pdo->query('SELECT COUNT(*) FROM '.$t)->fetchColumn();
        file_put_contents($evidence.'/preservacao-dados.json',json_encode(['original_tables'=>25,'all_original_rows_columns_and_schema_unchanged'=>true,'new_table_counts'=>$counts,'legacy_status_dates_invented'=>false,'legacy_reference_is_not_a_closing_date'=>true],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Conservacao das 25 tabelas originais confirmada.\n";
    }
}finally{finance_gate_leave($pdo,$owned);}
