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
function cycleMigrationFingerprint(PDO $p,bool $lock=false):array{
    $out=[];
    foreach($p->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name,$kind]){
        if($kind!=='BASE TABLE'||str_starts_with($name,'billing_cycle_'))continue;$q='`'.str_replace('`','``',$name).'`';
        $columns=$p->query('SHOW COLUMNS FROM '.$q)->fetchAll(PDO::FETCH_COLUMN);
        $keys=$p->query('SHOW INDEX FROM '.$q." WHERE Key_name='PRIMARY'")->fetchAll();usort($keys,static fn($a,$b)=>$a['Seq_in_index']<=>$b['Seq_in_index']);$order=$keys?' ORDER BY '.implode(',',array_map(static fn($k)=>'`'.$k['Column_name'].'`',$keys)):'';
        $s=$p->query('SELECT * FROM '.$q.$order.($lock?' FOR UPDATE':''));$h=hash_init('sha256');$count=0;while($row=$s->fetch()){hash_update($h,serialize($row)."\n");$count++;}
        $out[$name]=['rows'=>$count,'columns'=>$columns,'sha256'=>hash_final($h),'schema_sha256'=>hash('sha256',$p->query('SHOW CREATE TABLE '.$q)->fetch(PDO::FETCH_NUM)[1])];
    }
    ksort($out);if(count($out)!==32)throw new RuntimeException('Inventario original divergiu das 32 tabelas.');return $out;
}
$owned=finance_gate_enter($pdo);$baseline=$evidence.'/baseline-dados.json';
try{
    if($mode==='antes'){
        if(file_exists($baseline)||$pdo->query("SHOW TABLES LIKE 'billing_cycle_tickets'")->fetchColumn())throw new RuntimeException('Baseline/migracao ja existe; revisar.');
        $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();$before=cycleMigrationFingerprint($pdo);$pdo->commit();file_put_contents($baseline,json_encode($before,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Baseline de 32 tabelas salvo.\n";
    }else{
        $before=json_decode(file_get_contents($baseline),true,512,JSON_THROW_ON_ERROR);if(cycleMigrationFingerprint($pdo)!==$before)throw new RuntimeException('Registros ou schema original mudaram; revisar.');
        if($mode==='preparar'){
            if($pdo->query("SHOW TABLES LIKE 'billing_cycle_tickets'")->fetchColumn())throw new RuntimeException('Migracao ja existe; nao repetir.');
            if((int)$pdo->query("SELECT COUNT(*) FROM receivables WHERE CONCAT(competence,'-01') NOT BETWEEN cycle_start AND cycle_end")->fetchColumn())throw new RuntimeException('Existe período financeiro fora do padrão suportado. Conferir antes de ativar.');
            $pdo->exec(file_get_contents(dirname(__DIR__).'/sql/migrations/20261123_billing_cycles.sql'));
            $pdo->beginTransaction();
            try{
                // Follow existing purchase/payment lock order before taking the verification snapshot.
                foreach(['materials','payables','users','clients','tickets'] as $table)$pdo->query('SELECT id FROM '.$table.' ORDER BY id FOR UPDATE')->fetchAll();
                if(cycleMigrationFingerprint($pdo,true)!==$before)throw new RuntimeException('Dados originais mudaram; ativacao recusada.');
                $expected=0;
                foreach($pdo->query('SELECT id,client_id,status,occurred_at FROM tickets WHERE deleted_at IS NULL ORDER BY id')->fetchAll() as $ticket){
                    $event=ticket_status_current($pdo,(int)$ticket['id']);$month=null;$source='legado';
                    if($event){$month=$event['base_competence'];$source='evento';}
                    elseif(in_array($ticket['status'],['fechado','solucionado'],true)){$s=$pdo->prepare('SELECT competence FROM receivables WHERE client_id=? AND ? BETWEEN cycle_start AND cycle_end');$s->execute([$ticket['client_id'],ticket_financial_reference($pdo,(int)$ticket['id'],$ticket['occurred_at'])]);$months=$s->fetchAll(PDO::FETCH_COLUMN);if(count($months)!==1)throw new RuntimeException('Existe chamado sem enquadramento financeiro único comprovado. Conferir antes de ativar.');$month=$months[0];}
                    if($month!==null){billing_cycle_assign($pdo,(int)$ticket['id'],(int)$ticket['client_id'],$month,$event?(int)$event['id']:null,$source,null,false);$expected++;}
                }
                $pdo->exec("INSERT INTO billing_cycle_accounts(receivable_id,initial_cycle_start,initial_cycle_end,initial_due_date,due_origin,recorded_at_utc) SELECT id,cycle_start,cycle_end,due_date,'legado',UTC_TIMESTAMP() FROM receivables");
                if((int)$pdo->query('SELECT COUNT(*) FROM billing_cycle_tickets')->fetchColumn()!==$expected||(int)$pdo->query('SELECT COUNT(*) FROM billing_cycle_accounts')->fetchColumn()!==(int)$pdo->query('SELECT COUNT(*) FROM receivables')->fetchColumn()||(int)$pdo->query('SELECT COUNT(*) FROM billing_cycle_due_events')->fetchColumn()||(int)$pdo->query('SELECT COUNT(*) FROM billing_cycle_ticket_events')->fetchColumn())throw new RuntimeException('Enquadramento inicial não conferido.');
                if(file_exists($evidence.'/activation-ready')||file_exists($evidence.'/activate'))throw new RuntimeException('Sinal preexistente.');
                file_put_contents($evidence.'/activation-ready','ready');$deadline=microtime(true)+45;
                while(!file_exists($evidence.'/activate')){if(microtime(true)>$deadline)throw new RuntimeException('Codigo nao sinalizou ativacao a tempo.');usleep(100000);}
                $pdo->commit();file_put_contents($evidence.'/activation-committed','committed');echo "Ciclos por grupo ativados após instalação do código.\n";
            }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
        }
        if(cycleMigrationFingerprint($pdo)!==$before)throw new RuntimeException('Conferencia final de registros/schema divergiu.');
        $counts=[];foreach(['billing_cycle_tickets','billing_cycle_accounts','billing_cycle_due_events','billing_cycle_ticket_events'] as $t)$counts[$t]=(int)$pdo->query('SELECT COUNT(*) FROM '.$t)->fetchColumn();
        file_put_contents($evidence.'/preservacao-dados.json',json_encode(['original_tables'=>32,'all_original_rows_columns_and_schema_unchanged'=>true,'new_table_counts'=>$counts,'legacy_competences_redistributed'=>false,'status_events_or_installment_dates_rewritten'=>false,'existing_due_dates_preserved'=>true],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo "Conservacao das 32 tabelas originais confirmada.\n";
    }
}finally{finance_gate_leave($pdo,$owned);}
